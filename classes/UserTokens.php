<?php
/**
 * UserTokens — баланс токенов пользователя для генератора материалов ФОП.
 *
 * Атомарность: списание (charge) и начисление (credit) выполняются в транзакции
 * с SELECT ... FOR UPDATE на строке user_tokens, чтобы не было гонок при
 * параллельных запросах. Любое изменение баланса пишется в token_transactions
 * (append-only журнал) — для аудита и refund'ов.
 *
 * NotEnoughTokensException бросается, когда баланс меньше требуемой суммы;
 * вызывающий код обязан её ловить и показать пользователю «купите пакет».
 */

require_once __DIR__ . '/../includes/material-tracking.php'; // isUnlimitedMaterialUser()

class NotEnoughTokensException extends RuntimeException {}

class UserTokens
{
    private const SIGNUP_BONUS_TOKENS = 30;

    private $db;
    private $pdo;

    /** Размер стартового бонуса — единый источник правды для UI и логики. */
    public static function signupBonus(): int
    {
        return self::SIGNUP_BONUS_TOKENS;
    }

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
        $this->db = new Database($pdo);
    }

    public function getBalance(int $userId): int
    {
        $row = $this->db->queryOne(
            "SELECT balance FROM user_tokens WHERE user_id = ?",
            [$userId]
        );
        return (int)($row['balance'] ?? 0);
    }

    public function getRecord(int $userId): array
    {
        $row = $this->db->queryOne(
            "SELECT user_id, balance, lifetime_earned, lifetime_spent, updated_at
             FROM user_tokens WHERE user_id = ?",
            [$userId]
        );
        return $row ?: [
            'user_id' => $userId,
            'balance' => 0,
            'lifetime_earned' => 0,
            'lifetime_spent' => 0,
            'updated_at' => null,
        ];
    }

    /**
     * Списать токены. Бросает NotEnoughTokensException, если баланса не хватает.
     * Возвращает id записи в token_transactions.
     */
    public function charge(int $userId, int $amount, string $reason, array $meta = []): int
    {
        return $this->chargeWithAmount($userId, $amount, $reason, $meta)[0];
    }

    /** @return array{int,int} Номер транзакции и фактически списанные токены. */
    public function chargeWithAmount(int $userId, int $amount, string $reason, array $meta = []): array
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('charge amount must be positive');
        }
        $this->validateReason($reason, ['generation', 'adaptation', 'download', 'admin_deduct']);

        // Если проверка тарифа недоступна, нельзя списать токены по умолчанию.
        require_once __DIR__ . '/SubscriptionService.php';
        $subscriptions = new SubscriptionService($this->pdo);
        $subscriptions->getActiveSubscription($userId, true);
        $unlimited = isUnlimitedMaterialUser($this->pdo, $userId);
        if (!$unlimited && $reason !== 'admin_deduct') {
            // Скачивание и разблокировка превью возможны без захода в генератор.
            $subscriptions->grantMonthlyTokensIfDue($userId);
        }

        $this->db->beginTransaction();
        try {
            $this->ensureRow($userId);

            $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $stmt = $this->pdo->prepare("SELECT balance FROM user_tokens WHERE user_id = ?" . $lock);
            $stmt->execute([$userId]);
            $current = (int)$stmt->fetchColumn();

            // Два параллельных скачивания проходят внешнюю проверку одновременно.
            // Под блокировкой баланса повторное списание за тот же файл исключено.
            if ($reason === 'download' && !empty($meta['material_id'])) {
                $paid = $this->db->queryOne(
                    "SELECT id FROM token_transactions WHERE user_id=? AND reason='download' AND material_id=? LIMIT 1",
                    [$userId, $meta['material_id']]
                );
                if ($paid) {
                    $this->db->commit();
                    return [(int)$paid['id'], 0];
                }
            }
            if ($unlimited) {
                $meta['notes'] = trim(($meta['notes'] ?? '') . ' [без списания]');
                $txnId = $this->logTransaction($userId, 0, $reason, $meta);
                $this->db->commit();
                return [$txnId, 0];
            }

            if ($current < $amount) {
                $this->db->rollback();
                throw new NotEnoughTokensException(
                    "Недостаточно токенов: на счёте {$current}, требуется {$amount}"
                );
            }

            $this->db->execute(
                "UPDATE user_tokens
                    SET balance = balance - ?, lifetime_spent = lifetime_spent + ?
                  WHERE user_id = ?",
                [$amount, $amount, $userId]
            );

            $txnId = $this->logTransaction($userId, -$amount, $reason, $meta);

            $this->db->commit();
            return [$txnId, $amount];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * Начислить токены (покупка, бонус, refund). Возвращает id транзакции.
     */
    public function credit(int $userId, int $amount, string $reason, array $meta = []): int
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('credit amount must be positive');
        }
        $this->validateReason($reason, ['signup_bonus', 'purchase', 'refund', 'admin_grant', 'subscription']);

        // Подписка и возврат проверяют журнал и пополняют баланс в одной транзакции.
        $ownTransaction = !in_array($reason, ['subscription', 'refund'], true) || !$this->pdo->inTransaction();
        if ($ownTransaction) $this->db->beginTransaction();
        try {
            $this->ensureRow($userId);

            $this->db->execute(
                "UPDATE user_tokens
                    SET balance = balance + ?, lifetime_earned = lifetime_earned + ?
                  WHERE user_id = ?",
                [$amount, $amount, $userId]
            );

            $txnId = $this->logTransaction($userId, $amount, $reason, $meta);

            if ($ownTransaction) $this->db->commit();
            if ($reason === 'purchase' && !empty($meta['payment_id']) && (float)($meta['amount_paid'] ?? 0) > 0) {
                // Вебхук и сверка сходятся здесь. Разблокировка бонусными токенами не является покупкой.
                try {
                    require_once __DIR__ . '/MaterialPreviewH22.php';
                    MaterialPreviewH22::event($this->pdo, $userId, 'paid', $txnId);
                } catch (Throwable $e) {
                    error_log('H22: не удалось учесть покупку токенов');
                }
            }
            return $txnId;
        } catch (Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->db->rollback();
            }
            throw $e;
        }
    }

    /**
     * Возврат токенов после неудачной генерации. Привязывается к id транзакции
     * списания (notes), чтобы можно было сопоставить пары charge/refund.
     */
    public function refund(int $userId, int $amount, int $originalTxnId, array $meta = []): int
    {
        // За время работы очереди подписка могла начаться или закончиться.
        // Возвращаем только реально списанные токены и один раз, даже если
        // одновременно пришли ошибка от генератора и восстановление по таймауту.
        $this->pdo->beginTransaction();
        try {
            $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $original = $this->db->queryOne(
                "SELECT delta FROM token_transactions WHERE id=? AND user_id=? AND reason IN ('generation','adaptation')" . $lock,
                [$originalTxnId, $userId]
            );
            if (!$original || (int)$original['delta'] > 0) {
                throw new DomainException('Не найдено списание за обработку материала');
            }
            $marker = " refund_of_txn={$originalTxnId}";
            if ((int)$original['delta'] === 0 || $this->db->queryOne(
                "SELECT id FROM token_transactions WHERE user_id=? AND reason='refund' AND notes LIKE ? LIMIT 1",
                [$userId, '%' . $marker]
            )) {
                $this->pdo->commit();
                return 0;
            }
            if ($amount !== -(int)$original['delta']) {
                throw new DomainException('Сумма возврата не совпадает со списанием токенов');
            }
            $meta['notes'] = ($meta['notes'] ?? '') . $marker;
            $refundId = $this->credit($userId, $amount, 'refund', $meta);
            $this->pdo->commit();
            return $refundId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Стартовый бонус при первой загрузке генератора. Идемпотентно —
     * повторный вызов не начисляет повторно.
     */
    public function grantSignupBonusIfNeeded(int $userId): bool
    {
        $already = $this->db->queryOne(
            "SELECT id FROM token_transactions
              WHERE user_id = ? AND reason = 'signup_bonus' LIMIT 1",
            [$userId]
        );
        if ($already) {
            return false;
        }
        $this->credit($userId, self::SIGNUP_BONUS_TOKENS, 'signup_bonus');

        // Запланировать onboarding-цепочку (best-effort — не ломаем выдачу бонуса)
        try {
            require_once __DIR__ . '/MaterialTokenEmailChain.php';
            (new MaterialTokenEmailChain($this->pdo))->scheduleOnboarding($userId);
        } catch (Throwable $e) {
            error_log('grantSignupBonusIfNeeded: scheduleOnboarding failed: ' . $e->getMessage());
        }

        return true;
    }

    public function getHistory(int $userId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->query(
            "SELECT * FROM token_transactions
              WHERE user_id = ?
              ORDER BY created_at DESC, id DESC
              LIMIT ? OFFSET ?",
            [$userId, $limit, $offset]
        );
    }

    private function ensureRow(int $userId): void
    {
        // При параллельной работе сразу берём эксклюзивную блокировку существующего баланса.
        $onConflict = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'ON CONFLICT(user_id) DO NOTHING' : 'ON DUPLICATE KEY UPDATE user_id=user_id';
        $this->db->execute(
            "INSERT INTO user_tokens (user_id, balance, lifetime_earned, lifetime_spent)
             VALUES (?, 0, 0, 0) $onConflict",
            [$userId]
        );
    }

    private function logTransaction(int $userId, int $delta, string $reason, array $meta): int
    {
        return $this->db->insert('token_transactions', [
            'user_id' => $userId,
            'delta' => $delta,
            'reason' => $reason,
            'material_id' => $meta['material_id'] ?? null,
            'generation_id' => $meta['generation_id'] ?? null,
            'payment_id' => $meta['payment_id'] ?? null,
            'package_id' => $meta['package_id'] ?? null,
            'notes' => $meta['notes'] ?? null,
            // Сумма оплаты и UTM-атрибуция (миграция 140) — для выручки ФОП в РНП.
            'amount_paid' => $meta['amount_paid'] ?? null,
            'utm_source'   => $meta['utm_source']   ?? null,
            'utm_medium'   => $meta['utm_medium']   ?? null,
            'utm_campaign' => $meta['utm_campaign'] ?? null,
            'utm_content'  => $meta['utm_content']  ?? null,
            'utm_term'     => $meta['utm_term']     ?? null,
        ]);
    }

    private function validateReason(string $reason, array $allowed): void
    {
        if (!in_array($reason, $allowed, true)) {
            throw new InvalidArgumentException("Недопустимый reason='{$reason}'");
        }
    }
}
