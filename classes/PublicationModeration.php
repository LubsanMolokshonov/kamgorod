<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Publication.php';
require_once __DIR__ . '/YandexGPTModerator.php';

/** Одинаковые правила для первичной проверки и восстановления после сбоя API. */
final class PublicationModeration
{
    private const MAX_FAILURES = 6;
    private const ELIGIBLE = "p.source = 'upload' AND p.status = 'pending'
        AND p.moderated_at IS NULL AND COALESCE(p.moderation_comment, '') = ''";
    private Database $db;

    public function __construct(private PDO $pdo, private string $uploadDir = __DIR__ . '/../uploads/publications')
    {
        $this->db = new Database($pdo);
    }

    /** Только материалы, по которым не было решения или апелляции. */
    public function candidates(array $ids, ?int $sinceId): array
    {
        if (($sinceId === null && !$ids) || ($sinceId !== null && $ids)) {
            throw new InvalidArgumentException('Укажите список материалов либо нижнюю границу ID.');
        }
        $scope = $ids ? 'p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : 'p.id > ?';
        $cutoff = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'NOW() - INTERVAL 15 MINUTE' : "datetime('now', '-15 minutes')";
        return $this->db->query(
            "SELECT p.id, COUNT(*) AS failures
               FROM publications p JOIN moderation_log m ON m.publication_id = p.id
              WHERE " . self::ELIGIBLE . " AND p.moderation_type = 'pending_manual' AND $scope
              GROUP BY p.id
             HAVING COUNT(*) = SUM(m.action = 'api_failure') AND COUNT(*) < " . self::MAX_FAILURES . "
                AND MAX(m.created_at) <= $cutoff
              ORDER BY MAX(m.created_at), p.id LIMIT 10",
            $ids ?: [$sinceId]
        );
    }

    /** При повторе сверяем число прошлых попыток ещё до платного запроса. */
    private function snapshot(int $id, int $failures, bool $lock): ?array
    {
        $stage = $failures ? "p.moderation_type = 'pending_manual'" : 'p.moderation_type IS NULL';
        $forUpdate = $lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $row = $this->db->queryOne(
            'SELECT p.id, p.user_id, p.title, p.annotation, p.file_path, p.file_size, p.updated_at,
                    p.certificate_status, p.content, p.content_original, p.source
               FROM publications p WHERE p.id = ? AND ' . self::ELIGIBLE . " AND $stage" . $forUpdate,
            [$id]
        );
        if (!$row || $failures >= self::MAX_FAILURES) return null;
        $logs = $this->db->query(
            'SELECT action FROM moderation_log WHERE publication_id = ?' . $forUpdate, [$id]
        );
        if (count($logs) !== $failures) return null;
        foreach ($logs as $log) {
            if ($log['action'] !== 'api_failure') return null;
        }
        return $row;
    }

