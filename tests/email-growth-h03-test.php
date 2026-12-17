<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// Подключаем страницу целиком в изолированном каталоге без конфигурации сайта и внешних скриптов.
$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/fgos-h03-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
session_save_path($dir);
register_shutdown_function(static function () use ($dir): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    foreach (glob("$dir/*") as $path) {
        if (is_dir($path)) {
            foreach (glob("$path/*") as $file) unlink($file);
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
});
foreach (['classes', 'includes', 'config', 'pages'] as $folder) mkdir("$dir/$folder");
foreach (['pages/olympiad-result.php', 'classes/OlympiadResultH03.php', 'classes/Olympiad.php',
    'classes/Database.php', 'classes/OlympiadQuiz.php', 'classes/SubscriptionService.php', 'classes/SubscriptionPeriods.php',
    'includes/session.php', 'includes/account-auth.php', 'includes/olympiad-terms.php',
    'includes/document-terms.php', 'includes/group-pricing.php'] as $file) {
    copy("$root/$file", "$dir/$file");
}
touch("$dir/config/database.php");
touch("$dir/includes/footer.php");
touch("$dir/includes/header.php");
file_put_contents("$dir/classes/PricingMode.php", '<?php class PricingMode {
    public static bool $only = false;
    public static function isSubscriptionOnly(): bool { return self::$only; }
}');
define('PUBLIC_SITE_NAME', 'Тест');
define('OLYMPIAD_DIPLOMA_PRICE', 321);

$db = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        // Аналог сравнения с NULL из Olympiad::getRelatedOlympiads.
        return parent::prepare(str_replace('<=>', ' IS ', $query), $options);
    }
};
$db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$db->exec(<<<'SQL'
CREATE TABLE users (id INTEGER, full_name, email, organization, city);
INSERT INTO users VALUES (1, 'Тестова Мария Ивановна', 'test@example.invalid', 'Школа', 'Томск');
CREATE TABLE olympiads (id INTEGER, title, slug, subject, target_audience, diploma_price, is_active, display_order, created_at);
INSERT INTO olympiads VALUES
    (7, 'Современные технологии обучения в начальной школе', 'a', 'Педагогика', 'school', 379.5, 1, 0, '2026'),
    (8, 'Методы работы с текстом', 'b', 'Педагогика', 'school', 150, 1, 1, '2026'),
    (9, 'Практическая математика', 'c', 'Математика', 'school', 250, 1, 2, '2026'),
    (10, 'Развитие речи', 'd', 'Педагогика', 'school', 250, 1, 3, '2026');
CREATE TABLE olympiad_results (id INTEGER, user_id INTEGER, olympiad_id INTEGER, score, total_questions, placement, completed_at);
INSERT INTO olympiad_results VALUES
    (11, 1, 7, 5, 10, NULL, CURRENT_TIMESTAMP),
    (12, 1, 7, 8, 10, '2', CURRENT_TIMESTAMP),
    (13, 1, 8, 9, 10, '1', CURRENT_TIMESTAMP);
CREATE TABLE olympiad_registrations (id INTEGER, user_id INTEGER, olympiad_result_id INTEGER, status, has_supervisor);
CREATE TABLE diploma_templates (id INTEGER, name, thumbnail_image, is_active, type, display_order);
INSERT INTO diploma_templates VALUES (1, 'Шаблон', '', 1, 'participant', 0);
CREATE TABLE user_subscriptions (id, user_id INTEGER, plan_id, status, started_at, expires_at);
CREATE TABLE subscription_plans (id, slug, name, monthly_generation_tokens, course_discount_percent, includes_ai_bot);
INSERT INTO subscription_plans VALUES (1, 'pro', 'Про', 0, 0, 0);
CREATE TABLE email_growth_assignments (hypothesis INTEGER, user_id INTEGER, variant, entity_id INTEGER, assigned_at,
    PRIMARY KEY (hypothesis, user_id));
CREATE TABLE email_growth_events (hypothesis INTEGER, user_id INTEGER, event_name, entity_id INTEGER, occurred_at,
    PRIMARY KEY (hypothesis, user_id, event_name, entity_id));
SQL);

