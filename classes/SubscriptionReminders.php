<?php
declare(strict_types=1);

/** Напоминания о ручном продлении и предупреждения о предстоящем списании. */
final class SubscriptionReminders
{
    public function __construct(
        private PDO $db,
        private bool $autoRenewEnabled,
        private int $noticeDays,
        private int $leadDays
    ) {}

    /** Без обработчика только считаем кандидатов. Отправка должна явно вернуть true. */
    public function run(?callable $send = null): array
    {
        $stats = ['busy' => false, 'manual_due' => 0, 'auto_due' => 0, 'sent' => 0, 'noticed' => 0, 'errors' => 0];
        if ($send) {
            // Единая блокировка для cron на хосте и в контейнере. При разрыве соединения MySQL снимет её сам.
            $lock = $this->db->query("SELECT GET_LOCK('fgos_subscription_reminders', 0)")->fetchColumn();
            if ($lock === null || $lock === false) throw new RuntimeException('Не удалось получить блокировку напоминаний');
            if ((int)$lock !== 1) {
                $stats['busy'] = true;
                return $stats;
            }
        }
        try {
            $this->batch(false, $send, $stats);
            if ($this->autoRenewEnabled) $this->batch(true, $send, $stats);
            return $stats;
        } finally {
            if ($send) $this->db->query("SELECT RELEASE_LOCK('fgos_subscription_reminders')")->closeCursor();
        }
    }

    private function batch(bool $auto, ?callable $send, array &$stats): void
    {
        $now = new DateTimeImmutable((string)$this->db->query('SELECT CURRENT_TIMESTAMP')->fetchColumn(), new DateTimeZone('UTC'));
        // Предупреждение отсчитываем от начала списаний. После этой даты обещать будущее списание уже поздно.
        $lead = $auto ? max(0, $this->leadDays) : 0;
        $days = $auto ? max(0, $this->noticeDays) : 3;
        $from = $now->modify("+$lead days");
        $bounds = [$from->format('Y-m-d H:i:s'), $from->modify("+$days days")->format('Y-m-d H:i:s')];
        $marker = $auto ? 'renewal_notice_sent_at' : 'expiry_reminder_sent_at';
        $automatic = $this->autoRenewEnabled
            ? "(s.auto_renew=1 AND TRIM(COALESCE(s.yookassa_payment_method_id,''))<>'')"
            : '(1=0)';
        $mode = $auto ? $automatic : "NOT $automatic";
        $eligible = "s.status='active' AND (s.started_at IS NULL OR s.started_at<=CURRENT_TIMESTAMP)
            AND s.expires_at>CURRENT_TIMESTAMP AND s.expires_at>? AND s.expires_at<=?
            AND $mode AND (s.$marker IS NULL OR s.$marker<s.last_renewed_at)
            AND NOT EXISTS (SELECT 1 FROM user_subscriptions other
                WHERE other.user_id=s.user_id AND other.id<>s.id AND other.status='active'
                  AND (other.expires_at IS NULL OR other.expires_at>CURRENT_TIMESTAMP))";

        // После ошибки сдвигаем проверенную запись за ещё не обработанные, сохраняя лимит 50 на каждый вид письма.
        $query = $this->db->prepare("SELECT s.id, s.user_id, s.expires_at FROM user_subscriptions s
            WHERE $eligible ORDER BY s.updated_at, s.expires_at, s.id LIMIT 50");
        $query->execute($bounds);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $stats[$auto ? 'auto_due' : 'manual_due'] = count($rows);
        if (!$send || !$rows) return;

        $period = "id=? AND user_id=? AND expires_at=? AND status='active'";
        $check = $this->db->prepare("SELECT 1 FROM user_subscriptions s WHERE $eligible AND s.id=? AND s.user_id=? AND s.expires_at=?");
        $success = $this->db->prepare("UPDATE user_subscriptions SET $marker=CURRENT_TIMESTAMP WHERE $period");
        $failure = $this->db->prepare("UPDATE user_subscriptions SET updated_at=CURRENT_TIMESTAMP WHERE $period");
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $userId = (int)$row['user_id'];
            $key = [$id, $userId, $row['expires_at']];
            // Во время отправки предыдущих писем уже могли оформить новый срок или отвязать карту.
            $check->execute([...$bounds, ...$key]);
            if (!$check->fetchColumn()) continue;
            try {
                if ($send($auto, $userId, $id) !== true) throw new RuntimeException('Отправка не подтверждена');
            } catch (Throwable $e) {
                $stats['errors']++;
                $failure->execute($key);
                error_log('Ошибка напоминания о подписке #' . $id . ' (' . get_class($e) . ')');
                continue;
            }
            $success->execute($key);
            $stats[$auto ? 'noticed' : 'sent']++;
        }
    }
}
