<?php
/** Разовое напоминание авторам. Отправляем только из зафиксированной очереди. */
require_once __DIR__ . '/PublicationEmailChain.php';

final class PublicationResumeCampaign
{
    private const CODE = 'pub_resume_dec26';
    private Database $db;

    public function __construct(private PDO $pdo)
    {
        $this->db = new Database($pdo);
    }

    /** Один и тот же фильтр на момент отбора и непосредственно перед отправкой. */
    private function candidates(int $through, ?int $publicationId = null): array
    {
        $sql = "SELECT p.id AS publication_id,p.user_id,u.email,p.title,pc.price,
                       UNHEX(SHA2(LOWER(TRIM(u.email)),256)) AS recipient_hash
                FROM publications p
                JOIN users u ON u.id=p.user_id
                JOIN publication_certificates pc ON pc.publication_id=p.id AND pc.user_id=p.user_id
                WHERE p.id<=? AND p.status='published' AND p.source IN ('generator','upload')
                  AND COALESCE(p.redirect_to_slug,'')='' AND p.certificate_status='pending'
                  AND pc.status='pending' AND pc.price>0
                  AND TRIM(pc.author_name)<>'' AND TRIM(pc.author_name)=TRIM(u.full_name)
                  AND NOT EXISTS (SELECT 1 FROM publication_certificates c
                                  WHERE c.publication_id=p.id AND c.id<>pc.id)
                  AND NOT EXISTS (SELECT 1 FROM publications other JOIN publication_certificates c
                                  ON c.publication_id=other.id
                                  WHERE other.user_id=p.user_id AND other.title=p.title AND c.status IN ('paid','ready'))
                  AND NOT EXISTS (SELECT 1 FROM dismissed_pending_items di
                                  WHERE di.user_id=u.id AND di.item_type='publication_certificate' AND di.item_id=pc.id)
                  AND NOT EXISTS (SELECT 1 FROM email_unsubscribes eu WHERE eu.email=u.email OR eu.user_id=u.id)
                  AND NOT EXISTS (SELECT 1 FROM old_base_subscribers ob WHERE ob.email=u.email
                                  AND ob.status IN ('suppressed','complained','bounced','unsubscribed'))
                  AND NOT EXISTS (SELECT 1 FROM user_subscriptions s WHERE s.user_id=u.id AND s.status='active'
                                  AND (s.started_at IS NULL OR s.started_at<=NOW())
                                  AND (s.expires_at IS NULL OR s.expires_at>NOW()))
                  AND NOT EXISTS (SELECT 1 FROM order_items i JOIN orders o ON o.id=i.order_id
                                  WHERE i.certificate_id=pc.id AND (o.payment_status<>'failed' OR o.user_id<>u.id
                                  OR o.created_at>=NOW()-INTERVAL 7 DAY))
                  AND NOT EXISTS (SELECT 1 FROM email_events e WHERE e.recipient_email=u.email
                                  AND (e.touchpoint_code=? OR (e.delivery_status='failed'
                                  AND e.sent_at>=NOW()-INTERVAL 30 DAY)))";
        $params = [$through,self::CODE];
        if ($publicationId !== null) {
            $sql .= ' AND p.id=?';
            $params[] = $publicationId;
        }
        $authors = $addresses = [];
        foreach ($this->db->query($sql . ' ORDER BY p.id DESC', $params) as $row) {
            $hash = $row['recipient_hash'];
            if (isset($authors[$row['user_id']]) || isset($addresses[$hash])
                || !filter_var($row['email'], FILTER_VALIDATE_EMAIL)) continue;
            $authors[$row['user_id']] = $row;
            $addresses[$hash] = true;
        }
        return array_values($authors);
    }

    private function coolingDown(array $row): bool
    {
        $email = $row['email'];
        return $this->db->queryOne(
            "SELECT 1 FROM email_events WHERE recipient_email=? AND delivery_status='sent'
             AND sent_at>NOW()-INTERVAL 72 HOUR
             AND (email_type='publication' OR touchpoint_code IN ('payment_recovery','payment_recovery_2'))
             UNION ALL SELECT 1 FROM publication_email_log WHERE user_id=? AND status='sent'
             AND updated_at>NOW()-INTERVAL 72 HOUR LIMIT 1", [$email,$row['user_id']]
        ) || recipientRecentlyEmailed($this->pdo, $email, CHAIN_MIN_INTERVAL_MINUTES)
          || recipientReachedDailyCap($this->pdo, $email, CHAIN_DAILY_CAP_PER_RECIPIENT);
    }