function h03Check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function h03Page(int $id = 12, ?array $guest = null): string
{
    global $dir, $db;
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION = ['account_auth_version' => 2, 'cart_db_loaded' => 1, 'csrf_token' => 'qa'] +
        ($guest ?? ['user_id' => 1, 'verified_account_id' => 1]);
    session_write_close();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['result_id' => $id];
    if (class_exists('SubscriptionService')) SubscriptionService::clearCache();
    ob_start();
    require "$dir/pages/olympiad-result.php";
    return ob_get_clean();
}

$assignments = static fn() => (int)$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn();
$events = static fn() => $db->query('SELECT event_name FROM email_growth_events WHERE hypothesis=3 AND user_id=1 AND entity_id=12 ORDER BY event_name')->fetchAll(PDO::FETCH_COLUMN);
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3';
$missing = h03Page();
h03Check(str_contains($missing, 'id="olympiadQuickSubmit"') && !str_contains($missing, 'h03_event'), 'Нет файла API');
copy("$root/classes/EmailGrowthExperiment.php", "$dir/classes/EmailGrowthExperiment.php");
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
h03Check(h03Page() === $missing && !$assignments(), 'Выключено по умолчанию');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3,21';
h03Check(h03Page() === $missing && !$assignments(), 'Конфликт с H21');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3';
$html['noPlace'] = h03Page(11);
h03Check(str_contains($html['noPlace'], 'Попробуйте ещё раз') && !str_contains($html['noPlace'], '/olimpiada-diplom/'), 'Без места');
h03Check(!str_contains(h03Page(13), 'h03_event') && !$assignments(), 'Второй приз в ту же секунду');
$db->exec("UPDATE olympiad_results SET completed_at = '2020-01-01 00:00:00' WHERE id = 12");
h03Check(h03Page() === $missing && !$assignments(), 'Архив не попадает в когорту');
$db->exec('UPDATE olympiad_results SET completed_at = CURRENT_TIMESTAMP WHERE id IN (12,13)');
$db->exec("INSERT INTO olympiad_registrations VALUES (78, 1, 12, 'pending', 0)");
h03Check(h03Page() === $missing && !$assignments(), 'Уже оформленная заявка');
$db->exec('DELETE FROM olympiad_registrations');
$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
h03Check(h03Page() === $missing && !$assignments(), 'Предзагрузка');
unset($_SERVER['HTTP_SEC_PURPOSE']);
OlympiadResultH03::track($db, 1, 12, ['h03_event' => 'clicked', 'csrf_token' => 'qa']);
h03Check(!$assignments() && !$events(), 'POST не назначает группу');
h03Check(str_contains(h03Page(), 'h03_event') && $assignments() === 1 && !$events(), 'Первый приз, без показа до видимости');
h03Check((int)$db->query('SELECT entity_id FROM email_growth_assignments')->fetchColumn() === 12, 'Объект — результат');
$db->exec("UPDATE email_growth_assignments SET variant = 'A'");
$html['A'] = h03Page();
h03Check(str_contains($html['A'], '🎁 Акция «2+1»') && str_contains($html['A'], 'id="olympiadQuickSubmit"')
    && str_contains($html['A'], "formData.append('phone', phone.value)") && str_contains($html['A'], 'olympiadStickyCta'), 'Контроль и телефон');
$guest = ['guest_resources' => ['olympiad_result' => [12 => 1]], 'guest_result_details' => [12 => ['full_name' => '<Тест>']]];
$html['incomplete'] = h03Page(12, $guest);
h03Check(str_contains($html['incomplete'], 'href="/olimpiada-diplom/12"')
    && !str_contains($html['incomplete'], 'id="olympiadQuickSubmit"'), 'A, переход к форме при неполных данных');
foreach (['shown', 'clicked'] as $event) {
    OlympiadResultH03::track($db, 1, 12, ['h03_event' => $event, 'csrf_token' => 'bad']);
    OlympiadResultH03::track($db, 1, 13, ['h03_event' => $event, 'csrf_token' => 'qa']);
}
OlympiadResultH03::track($db, 1, 12, ['h03_event' => 'paid', 'csrf_token' => 'qa']);
h03Check(!$events() && !$db->query('SELECT COUNT(*) FROM email_growth_events')->fetchColumn(), 'Защита событий');
foreach (['shown', 'clicked', 'clicked'] as $event) {
    OlympiadResultH03::track($db, 1, 12, ['h03_event' => $event, 'csrf_token' => 'qa']);
}
h03Check($events() === ['clicked', 'shown'], 'Один показ и клик на результат');

