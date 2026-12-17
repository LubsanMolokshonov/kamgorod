<?php
declare(strict_types=1);

/** Когорта визитов из ИИ. Суммы в копейках, границы периода в Москве. */
final class AiTrafficAnalytics
{
    public const SERVICES = [
        'chatgpt' => 'ChatGPT', 'alice' => 'Алиса', 'deepseek' => 'DeepSeek',
        'perplexity' => 'Perplexity', 'gemini' => 'Gemini', 'claude' => 'Claude',
        'copilot' => 'Copilot', 'gigachat' => 'GigaChat', 'grok' => 'Grok', 'qwen' => 'Qwen',
    ];
    public const PRODUCTS = [
        'competitions' => 'Конкурсы', 'olympiads' => 'Олимпиады', 'webinars' => 'Вебинары',
        'publications' => 'Публикации', 'courses' => 'Курсы', 'subscriptions' => 'Подписки',
        'other' => 'Без направления',
    ];
    private const HOSTS = [
        'chatgpt.com' => 'chatgpt', 'chat.openai.com' => 'chatgpt',
        'alice.yandex.ru' => 'alice', 'alice.yandex.com' => 'alice', 'alice.ru' => 'alice',
        'chat.deepseek.com' => 'deepseek', 'perplexity.ai' => 'perplexity', 'www.perplexity.ai' => 'perplexity',
        'gemini.google.com' => 'gemini', 'claude.ai' => 'claude', 'copilot.microsoft.com' => 'copilot',
        'giga.chat' => 'gigachat', 'gigachat.sber.ru' => 'gigachat', 'grok.com' => 'grok', 'chat.qwen.ai' => 'qwen',
    ];
    private const EMPTY_ROW = ['visits' => 0, 'orders' => 0, 'paid' => 0, 'converted' => 0, 'revenue' => 0];
    private const BOTS = '~bot|crawler|spider|chatgpt-user|claude-user|perplexity-user|headless|slurp|probe|phantomjs|bytespider|facebookexternalhit~i';

    public function __construct(private PDO $pdo) {}

