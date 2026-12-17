<?php
/**
 * События публикации. Черновик свидетельства есть уже при отправке материала,
 * поэтому заявка на оплату определяется только по связанному заказу.
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/CourseEmailChain.php';
require_once __DIR__ . '/../includes/email-helper.php';

class PublicationEmailChain {
    private Database $db;
    private bool $hasResumeOutbox = false;
    private const MAX_ATTEMPTS = 3;
    private const BATCH_SIZE = 50;
    private const MAX_AGE_DAYS = 30;
    public const LOCK_NAME = 'fgos_publication_email';

    public function __construct(private PDO $pdo) {
        $this->db = new Database($pdo);
    }

    public function scheduleInitialEmail($publicationId) {
        return $this->scheduleFirst((int)$publicationId, 'published', 'pub_cert_2h');
    }

    public function scheduleRejectedEmail($publicationId) {
        return $this->scheduleFirst((int)$publicationId, 'rejected', 'pub_rejected_24h');
    }

    private function scheduleFirst(int $id, string $status, string $code): bool {
        return $this->db->execute(
            "INSERT IGNORE INTO publication_email_log
                (publication_id,user_id,touchpoint_id,email,status,scheduled_at)
             SELECT p.id,u.id,t.id,u.email,'pending',DATE_ADD(NOW(), INTERVAL t.delay_hours HOUR)
             FROM publications p JOIN users u ON u.id=p.user_id
             JOIN publication_email_touchpoints t ON t.code=? AND t.is_active=1
             WHERE p.id=? AND p.status=? AND p.source IN ('generator','upload')
               AND p.certificate_status IN ('none','pending')
               AND NOT EXISTS (SELECT 1 FROM email_unsubscribes eu WHERE eu.email=u.email OR eu.user_id=u.id)",
            [$code, $id, $status]
        ) > 0;
    }

    /** В режиме проверки не меняем очередь, не выдаём ссылок и не вызываем почтовый API. */
    public function processPendingEmails(bool $send = false): array {
        $counts = ['eligible'=>0, 'sent'=>0, 'failed'=>0, 'skipped'=>0, 'deferred'=>0, 'busy'=>0];
        if (!$send) return $this->processBatch(false, $counts);
        if (!EMAIL_SENDING_ENABLED) return $counts;

        // Общая блокировка и для разового возврата авторов. После остановки процесса
        // MySQL освободит её сам, даже если его выполнение заняло более десяти минут.
        if (!$this->db->queryOne('SELECT GET_LOCK(?, 0) AS acquired', [self::LOCK_NAME])['acquired']) {
            $counts['busy'] = 1;
            return $counts;
        }
        try {
            return $this->processBatch(true, $counts);
        } finally {
            $this->db->queryOne('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        }
    }

    /** Одна строка на работу. Неоднозначные документы и расходящихся владельцев исключаем. */
    private function publications(?int $id = null): array {
        $sql = "SELECT p.id AS publication_id,p.user_id,p.title AS publication_title,p.status AS pub_status,
                       p.published_at,p.moderated_at,p.moderation_comment,
                       UNIX_TIMESTAMP(p.created_at) AS created_ts,
                       u.full_name,u.email,pc.price AS cert_price,
                       (SELECT MAX(CASE WHEN item.is_free_promotion=1 OR item.covered_by_subscription=1
                                        THEN 0 ELSE item.price END)
                        FROM order_items item WHERE item.order_id=o.id AND item.certificate_id=pc.id
                        HAVING COUNT(*)=1) AS order_cert_price,
                       o.id AS order_id,o.payment_status,UNIX_TIMESTAMP(o.created_at) AS order_ts,
                       EXISTS (SELECT 1 FROM publication_email_log l
                               JOIN publication_email_touchpoints tp ON tp.id=l.touchpoint_id
                               WHERE l.publication_id=p.id AND l.status='sent'
                                 AND tp.chain_type='payment_reminder') AS prior_payment_mail
                FROM publications p JOIN users u ON p.user_id=u.id
                JOIN publication_certificates pc ON pc.publication_id=p.id AND pc.user_id=p.user_id
                LEFT JOIN orders o ON o.id=(
                    SELECT oi.order_id FROM order_items oi JOIN orders ord ON ord.id=oi.order_id
                    WHERE oi.certificate_id=pc.id
                    ORDER BY (ord.payment_status IN ('succeeded','refunded','processing')) DESC,
                             (ord.payment_status='pending') DESC, oi.order_id DESC LIMIT 1
                )
                WHERE p.source IN ('generator','upload') AND p.status IN ('published','rejected')
                  AND p.created_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                  AND p.certificate_status IN ('none','pending') AND pc.status='pending'
                  AND NOT EXISTS (SELECT 1 FROM publication_email_log l WHERE l.email=u.email
                                  AND l.status='skipped' AND l.error_message='Сервис отклонил адрес получателя'
                                  AND l.updated_at>NOW()-INTERVAL 30 DAY)
                  AND TRIM(pc.author_name)<>'' AND TRIM(pc.author_name)=TRIM(u.full_name)
                  AND COALESCE(p.redirect_to_slug,'')='' AND pc.price>0
                  AND NOT EXISTS (SELECT 1 FROM dismissed_pending_items di
                                  WHERE di.user_id=u.id AND di.item_type='publication_certificate' AND di.item_id=pc.id)
                  AND NOT EXISTS (SELECT 1 FROM old_base_subscribers ob WHERE ob.email=u.email
                                  AND ob.status IN ('suppressed','complained','bounced','unsubscribed'))
                  AND NOT EXISTS (SELECT 1 FROM publications other JOIN publication_certificates c ON c.publication_id=other.id
                                  WHERE other.user_id=p.user_id AND other.title=p.title AND c.status IN ('paid','ready'))
                  AND NOT EXISTS (SELECT 1 FROM publication_certificates alt
                                  WHERE alt.publication_id=p.id AND alt.id<>pc.id)
                  AND NOT EXISTS (SELECT 1 FROM email_unsubscribes eu WHERE eu.email=u.email OR eu.user_id=u.id)
                  AND (o.id IS NULL OR (o.payment_status='pending' AND o.final_amount>0
                       AND o.user_id=p.user_id AND o.subscription_plan_id IS NULL
                       AND NOT EXISTS (SELECT 1 FROM order_items it WHERE it.order_id=o.id
                                       AND it.course_enrollment_id IS NOT NULL)
                       AND NOT EXISTS (
                           SELECT 1 FROM order_items it
                           LEFT JOIN publication_certificates doc ON doc.id=it.certificate_id
                           LEFT JOIN publications work ON work.id=doc.publication_id AND work.user_id=o.user_id
                           WHERE it.order_id=o.id AND it.certificate_id IS NOT NULL
                             AND (work.id IS NULL OR work.status<>'published' OR doc.user_id<>o.user_id))
                       AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN orders alt ON alt.id=oi.order_id
                           WHERE oi.certificate_id=pc.id AND alt.payment_status='pending' AND alt.id<>o.id)))
                  AND (p.status='rejected' OR NOT EXISTS (
                     SELECT 1 FROM user_subscriptions us WHERE us.user_id=u.id AND us.status='active'
                     AND (us.started_at IS NULL OR us.started_at<=NOW())
                     AND (us.expires_at IS NULL OR us.expires_at>NOW())))
                  AND (p.status<>'rejected' OR NOT EXISTS (
                     SELECT 1 FROM publications other WHERE other.user_id=p.user_id AND other.status='published'
                     AND other.created_at>=LEAST(p.created_at,DATE_SUB(NOW(), INTERVAL 24 HOUR))))";
        $params = [self::MAX_AGE_DAYS];
        if ($id !== null) {
            $sql .= ' AND p.id=?';
            $params[] = $id;
        }
        return $this->db->query($sql, $params);
    }

    private function chain(array $pub): ?string {
        if ($pub['pub_status'] === 'rejected') return $pub['order_id'] ? null : 'rejected_retry';
        if ($pub['pub_status'] !== 'published') return null;
        if ($pub['order_id']) return $pub['payment_status'] === 'pending' ? 'payment_reminder' : null;
        // Старую ошибочную серию не заменяем второй серией для той же работы.
        return $pub['prior_payment_mail'] ? null : 'cert_reminder';
    }

    private function dueAt(array $pub, array $tp): int {
        // PHP записывает published_at/moderated_at по Москве, created_at задаёт MySQL.
        // Время постановки и отправки вычисляем на шкале БД, включая отложенную модерацию.
        $anchor = match ($tp['chain_type']) {
            'payment_reminder' => (int)$pub['order_ts'],
            'rejected_retry' => strtotime($pub['moderated_at'] ?? '') ?: 0,
            default => strtotime($pub['published_at'] ?? '') ?: 0,
        };
        return max((int)$pub['created_ts'], $anchor) + 3600 * (int)$tp['delay_hours'];
    }

    /** После остановки процесса сверяем журнал до проверки лимитов и устаревших записей. */
    private function reconcileInterrupted(array &$counts): void {
        $rows = $this->db->query(
            "SELECT l.id, (SELECT MAX(e.sent_at) FROM email_events e
                           WHERE e.chain_log_table='publication_email_log'
                           AND e.chain_log_id=l.id AND e.delivery_status='sent') AS delivered
             FROM publication_email_log l WHERE l.status='pending' AND (l.error_message='sending' OR l.attempts>=?)",
            [self::MAX_ATTEMPTS]
        );
        foreach ($rows as $row) {
            if ($row['delivered']) {
                $this->db->execute(
                    "UPDATE publication_email_log SET status='sent',sent_at=?,error_message=NULL WHERE id=? AND status='pending'",
                    [$row['delivered'], $row['id']]
                );
            } else {
                $this->finish($row['id'], 'failed', 'Исход предыдущей отправки требует сверки');
                $counts['failed']++;
            }
        }
    }

    private function processBatch(bool $send, array $counts): array {
        if ($send) $this->reconcileInterrupted($counts);
        $this->hasResumeOutbox = (bool)$this->pdo->query(
            "SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='publication_resume_outbox'"
        )->fetchColumn();
        $now = (int)$this->pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
        $points = [];
        foreach ($this->db->query("SELECT * FROM publication_email_touchpoints WHERE is_active=1") as $tp) {
            $points[$tp['chain_type']][] = $tp;
        }
        $logs = [];
        $obsolete = [];
        foreach ($this->db->query(
            "SELECT l.*,UNIX_TIMESTAMP(l.scheduled_at) AS scheduled_ts
             FROM publication_email_log l JOIN publications p ON p.id=l.publication_id
             WHERE l.status='pending' OR p.created_at>=DATE_SUB(NOW(), INTERVAL ? DAY)",
            [self::MAX_AGE_DAYS]
        ) as $entry) {
            $logs[$entry['publication_id']][$entry['touchpoint_id']] = $entry;
            if ($entry['status']==='pending') $obsolete[$entry['id']] = true;
        }

        $new = [];
        $due = [];
        foreach ($this->publications() as $pub) {
            if (!filter_var($pub['email'], FILTER_VALIDATE_EMAIL)) continue;
            $chain = $this->chain($pub);
            foreach ($points[$chain] ?? [] as $tp) {
                $entry = $logs[$pub['publication_id']][$tp['id']] ?? null;
                $at = $this->dueAt($pub, $tp);
                // После простоя не воспроизводим всю историю касаний подряд.
                if ($at <= $now - 86400) continue;
                if ($entry) {
                    if ($entry['status'] !== 'pending' || $entry['user_id'] != $pub['user_id']
                        || $entry['error_message'] === 'sending' || $entry['attempts'] >= self::MAX_ATTEMPTS
                        || strcasecmp($entry['email'], $pub['email']) !== 0) continue;
                    unset($obsolete[$entry['id']]);
                    $at = max($at, (int)$entry['scheduled_ts']);
                } else {
                    $new[] = [$pub['publication_id'], $pub['user_id'], $tp['id'], $pub['email'], $at];
                }
                if ($at <= $now) $due[] = [$pub, $tp];
            }
        }

        if ($send) {
            foreach (array_chunk(array_keys($obsolete), 200) as $ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $counts['skipped'] += $this->db->execute(
                    "UPDATE publication_email_log SET status='skipped',error_message='Условия отправки изменились'
                     WHERE status='pending' AND id IN ($in)", $ids
                );
            }
            foreach (array_chunk($new, 100) as $batch) {
                $rows = implode(',', array_fill(0, count($batch), "(?,?,?,?,'pending',FROM_UNIXTIME(?))"));
                $this->db->execute(
                    "INSERT IGNORE INTO publication_email_log
                     (publication_id,user_id,touchpoint_id,email,status,scheduled_at) VALUES $rows",
                    array_merge(...$batch)
                );
            }
        }
        // В рамках одного автора выбираем новую работу, затем самое позднее касание.
        usort($due, static fn($a,$b) => [$b[0]['publication_id'], $b[1]['delay_hours']]
                                     <=> [$a[0]['publication_id'], $a[1]['delay_hours']]);
        $seen = [];
        foreach ($due as [$pub, $tp]) {
            if ($counts['eligible'] >= self::BATCH_SIZE) break;
            $email = strtolower($pub['email']);
            if (isset($seen[$email]) || $this->recentlyContacted($pub)) {
                $counts['deferred']++;
                continue;
            }
            if (!$send) {
                $counts['eligible']++;
                $seen[$email] = true;
                continue;
            }
            $log = $this->db->queryOne(
                "SELECT l.id,l.attempts FROM publication_email_log l
                 JOIN publication_email_touchpoints t ON t.id=l.touchpoint_id
                 WHERE l.publication_id=? AND l.touchpoint_id=? AND l.status='pending'
                   AND l.user_id=? AND l.email=? AND l.scheduled_at<=NOW() AND t.is_active=1",
                [$pub['publication_id'],$tp['id'],$pub['user_id'],$pub['email']]
            );
            if (!$log) continue;
            $fresh = $this->publications((int)$pub['publication_id'])[0] ?? null;
            if (!$fresh || $this->chain($fresh) !== $tp['chain_type'] ||
                $fresh['order_id'] != $pub['order_id'] || $fresh['user_id'] != $pub['user_id'] ||
                strcasecmp($fresh['email'],$pub['email']) !== 0 || $this->dueAt($fresh,$tp) > $now) {
                $this->finish($log['id'], 'skipped', 'Состояние изменилось перед отправкой');
                $counts['skipped']++;
                continue;
            }
            $seen[$email] = true;
            $counts['eligible']++;
            $counts[$this->deliver($log, $fresh, $tp)]++;
        }
        return $counts;
    }

    private function recentlyContacted(array $pub): bool {
        // Отдельный журнал учитывает и принятые сервисом письма без записи трекинга.
        if ($this->hasResumeOutbox && $this->db->queryOne(
            "SELECT 1 FROM publication_resume_outbox WHERE campaign='pub_resume_dec26'
             AND (user_id=? OR recipient_hash=?) AND status IN ('queued','sending','sent','review','skipped')
             AND updated_at > NOW() - INTERVAL 7 DAY LIMIT 1",
            [$pub['user_id'], hash('sha256', strtolower(trim($pub['email'])), true)]
        )) return true;
        // До перехода на NOW() в sent_at ставилось локальное время PHP (+3 ч).
        // В журнале цепочки updated_at — автоматическая метка БД на переходе в sent.
        $recent = $this->db->queryOne(
            "SELECT 1 FROM publication_email_log WHERE (user_id=? OR email=?)
               AND (status IN ('sent','failed') OR (status='pending' AND error_message='sending'))
               AND updated_at > NOW() - INTERVAL 24 HOUR
             UNION ALL
             SELECT 1 FROM email_events WHERE (user_id=? OR recipient_email=?)
               AND delivery_status='sent'
               AND ((email_type='publication' AND touchpoint_code='pub_resume_dec26'
                     AND sent_at > NOW() - INTERVAL 7 DAY)
                 OR ((email_type='publication' OR touchpoint_code IN ('payment_recovery','payment_recovery_2'))
                     AND sent_at > NOW() - INTERVAL 24 HOUR))
             LIMIT 1", [$pub['user_id'],$pub['email'],$pub['user_id'],$pub['email']]
        );
        return $recent || recipientRecentlyEmailed($this->pdo, $pub['email'], CHAIN_MIN_INTERVAL_MINUTES)
            || recipientReachedDailyCap($this->pdo, $pub['email'], CHAIN_DAILY_CAP_PER_RECIPIENT);
    }

    public static function recipientRejected(Throwable $e): bool {
        return str_starts_with($e->getMessage(), 'Unisender:')
            && str_ends_with($e->getMessage(), '(HTTP 400, code 204)');
    }

    private function deliver(array $log, array $pub, array $tp): string {
        $id = (int)$log['id'];
        $claimed = $this->db->execute(
            "UPDATE publication_email_log SET attempts=attempts+1,error_message='sending'
             WHERE id=? AND status='pending' AND attempts=?", [$id,$log['attempts']]
        );
        if (!$claimed) return 'skipped';

        $h17 = null;
        if ($tp['code'] === 'pub_pay_3d' && $tp['email_template'] === 'publication_pay_3d'
            && is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            require_once __DIR__ . '/EmailGrowthExperiment.php';
            $userId = (int)$pub['user_id'];
            $publicationId = (int)$pub['publication_id'];
            $h17 = EmailGrowthExperiment::variant($this->pdo, 17, $userId, $publicationId);
            if ($h17 === 'A') {
                // Контроль без письма. Снимаем попытку, зарезервированную при захвате записи.
                $skipped = $this->db->execute(
                    "UPDATE publication_email_log SET status='skipped',attempts=attempts-1,sent_at=NULL,
                     error_message='H17: контроль без третьего письма'
                     WHERE id=? AND status='pending' AND error_message='sending'", [$id]
                );
                if ($skipped) {
                    EmailGrowthExperiment::event($this->pdo, 17, $userId, 'skipped', $publicationId);
                }
                return 'skipped';
            }
            if ($h17 === 'B') {
                $pub['h17_help'] = true;
            }
        }

        try {
            EmailDispatcher::send($this->message($pub, $tp, $id));
        } catch (Throwable $e) {
            if (self::recipientRejected($e)) {
                return $this->finish($id, 'skipped', 'Сервис отклонил адрес получателя');
            }
            if ($e instanceof RuntimeException && str_starts_with($e->getMessage(), 'EmailDispatcher:')) {
                $this->db->execute(
                    "UPDATE publication_email_log SET attempts=attempts-1,scheduled_at=NOW()+INTERVAL 30 MINUTE,
                     error_message='Отложено по лимиту' WHERE id=? AND status='pending'", [$id]
                );
                return 'deferred';
            }
            if (str_contains($e->getMessage(), 'HTTP 0') || str_contains($e->getMessage(), 'invalid JSON response')) {
                return $this->finish($id, 'failed', 'Нет подтверждения от сервиса, требуется сверка');
            }
            if ($log['attempts'] + 1 >= self::MAX_ATTEMPTS) {
                return $this->finish($id, 'failed', 'Исчерпаны попытки отправки');
            }
            $this->db->execute(
                "UPDATE publication_email_log SET scheduled_at=NOW()+INTERVAL ? MINUTE,
                 error_message='Повтор после ошибки отправки' WHERE id=? AND status='pending'",
                [$log['attempts'] ? 60 : 15, $id]
            );
            return 'deferred';
        }
        $status = $this->finish($id, 'sent');
        if ($h17 === 'B') {
            EmailGrowthExperiment::event($this->pdo, 17, $userId, 'sent', $publicationId);
        }
        return $status;
    }

    private function finish(int $id, string $status, ?string $reason = null): string {
        $this->db->execute(
            "UPDATE publication_email_log SET status=?,error_message=?,sent_at=IF(?='sent',NOW(),NULL)
             WHERE id=? AND status='pending'", [$status,$reason,$status,$id]
        );
        return $status;
    }

    /**
     * Отменить все pending-письма для публикации (при оплате)
     */
    public function cancelForPublication($publicationId) {
        $result = $this->db->execute(
            "UPDATE publication_email_log
             SET status = 'skipped', updated_at = NOW()
             WHERE publication_id = ? AND status = 'pending'",
            [$publicationId]
        );

        $this->log("CANCEL | Publication {$publicationId} | Cancelled {$result} pending emails");
        return $result;
    }

    /**
     * Статистика для админки
     */
    public function getStats($days = 30) {
        $since = date('Y-m-d', strtotime("-{$days} days"));

        return [
            'total_sent' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM publication_email_log
                 WHERE status = 'sent' AND sent_at >= ?", [$since]
            )['count'],

            'total_pending' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM publication_email_log WHERE status = 'pending'"
            )['count'],

            'total_failed' => $this->db->queryOne(
                "SELECT COUNT(*) as count FROM publication_email_log
                 WHERE status = 'failed' AND created_at >= ?", [$since]
            )['count'],

            'by_touchpoint' => $this->db->query(
                "SELECT t.code, t.name, t.chain_type,
                        COUNT(CASE WHEN pel.status = 'sent' THEN 1 END) as sent,
                        COUNT(CASE WHEN pel.status = 'pending' THEN 1 END) as pending,
                        COUNT(CASE WHEN pel.status = 'failed' THEN 1 END) as failed,
                        COUNT(CASE WHEN pel.status = 'skipped' THEN 1 END) as skipped
                 FROM publication_email_touchpoints t
                 LEFT JOIN publication_email_log pel ON t.id = pel.touchpoint_id
                 GROUP BY t.id
                 ORDER BY t.display_order"
            )
        ];
    }

    private function message(array $pub, array $tp, int $id): array {
        $sender = CourseEmailChain::pickPersonalSender($pub['email']);
        $unsubscribe = SITE_URL . '/pages/unsubscribe.php?token=' . rawurlencode($this->generateUnsubscribeToken($pub['email']));
        $certificate_price = $pub['cert_price'];
        $h06Preview = false;
        if ($tp['chain_type'] === 'payment_reminder' && $tp['code'] === 'pub_pay_1h'
            && $tp['email_template'] === 'publication_pay_1h') {
            // Цена конкретной позиции до общих скидок заказа. Исправление действует и без H06.
            $certificate_price = (float)($pub['order_cert_price'] ?? $certificate_price);
            if ($pub['order_id'] && isset($pub['order_cert_price']) && $certificate_price > 0
                && $certificate_price === (float)$pub['cert_price']) {
                require_once __DIR__ . '/EmailGrowthH06.php';
                $h06Preview = EmailGrowthH06::usePreview($this->pdo, $pub);
            }
        }
        $target = match ($tp['chain_type']) {
            'cert_reminder' => '/sertifikat-publikacii/?id=' . (int)$pub['publication_id'],
            'payment_reminder' => $h06Preview ? '/sertifikat-publikacii/?id=' . (int)$pub['publication_id'] : '/korzina/',
            'rejected_retry' => '/opublikovat/',
        };
        $url = generateMagicUrl($pub['user_id'], $target, 7, [
            'utm_source'=>'email', 'utm_medium'=>'trigger',
            'utm_campaign'=>'publication_chain', 'utm_content'=>$tp['code'],
        ]);

        $template = $tp['email_template'];
        $valid = match ($tp['chain_type']) {
            'cert_reminder' => ['publication_cert_2h','publication_cert_24h','publication_cert_3d','publication_cert_7d'],
            'payment_reminder' => ['publication_pay_1h','publication_pay_24h','publication_pay_3d'],
            'rejected_retry' => ['publication_rejected_24h'],
        };
        if (!in_array($template, $valid, true)) {
            throw new RuntimeException('Неизвестный шаблон публикации');
        }
        $publication_title = $pub['publication_title'];
        $subscription_only = defined('PRICING_AB_ACTIVE') && PRICING_AB_ACTIVE;
        $certificate_url = $cabinet_url = $submit_url = $url;
        $unsubscribe_url = $unsubscribe;
        $sender_signature = $sender['from_name'];
        $moderation_comment = $pub['moderation_comment'];
        ob_start();
        try {
            require __DIR__ . '/../includes/email-templates/' . $template . '.php';
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $sender + [
            'to_email'=>$pub['email'], 'to_name'=>$pub['full_name'],
            'subject'=>$email_subject, 'html'=>$html, 'text'=>$plain_text,
            'unsubscribe_url'=>$unsubscribe,
            'meta'=>[
                'email_type'=>'publication','touchpoint_code'=>$tp['code'],
                'chain_log_id'=>$id,'chain_log_table'=>'publication_email_log','user_id'=>$pub['user_id'],
            ],
        ];
    }

    public function isUnsubscribed($email) {
        $result = $this->db->queryOne(
            "SELECT id FROM email_unsubscribes WHERE email = ?",
            [$email]
        );
        return !empty($result);
    }

    public function generateUnsubscribeToken($email) {
        $hash = substr(md5($email . SITE_URL), 0, 16);
        return base64_encode($email . ':' . $hash);
    }

    private function log($message) {
        $logFile = BASE_PATH . '/logs/publication-email-chain.log';
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[{$timestamp}] {$message}\n";

        $logDir = dirname($logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }

        error_log($logMessage, 3, $logFile);
    }
}
