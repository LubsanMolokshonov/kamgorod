<?php
declare(strict_types=1);

/** Одно общее скользящее окно. После очистки в нём не больше 200 записей. */
final class FgosQuota
{
    public const GUEST = 3;
    public const MEMBER = 15;
    public const TOTAL = 200;

    public function __construct(private PDO $db, private string $secret)
    {
        if ($secret === '') {
            throw new InvalidArgumentException('Не задан ключ хеширования квот.');
        }
    }

    /** Как при входе на портал, доверяем X-Real-IP только за внутренним прокси. */
    public static function clientAddress(array $server): string
    {
        $peer = (string)($server['REMOTE_ADDR'] ?? '');
        $realIp = (string)($server['HTTP_X_REAL_IP'] ?? '');
        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (!filter_var($peer, FILTER_VALIDATE_IP)) {
            throw new UnexpectedValueException('Неизвестный адрес подключения.');
        }
        if (!filter_var($peer, FILTER_VALIDATE_IP, $public) && filter_var($realIp, FILTER_VALIDATE_IP, $public)) {
            $peer = $realIp;
        }
        return $peer;
    }

    /**
     * В квоту входят и неудачные вызовы провайдера. Сначала фиксируем бронь,
     * затем закрываем транзакцию, чтобы сетевой запрос не держал блокировку.
     * @return array{allowed:bool,remaining:int,login:bool,message:string}
     */
    public function reserve(?int $userId, string $sessionId, string $ip): array
    {
        $guest = $userId === null;
        $limit = $guest ? self::GUEST : self::MEMBER;
        $packed = inet_pton($ip);
        if ($packed === false || $sessionId === '' || (!$guest && $userId <= 0)) {
            throw new InvalidArgumentException('Невозможно определить ключ лимита.');
        }
        // Группируем IPv6 по /64. Общая сеть ДОУ не лишает сотрудника квоты после входа.
        $network = strlen($packed) === 16 ? substr($packed, 0, 8) : $packed;
        $actorHash = hash_hmac('sha256', 'fgos:' . ($guest ? "s:$sessionId" : "u:$userId"), $this->secret, true);
        $networkHash = hash_hmac('sha256', 'fgos:' . ($guest ? 'guest:' : 'member:') . $network, $this->secret, true);

        $this->db->beginTransaction();
        try {
            // В InnoDB UPDATE по PK ставит X-lock даже при совпадающем значении.
            $this->db->exec('UPDATE fgos_ai_usage SET reserved_at=0 WHERE id=1');
            if (!$this->db->query('SELECT id FROM fgos_ai_usage WHERE id=1')->fetchColumn()) {
                throw new RuntimeException('Счётчик не инициализирован.');
            }
            $now = time();
            $this->db->prepare('DELETE FROM fgos_ai_usage WHERE id>1 AND reserved_at <= ?')->execute([$now - 86400]);
            $stmt = $this->db->prepare('SELECT COUNT(*), SUM(actor_hash = ?), SUM(network_hash = ?) FROM fgos_ai_usage WHERE id>1');
            $stmt->execute([$actorHash, $networkHash]);
            [$total, $used, $shared] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
            $login = false;
            $message = '';
            if ($total >= self::TOTAL) {
                $message = 'Общий лимит ИИ на сутки исчерпан. Поиск по документам работает без ограничений.';
            } elseif ($used >= $limit || $shared >= ($guest ? 8 : 45)) {
                $login = $guest;
                $message = $guest
                    ? 'Бесплатные вопросы без входа закончились. После входа доступны 15 вопросов за 24 часа.'
                    : 'Лимит ИИ для аккаунта или сети исчерпан. Попробуйте позже или воспользуйтесь поиском.';
            } else {
                $insert = $this->db->prepare('INSERT INTO fgos_ai_usage (reserved_at, actor_hash, network_hash) VALUES (?, ?, ?)');
                $insert->execute([$now, $actorHash, $networkHash]);
            }
            $this->db->commit();
            return [
                'allowed' => $message === '',
                'remaining' => $message === '' ? min($limit - $used - 1, self::TOTAL - $total - 1, ($guest ? 8 : 45) - $shared - 1) : 0,
                'login' => $login,
                'message' => $message,
            ];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