    /** Метка входа важнее реферера. Поле visits.utm_source может остаться от прошлой сессии. */
    public static function service(string $entry, string $referrer): ?string
    {
        $query = parse_url($entry, PHP_URL_QUERY);
        if (is_string($query)) {
            $source = null;
            foreach (explode('&', $query) as $pair) {
                [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                if (strtolower(urldecode($key)) !== 'utm_source') continue;
                $name = mb_strtolower(trim(urldecode($value)));
                if ($name === '') continue;
                if ($source !== null && $source !== $name) return null;
                $source = $name;
            }
            if ($source !== null) {
                return self::HOSTS[$source] ?? ['openai' => 'chatgpt', 'алиса' => 'alice', 'гигачат' => 'gigachat'][$source]
                    ?? (isset(self::SERVICES[$source]) ? $source : null);
            }
        }
        $parts = parse_url($referrer);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])) return null;
        return self::HOSTS[strtolower(rtrim($parts['host'] ?? '', '.'))] ?? null;
    }

    /** Не передаём в представление параметры, токены коротких ссылок и адреса личных страниц. */
    private static function landing(string $entry): string
    {
        $path = parse_url($entry, PHP_URL_PATH);
        if (!is_string($path) || !preg_match('~^/[a-z0-9._/-]*$~iD', $path) || str_contains($path, '..')) {
            return 'Прочие страницы';
        }
        if (preg_match('~^/(?:m|r|c|s|oplata-kursa|avtor|admin|api|ajax|cabinet|login|cart|payment|confirm-login)(?:/|$)~i', $path)
            || preg_match('~(?:^|/)(?:[a-z0-9_]{32,}|\d{6,})(?:/|$)~i', $path)) {
            return 'Служебные страницы';
        }
        return $path;
    }

    public static function defaults(): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Moscow'));
        return [
            'date_from' => $today->modify('-30 days')->format('Y-m-d'),
            'date_to' => $today->modify('-1 day')->format('Y-m-d'),
            'service' => 'all', 'product_type' => 'all',
        ];
    }

    private static function date(string $value): DateTimeImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) throw new InvalidArgumentException('Проверьте даты визита.');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Moscow'));
        if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException('Проверьте даты визита.');
        return $date;
    }

    public static function filters(array $input): array
    {
        $defaults = self::defaults();
        $filters = array_intersect_key($input, $defaults) + $defaults;
        if (count(array_filter($filters, 'is_string')) !== count($filters)) {
            throw new InvalidArgumentException('Проверьте параметры отчёта.');
        }
        $from = self::date($filters['date_from']);
        $to = self::date($filters['date_to']);
        if ($from > $to || $from->diff($to)->days >= 366) {
            throw new InvalidArgumentException('Выберите период от 1 до 366 дней.');
        }
        if (($filters['service'] !== 'all' && !isset(self::SERVICES[$filters['service']]))
            || ($filters['product_type'] !== 'all' && !isset(self::PRODUCTS[$filters['product_type']]))) {
            throw new InvalidArgumentException('Проверьте источник и направление.');
        }
        return $filters;
    }

    public function report(array $input): array
    {
        $filters = self::filters($input);
        $from = self::date($filters['date_from']);
        $end = self::date($filters['date_to'])->modify('+1 day');
        $report = ['all_visits' => 0, 'totals' => self::EMPTY_ROW, 'services' => [], 'days' => [], 'pages' => []];
        for ($d = $from; $d < $end; $d = $d->modify('+1 day')) {
            $report['days'][$d->format('Y-m-d')] = self::EMPTY_ROW;
        }

        // visits.started_at заполняется MySQL в UTC. Читаем по индексу, не загружая весь период в память.
        $utc = new DateTimeZone('UTC');
        $start = $from->setTimezone($utc)->format('Y-m-d H:i:s');
        $until = $end->setTimezone($utc)->format('Y-m-d H:i:s');
        $query = $this->pdo->prepare(
            'SELECT id, started_at, first_page_url, referrer, user_agent FROM visits
             WHERE is_bot = 0 AND started_at >= ? AND started_at < ? AND (started_at > ? OR id > ?)
             ORDER BY started_at, id LIMIT 2000'
        );
        $lastId = 0;
        $matches = [];
        do {
            $query->execute([$start, $until, $start, $lastId]);
            $count = 0;
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                $count++;
                $start = $row['started_at'];
                $lastId = (int)$row['id'];
                if (preg_match(self::BOTS, (string)$row['user_agent'])) continue;
                $report['all_visits']++;
                $entry = (string)$row['first_page_url'];
                $service = self::service($entry, (string)$row['referrer']);
                if (!$service || ($filters['service'] !== 'all' && $service !== $filters['service'])) continue;
                $day = (new DateTimeImmutable($start, $utc))->setTimezone($from->getTimezone())->format('Y-m-d');
                $matches[$lastId] = ['services' => $service, 'days' => $day, 'pages' => self::landing($entry)];
            }
        } while ($count === 2000);

        foreach (array_chunk($matches, 500, true) as $batch) {
            $sales = $this->sales(array_keys($batch), $filters['product_type']);
            foreach ($batch as $id => $groups) {
                $metrics = $sales[$id] ?? self::EMPTY_ROW;
                $metrics['visits'] = 1;
                $metrics['converted'] = (int)($metrics['paid'] > 0);
                foreach ($metrics as $key => $value) $report['totals'][$key] += $value;
                foreach ($groups as $section => $label) {
                    $report[$section][$label] ??= self::EMPTY_ROW;
                    foreach ($metrics as $key => $value) $report[$section][$label][$key] += $value;
                }
            }
        }
        foreach (['services', 'pages'] as $section) {
            uasort($report[$section], static fn($a, $b) => [$b['revenue'], $b['visits']] <=> [$a['revenue'], $a['visits']]);
        }
        return $report;
    }

    private static function cents($amount): int
    {
        return (int)round((float)$amount * 100);
    }

    /** Доля заказа после скидок и возврата. Округление накопленным итогом сохраняет сумму до копейки. */
    private static function share(array $prices, string $product, int $net): ?int
    {
        if ($product === 'all') return $net;
        if ($net && !array_sum($prices)) $prices['other'] = $net;
        if (!isset($prices[$product])) return null;
        if (!$net) return 0;
        ksort($prices);
        $before = 0;
        $total = array_sum($prices);
        foreach ($prices as $key => $price) {
            if ($key === $product) {
                return (int)round($net * (($before + $price) / $total)) - (int)round($net * ($before / $total));
            }
            $before += $price;
        }
        return null;
    }

    /** Все связанные заказы, включая поздние оплаты. Для смешанных корзин сначала объединяем позиции по заказу. */
    private function sales(array $visitIds, string $product): array
    {
        $marks = implode(',', array_fill(0, count($visitIds), '?'));
        $query = $this->pdo->prepare(
            "SELECT o.id, o.visit_id, o.payment_status, o.paid_at, o.final_amount, rt.refunded_amount,
                    CASE WHEN o.subscription_plan_id IS NOT NULL THEN 'subscriptions'
                         WHEN oi.registration_id IS NOT NULL THEN 'competitions'
                         WHEN oi.olympiad_registration_id IS NOT NULL THEN 'olympiads'
                         WHEN oi.certificate_id IS NOT NULL THEN 'publications'
                         WHEN oi.webinar_certificate_id IS NOT NULL THEN 'webinars'
                         WHEN oi.course_enrollment_id IS NOT NULL THEN 'courses'
                         ELSE 'other' END AS product,
                    CASE WHEN oi.is_free_promotion = 1 OR oi.covered_by_subscription = 1 THEN 0
                         ELSE COALESCE(oi.price, o.final_amount) END AS price
             FROM orders o
             LEFT JOIN yookassa_refund_totals rt ON rt.payment_id = o.yookassa_payment_id
             LEFT JOIN order_items oi ON oi.order_id = o.id
             WHERE o.visit_id IN ($marks)"
        );
        $query->execute($visitIds);
        $orders = [];
        $prices = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $id = $row['id'];
            $orders[$id] = $row;
            $name = $row['product'];
            $prices[$id][$name] = ($prices[$id][$name] ?? 0) + max(0, self::cents($row['price']));
        }
        $sales = [];
        foreach ($orders as $id => $row) {
            $gross = self::cents($row['final_amount']);
            $refund = self::cents($row['refunded_amount'] ?? ($row['payment_status'] === 'refunded' ? $row['final_amount'] : 0));
            $net = $row['paid_at'] !== null && in_array($row['payment_status'], ['succeeded', 'refunded'], true)
                ? max(0, $gross - $refund) : 0;
            $amount = self::share($prices[$id], $product, $net);
            if ($amount === null) continue;
            $visit = $row['visit_id'];
            $sales[$visit] ??= self::EMPTY_ROW;
            $sales[$visit]['orders']++;
            if ($amount > 0) {
                $sales[$visit]['paid']++;
                $sales[$visit]['revenue'] += $amount;
            }
        }
        return $sales;
    }
}