$db->exec("UPDATE email_growth_assignments SET variant = 'B'");
$db->exec("UPDATE olympiad_results SET completed_at = '2020-01-01 00:00:00' WHERE id = 12");
$db->exec('DELETE FROM email_growth_events');
$html['B'] = $b = h03Page();
h03Check(str_contains($b, 'Ваш результат — 2&nbsp;место') && str_contains($b, 'Тестова Мария Ивановна')
    && str_contains($b, '8 из 10 ответов верны') && str_contains($b, 'Оформить диплом за 379,50 ₽'), 'B, цена и повторное открытие');
h03Check(substr_count($b, 'href="/olimpiada-diplom/12/"') === 1 && !str_contains($b, 'id="olympiadQuickSubmit"')
    && !str_contains($b, '<div class="olympiad-sticky-cta"') && str_contains($b, 'href="/olimpiada-test/7/"')
    && str_contains($b, 'href="/olimpiada-test/8/"') && strpos($b, 'Похожие олимпиады') > strpos($b, 'Оформить диплом за'), 'Один путь, повтор и рекомендации');
h03Check(!str_contains(h03Page(13), 'h03_event') && $assignments() === 1, 'Второй результат после назначения');
OlympiadResultH03::track($db, 1, 12, ['h03_event' => 'shown', 'csrf_token' => 'qa']);
h03Check($events() === ['shown'], 'B, показ после повторного входа');
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
OlympiadResultH03::track($db, 1, 12, ['h03_event' => 'clicked', 'csrf_token' => 'qa']);
h03Check(h03Page() === $missing && $events() === ['shown'], 'Откат после назначения B');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '3';
$guestPage = h03Page(12, $guest);
h03Check(str_contains($guestPage, '&lt;Тест&gt;') && !str_contains($guestPage, 'Тестова') && !str_contains($guestPage, 'test@example.invalid'), 'Данные и экранирование гостя');
$db->exec('UPDATE olympiads SET diploma_price = NULL WHERE id = 7');
h03Check(str_contains(h03Page(12, ['guest_resources' => $guest['guest_resources']]), 'Укажите ФИО при оформлении')
    && str_contains(h03Page(), 'Оформить диплом за 321 ₽'), 'B, пустое ФИО и цена по умолчанию');
$db->exec('UPDATE olympiads SET diploma_price = 379.5 WHERE id = 7');
PricingMode::$only = true;
$html['only'] = h03Page();
h03Check(str_contains($html['only'], 'нужна подписка') && !str_contains($html['only'], '379,50') && !str_contains($html['only'], '2+1»'), 'Только подписка');
$db->exec("INSERT INTO user_subscriptions VALUES (1, 1, 1, 'active', NULL, NULL)");
$html['covered'] = h03Page();
h03Check(str_contains($html['covered'], 'входит в вашу подписку') && !str_contains($html['covered'], '379,50')
    && str_contains($html['covered'], 'Похожие олимпиады') && !str_contains($html['covered'], '2+1»'), 'Подписчик');
PricingMode::$only = false;
$db->exec('DELETE FROM user_subscriptions');
$db->exec("INSERT INTO olympiad_registrations VALUES (80, 1, 12, 'paid', 1), (81, 1, 12, 'pending', 0)");
$html['paid'] = h03Page();
h03Check(str_contains($html['paid'], 'id=80&amp;type=participant') && str_contains($html['paid'], 'id=80&amp;type=supervisor')
    && !str_contains($html['paid'], 'h03_event') && !str_contains($html['paid'], '/olimpiada-diplom/'), 'Оплачен, есть черновик');
$db->exec("UPDATE olympiad_registrations SET status='diploma_ready' WHERE id=80");
$denied = h03Page(12, $guest);
h03Check(!str_contains($denied, 'download-olympiad') && str_contains($denied, '/kabinet/'), 'Нет доступа к заявке');
$guest['guest_resources']['olympiad_reg'][80] = 1;
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
h03Check(str_contains(h03Page(12, $guest), 'id=80&amp;type=participant'), 'Гость с правами, диплом выдан, флаг снят');

echo in_array('--html', $argv, true) ? json_encode($html, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
    : "OK H03 — отключение, A/B, права, цены, подписка, диплом и события (SQLite)\n";