    public function run(int $through, bool $send, bool $enqueue, int $limit = 20): array
    {
        $counts = ['eligible'=>0,'queued'=>0,'sent'=>0,'skipped'=>0,'deferred'=>0,'review'=>0,'busy'=>0];
        if (!$send || $enqueue) {
            $rows = $this->candidates($through);
            $counts['eligible'] = count($rows);
            if (!$send) {
                foreach ($rows as $row) if ($this->coolingDown($row)) $counts['deferred']++;
                return $counts;
            }
        }
        $lock = PublicationEmailChain::LOCK_NAME;
        if (!$this->db->queryOne('SELECT GET_LOCK(?,0) AS ok', [$lock])['ok']) {
            $counts['busy'] = 1;
            return $counts;
        }
        try {
            if ($enqueue) {
                foreach ($rows as $row) {
                    $counts['queued'] += $this->db->execute(
                        'INSERT INTO publication_resume_outbox (campaign,user_id,recipient_hash,publication_id,available_at)
                         VALUES (?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE id=id',
                        [self::CODE,$row['user_id'],$row['recipient_hash'],$row['publication_id']]
                    );
                }
                return $counts;
            }
            $limit = min(50,max(1,$limit));
            $batch = $this->db->query(
                "SELECT * FROM publication_resume_outbox WHERE campaign=? AND status='queued'
                 AND available_at<=NOW() AND publication_id<=? ORDER BY available_at,id LIMIT $limit",
                [self::CODE,$through]
            );
            foreach ($batch as $item) {
                $id = (int)$item['id'];
                $row = $this->candidates($through, (int)$item['publication_id'])[0] ?? null;
                if (!$row || $row['user_id'] != $item['user_id'] || $row['recipient_hash'] !== $item['recipient_hash']) {
                    $this->db->execute("UPDATE publication_resume_outbox SET status='skipped' WHERE id=?", [$id]);
                    $counts['skipped']++;
                    continue;
                }
                if ($this->coolingDown($row)) {
                    $this->defer($id);
                    $counts['deferred']++;
                    continue;
                }
                if (!$this->db->execute(
                    "UPDATE publication_resume_outbox SET status='sending' WHERE id=? AND status='queued'", [$id]
                )) continue;
                try {
                    $result = EmailDispatcher::send($this->message($row, $id));
                } catch (Throwable $e) {
                    if (PublicationEmailChain::recipientRejected($e)) {
                        $this->db->execute("UPDATE publication_resume_outbox SET status='skipped' WHERE id=?", [$id]);
                        $counts['skipped']++;
                        usleep(250000);
                        continue;
                    }
                    // Только подтверждённая блокировка ДО транспорта допускает повтор.
                    if (str_starts_with($e->getMessage(), 'EmailDispatcher:')) {
                        $this->defer($id);
                        $counts['deferred']++;
                    } else {
                        $this->db->execute("UPDATE publication_resume_outbox SET status='review' WHERE id=?", [$id]);
                        $counts['review']++;
                    }
                    break;
                }
                $this->db->execute(
                    "UPDATE publication_resume_outbox SET status='sent',message_id=? WHERE id=?",
                    [$result['message_id'],$id]
                );
                $counts['sent']++;
                usleep(250000);
            }
            return $counts;
        } finally {
            $this->db->queryOne('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    private function defer(int $id): void
    {
        $this->db->execute(
            "UPDATE publication_resume_outbox SET status='queued',available_at=NOW()+INTERVAL 3 HOUR WHERE id=?", [$id]
        );
    }

    private function message(array $row, int $id): array
    {
        $sender = CourseEmailChain::pickPersonalSender($row['email']);
        $sender_signature = $sender['from_name'];
        $unsubscribe_url = SITE_URL . '/pages/unsubscribe.php?token='
            . rawurlencode((new PublicationEmailChain($this->pdo))->generateUnsubscribeToken($row['email']));
        $actionUrl = generateMagicUrl($row['user_id'], '/sertifikat-publikacii/?id=' . (int)$row['publication_id'], 7,
            ['utm_source'=>'email','utm_medium'=>'trigger','utm_campaign'=>self::CODE]);
        $email_subject = 'Свидетельство к вашей публикации в «ФГОС-практикуме»';
        $title = mb_strimwidth(trim(strip_tags($row['title'])), 0, 130, '…');
        $price = number_format((float)$row['price'], 0, ',', ' ');
        $intro = "Ваш материал «{$title}» опубликован в журнале «ФГОС-практикум». Публикация бесплатна и останется доступной без оплаты.";
        $details = "Если вам нужен документ для портфолио, к работе можно оформить электронное свидетельство за $price ₽. Проверьте ФИО и место работы перед оплатой. Если возникнут сложности, ответьте на это письмо.";
        $action = 'Проверить данные и оформить свидетельство';
        ob_start();
        try {
            require __DIR__ . '/../includes/email-templates/publication_message.php';
            $html = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        return $sender + [
            'to_email'=>$row['email'],'subject'=>$email_subject,'html'=>$html,'text'=>$plain_text,
            'unsubscribe_url'=>$unsubscribe_url,
            'meta'=>['email_type'=>'publication','touchpoint_code'=>self::CODE,'user_id'=>$row['user_id'],
                     'chain_log_table'=>'publication_resume_outbox','chain_log_id'=>$id],
        ];
    }
}
