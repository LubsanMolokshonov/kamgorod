<?php
/** Воронка по дню начала работы. Поздняя оплата относится к исходному черновику. */
class AIGeneratorAnalytics
{
    private Database $db;
    private array $daily = [];

    public function __construct(PDO $pdo)
    {
        $this->db = new Database($pdo);
    }

    public function linkSession(string $sessionToken, string $phpSessionId): void
    {
        if ($phpSessionId === '' || $sessionToken === '') return;
        $this->db->execute(
            "INSERT INTO article_generation_links (generation_id,visit_id)
             SELECT s.id,v.id FROM article_generation_sessions s
             JOIN ai_generator_visits v ON v.php_session_id=?
             WHERE s.session_token=? LIMIT 1 ON DUPLICATE KEY UPDATE visit_id=article_generation_links.visit_id",
            [$phpSessionId,$sessionToken]
        );
    }

    private const ZERO = [
        'visits'=>0,'linked_visits'=>0,'sessions_started'=>0,'topics'=>0,'generated'=>0,
        'published'=>0,'in_cart'=>0,'ordered'=>0,'paid_total'=>0,'paid_individual'=>0,
        'paid_in_order'=>0,'revenue'=>0.0,'revenue_individual'=>0.0,'revenue_in_order'=>0.0,
    ];

    public function getTotals(string $startDate, string $endDate): array
    {
        $sum = self::ZERO;
        foreach ($this->getDailyBreakdown($startDate, $endDate) as $day) {
            foreach (self::ZERO as $key => $_) $sum[$key] += $day[$key];
        }
        $percent = static fn($n,$d) => $d > 0 ? round($n * 100 / $d,1) : 0;
        return $sum + [
            'conv_visit_to_session'=>$percent($sum['linked_visits'],$sum['visits']),
            'conv_session_to_generated'=>$percent($sum['generated'],$sum['sessions_started']),
            'conv_generated_to_published'=>$percent($sum['published'],$sum['generated']),
            'conv_published_to_paid'=>$percent($sum['paid_total'],$sum['published']),
        ];
    }

    /** Входные даты из админки по Москве, created_at на сервере MySQL в UTC. */
    public function getDailyBreakdown(string $startDate, string $endDate): array
    {
        $key = $startDate . '/' . $endDate;
        if (isset($this->daily[$key])) return $this->daily[$key];
        $utc = static fn(string $d) => gmdate('Y-m-d H:i:s',
            (new DateTimeImmutable($d,new DateTimeZone('Europe/Moscow')))->getTimestamp());
        $bounds = [$utc($startDate),$utc($endDate)];
        $days = [];
        foreach ($this->db->query(
            "SELECT DATE(v.created_at + INTERVAL 3 HOUR) AS d,COUNT(*) AS visits,
                    SUM(EXISTS(SELECT 1 FROM article_generation_links l WHERE l.visit_id=v.id)) AS linked
             FROM ai_generator_visits v WHERE v.created_at BETWEEN ? AND ?
             AND LOWER(COALESCE(v.user_agent,'')) NOT REGEXP 'bot|spider|crawler|headless|curl/|wget/|python-requests|preview'
             GROUP BY d", $bounds
        ) as $v) {
            $days[$v['d']] = ['date'=>$v['d'],'visits'=>(int)$v['visits'],'linked_visits'=>(int)$v['linked']] + self::ZERO;
        }

        // Для каждой сессии берём один исход. Успешный платёж приоритетнее старых и повторных попыток.
        $rows = $this->db->query(
            "WITH attempts AS (
                SELECT s.id AS sid,DATE(s.created_at + INTERVAL 3 HOUR) AS d,
                       COALESCE(TRIM(s.topic),'')<>'' AS topic,s.generation_count>0 AS `generated`,
                       p.id IS NOT NULL AS published,pc.publication_date IS NOT NULL AS in_cart,
                       o.id IS NOT NULL AS ordered,
                       CASE WHEN o.payment_status='succeeded' AND o.final_amount>0
                            AND COALESCE(o.yookassa_payment_id,'')<>'' AND oi.price>0
                            AND oi.is_free_promotion=0 AND oi.covered_by_subscription=0
                            THEN o.id END AS paid_id,
                       oi.price,o.final_amount
                FROM article_generation_sessions s
                LEFT JOIN publications p ON p.id=s.publication_id AND p.source='generator' AND p.status='published'
                LEFT JOIN publication_certificates pc ON pc.publication_id=p.id AND pc.user_id=p.user_id
                LEFT JOIN order_items oi ON oi.certificate_id=pc.id
                LEFT JOIN orders o ON o.id=oi.order_id AND o.user_id=p.user_id
                WHERE s.created_at BETWEEN ? AND ?
             ), ranked AS (
                SELECT *,ROW_NUMBER() OVER (PARTITION BY sid ORDER BY paid_id IS NULL,paid_id,ordered DESC,in_cart DESC) AS rn
                FROM attempts
             )
             SELECT r.*,
                    (SELECT COUNT(*) FROM order_items i WHERE i.order_id=r.paid_id) AS items,
                    (SELECT SUM(i.price) FROM order_items i WHERE i.order_id=r.paid_id
                     AND i.is_free_promotion=0 AND i.covered_by_subscription=0) AS basis
             FROM ranked r WHERE rn=1", $bounds
        );
        foreach ($rows as $r) {
            $date = $r['d'];
            $days[$date] ??= ['date'=>$date] + self::ZERO;
            $day = &$days[$date];
            $day['sessions_started']++;
            $day['topics'] += (int)$r['topic'];
            foreach (['generated','published','in_cart','ordered'] as $field) $day[$field] += (int)$r[$field];
            if ($r['paid_id']) {
                $individual = (int)$r['items'] === 1;
                $amount = $individual ? (float)$r['final_amount']
                    : round($r['final_amount'] * $r['price'] / max($r['price'],$r['basis']),2);
                $day['paid_total']++;
                $day[$individual ? 'paid_individual' : 'paid_in_order']++;
                $day['revenue'] += $amount;
                $day[$individual ? 'revenue_individual' : 'revenue_in_order'] += $amount;
            }
            unset($day);
        }
        krsort($days);
        return $this->daily[$key] = array_values($days);
    }
}