    private static function normalizedWords(string $html): string
    {
        // Сохраняем границы слов между абзацами, строками таблицы и заголовками.
        $html = preg_replace('~</?(?:p|br|div|li|td|th|tr|h[1-6]|section|blockquote)\b[^>]*>~i', ' ', $html);
        $plain = mb_strtolower(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $plain));
    }

    /** Множество уникальных последовательностей из пяти слов. */
    private static function shingles(string $text): array
    {
        $words = explode(' ', $text);
        $set = [];
        for ($i = 0, $last = count($words) - 5; $i <= $last; $i++) {
            $set[hash('xxh3', implode(' ', array_slice($words, $i, 5)), true)] = true;
        }
        return $set;
    }

    private function duplicate(int $userId, string $html): bool
    {
        $words = self::normalizedWords($html);
        if ($words === '') return false;
        $key = str_replace(' ', '', $words);
        $incoming = null;
        // Совпадение названий у двух самостоятельных материалов не является дублем.
        $stmt = $this->pdo->prepare(
            "SELECT content, content_original FROM publications WHERE user_id = ? AND status = 'published'"
        );
        $stmt->execute([$userId]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            foreach ($row as $text) {
                if (!$text) continue;
                $published = self::normalizedWords($text);
                if ($key === str_replace(' ', '', $published)) return true;
                // Допускаем короткую шапку или подпись. Одинаковый шаблон либо цитата
                // в более объёмной самостоятельной работе не должны блокировать автора.
                $incoming ??= self::shingles($words);
                if (count($incoming) < 80) continue;
                $other = self::shingles($published);
                $small = min(count($incoming), count($other));
                $large = max(count($incoming), count($other));
                if ($small < 80 || $small < $large * 0.90) continue;
                $common = 0;
                foreach ($other as $hash => $_) {
                    if (isset($incoming[$hash])) $common++;
                }
                if ($common >= $small * 0.95 && $common >= $large * 0.90) return true;
            }
        }
        return false;
    }

    private function paidOrder(array $row, bool $lock): ?array
    {
        $forUpdate = $lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $orders = $this->db->query(
            "SELECT pc.id, o.id AS order_id, o.final_amount, o.yookassa_payment_id FROM publication_certificates pc
               JOIN order_items oi ON oi.certificate_id = pc.id
               JOIN orders o ON o.id = oi.order_id AND o.user_id = pc.user_id
               LEFT JOIN yookassa_refund_totals r ON r.payment_id = o.yookassa_payment_id
              WHERE pc.publication_id = ? AND pc.user_id = ? AND pc.status IN ('paid', 'ready')
                AND oi.price > 0 AND oi.is_free_promotion = 0 AND oi.covered_by_subscription = 0
                AND o.payment_status = 'succeeded' AND o.final_amount > 0 AND o.yookassa_payment_id <> ''
                AND COALESCE(r.refunded_amount, 0) = 0" . $forUpdate,
            [$row['id'], $row['user_id']]
        );
        return count($orders) === 1 ? $orders[0] : null;
    }

    /** Только исходный текст проверенного файла. Никакого восстановления из бинарных строк. */
    private function legacyDocument(array $row): ?array
    {
        $base = realpath($this->uploadDir);
        $path = $base ? realpath($base . '/' . $row['file_path']) : false;
        if (!$path || !str_starts_with($path, $base . '/') || !is_file($path) || !is_readable($path)
            || filesize($path) !== (int)$row['file_size'] || filesize($path) > 10 * 1024 * 1024) return null;
        $digest = hash_file('sha256', $path);
        $file = escapeshellarg($path);
        $command = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'pdf' => "pdftotext -layout -nopgbrk -enc UTF-8 $file -",
            'doc' => "antiword -m UTF-8.txt $file",
            default => null,
        };
        if (!$digest || !$command) return null;
        exec($command . ' 2>/dev/null', $lines, $code);
        $text = trim(implode("\n", $lines));
        if ($code !== 0 || !mb_check_encoding($text, 'UTF-8') || strlen($text) > 1000000
            || preg_match_all('/\p{L}{3,}/u', $text) < 30
            || preg_match('/[\x00-\x08\x0E-\x1F\x{FFFD}@]|\b(?:паспорт|снилс|дата рождения|адрес проживания)\b/iu', $text)) {
            return null;
        }
        $paragraphs = preg_split('/\n\s*\n/u', $text);
        $html = '';
        foreach ($paragraphs as $paragraph) {
            $html .= '<p>' . nl2br(htmlspecialchars(trim($paragraph), ENT_QUOTES, 'UTF-8'), false) . "</p>\n";
        }
        return compact('path', 'digest', 'html');
    }

    /** Разовый ручной запуск из CLI. При любом сомнении оставляем работу без изменений. */
    public function legacyPaid(int $id, bool $send, ?callable $moderate = null): string
    {
        if (PHP_SAPI !== 'cli') throw new LogicException('CLI only');
        $before = $this->snapshot($id, 0, false);
        if (!$before || trim((string)$before['content']) !== '' || trim((string)$before['content_original']) !== '') return 'skipped';
        $paid = $this->paidOrder($before, false);
        if (!$paid) return 'payment_unconfirmed';
        $document = $this->legacyDocument($before);
        if (!$document) return 'unreadable';
        $userId = (int)$before['user_id'];
        if ($this->duplicate($userId, $document['html'])) return 'duplicate';
        require_once __DIR__ . '/PublicationEditorialPackage.php';
        try {
            $input = PublicationEditorialPackage::forWorker(['content' => $document['html']] + $before)['input'];
        } catch (RuntimeException $e) {
            return 'manual';
        }
        if (!$send) return 'eligible';
        $moderate ??= [new YandexGPTModerator(), 'moderate'];
        $excerpt = mb_substr(html_entity_decode(strip_tags($input['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 0, 6000);
        $result = $moderate($input['title'], $input['annotation'] . "\n\nФрагмент исходного текста:\n" . $excerpt);
        if (($result['is_educational'] ?? null) !== true || ($result['confidence'] ?? 0) < 0.8) return 'manual';

        $this->pdo->beginTransaction();
        try {
            if ($before !== $this->snapshot($id, 0, true) || $paid !== $this->paidOrder($before, true)
                || $document['digest'] !== hash_file('sha256', $document['path'])
                || $this->duplicate($userId, $document['html'])) {
                $this->pdo->rollBack();
                return 'skipped';
            }
            $pub = new Publication($this->pdo);
            if (!$pub->update($id, ['content' => $document['html']])) throw new RuntimeException('Ошибка сохранения текста.');
            $this->saveDecision($pub, $id, $result);
            $this->pdo->commit();
            return 'approved';
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private function saveDecision(Publication $pub, int $id, array $result): void
    {
        $approve = $result['is_educational'];
        $action = $approve ? 'auto_approved' : 'auto_rejected';
        $reason = $result['reason'] ?? 'Без комментария';
        $ok = $approve ? $pub->approve($id) : $pub->reject($id, $reason);
        if (!$ok) throw new RuntimeException('Не удалось сохранить статус публикации.');
        $pub->update($id, [
            'moderated_at' => date('Y-m-d H:i:s'), 'gpt_confidence' => $result['confidence'], 'moderation_type' => $action,
        ]);
        $this->db->insert('moderation_log', [
            'publication_id' => $id,
            'action' => $action,
            'reason' => $reason,
            'confidence' => $result['confidence'],
            'gpt_raw_response' => $result['raw_response'] ?? null,
        ]);
    }

    /** Вызов модели выполняется вне транзакции. Решение и запись журнала атомарны. */
    public function check(int $id, int $failures = 0, ?callable $moderate = null): array
    {
        $before = $this->snapshot($id, $failures, false);
        if (!$before) return ['status' => 'skipped'];

        try {
            $moderate ??= [new YandexGPTModerator(), 'moderate'];
            $result = $moderate((string)$before['title'], (string)$before['annotation']);
            if (!is_bool($result['is_educational'] ?? null)) {
                throw new UnexpectedValueException('Модель не вернула решение');
            }
        } catch (Throwable $e) {
            $result = null;
            error_log("YandexGPT moderation error for publication #{$id}: " . get_class($e));
        }

        $this->pdo->beginTransaction();
        try {
            if ($before !== $this->snapshot($id, $failures, true)) {
                $this->pdo->rollBack();
                return ['status' => 'skipped'];
            }
            $pub = new Publication($this->pdo);
            if ($result === null) {
                $this->db->insert('moderation_log', [
                    'publication_id' => $id,
                    'action' => 'api_failure',
                    'reason' => 'Сервис проверки не вернул корректный ответ.',
                ]);
                $exhausted = $failures + 1 >= self::MAX_FAILURES;
                $fields = ['moderation_type' => 'pending_manual'];
                if ($exhausted) {
                    $fields['moderated_at'] = date('Y-m-d H:i:s');
                    $fields['moderation_comment'] = 'Нужна ручная проверка после повторных ошибок сервиса.';
                }
                $pub->update($id, $fields);
                $this->pdo->commit();
                return ['status' => $exhausted ? 'manual' : 'api_failure'];
            }

            // В старых заказах оплата могла пройти ещё до публикации.
            $hasPayment = in_array($before['certificate_status'], ['paid', 'ready'], true) || (bool)$this->db->queryOne(
                "SELECT pc.id FROM publication_certificates pc
                   LEFT JOIN order_items oi ON oi.certificate_id = pc.id
                   LEFT JOIN orders o ON o.id = oi.order_id
                  WHERE pc.publication_id = ?
                    AND (pc.status IN ('paid', 'ready') OR o.payment_status IN ('succeeded','processing','pending','refunded'))
                  LIMIT 1", [$id]
            );
            $approve = $result['is_educational'];
            $reason = $result['reason'] ?? 'Без комментария';
            $fields = [
                'moderated_at' => date('Y-m-d H:i:s'),
                'gpt_confidence' => $result['confidence'],
            ];
            $duplicate = $this->duplicate((int)$before['user_id'], (string)$before['content']);
            if ($duplicate || (!$approve && $hasPayment)) {
                // Не записываем отказ и не меняем документ. Эта заявка больше не попадает в cron.
                $fields['moderation_type'] = 'pending_manual';
                $fields['moderation_comment'] = $duplicate ? 'Нужна ручная проверка. Текст почти или полностью совпадает с опубликованной работой автора.'
                    : 'Нужна ручная проверка работы с заказом. Мнение модели — ' . $reason;
                $pub->update($id, $fields);
                $this->pdo->commit();
                return ['status' => 'manual'];
            }
            $this->saveDecision($pub, $id, $result);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }

        if (!$hasPayment) {
            try {
                require_once __DIR__ . '/PublicationEmailChain.php';
                $chain = new PublicationEmailChain($this->pdo);
                if ($approve) $chain->scheduleInitialEmail($id);
                else $chain->scheduleRejectedEmail($id);
            } catch (Throwable $e) {
                error_log("Publication email chain error for #{$id}: " . get_class($e));
            }
        }
        return ['status' => $approve ? 'approved' : 'rejected', 'reason' => $reason];
    }
}
