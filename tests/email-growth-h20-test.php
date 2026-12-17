<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/EmailGrowthH20.php';
require_once __DIR__ . '/../classes/CartPaymentRetry.php';
require_once __DIR__ . '/../includes/cart-quote.php';

$checks = 0;
function h20Check(bool $ok, string $reason): void
{
    global $checks;
    ++$checks;
    if (!$ok) throw new RuntimeException($reason);
}

function h20Denied(callable $request): void
{
    try {
        $request();
    } catch (DomainException $e) {
        h20Check(str_starts_with($e->getMessage(), 'Заявка недоступна'), 'Нельзя раскрывать причину отказа');
        return;
    }
    throw new RuntimeException('Открылась недоступная группа');
}

function h20Render(PDO $db, array $h20): string
{
    $openOrders = $h20['orders'];
    $isEmpty = !CartPaymentRetry::unreservedItems($h20['documents'], $openOrders);
    ob_start();
    include __DIR__ . '/../includes/email-growth-h20.php';
    return ob_get_clean();
}

// Синтетические заявки, без загрузки конфигурации сайта, внешних сервисов и платёжного клиента.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'));
$db->exec(<<<'SQL'
    CREATE TABLE email_growth_assignments(hypothesis, user_id, variant, entity_id, assigned_at, PRIMARY KEY(hypothesis,user_id));
    CREATE TABLE email_growth_events(hypothesis, user_id, event_name, entity_id, occurred_at, PRIMARY KEY(hypothesis,user_id,event_name,entity_id));
    CREATE TABLE participant_groups(id TEXT PRIMARY KEY, user_id INTEGER, product_type, product_id INTEGER, size INTEGER,
        discount_percent INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE users(id INTEGER PRIMARY KEY, full_name, email, has_lifetime_discount, individual_cart_discount, individual_course_discount);
    CREATE TABLE subscription_plans(id, slug, name, monthly_generation_tokens, course_discount_percent, includes_ai_bot);
    CREATE TABLE user_subscriptions(id, user_id INTEGER, plan_id, status, started_at, expires_at);
    CREATE TABLE competitions(id INTEGER PRIMARY KEY, title, price, category);
    CREATE TABLE olympiads(id INTEGER PRIMARY KEY, title, diploma_price, slug, target_audience);
    CREATE TABLE registrations(id INTEGER PRIMARY KEY, user_id INTEGER, group_batch_id, competition_id INTEGER DEFAULT 5,
        participant_name, placement DEFAULT '1', work_title, nomination DEFAULT 'Номинация', supervisor_name DEFAULT 'Заявитель',
        participant_organization DEFAULT 'Школа', participant_city, competition_type, participation_date DEFAULT '2026-12-17',
        diploma_template_id INTEGER DEFAULT 1, status DEFAULT 'pending');
    CREATE TABLE olympiad_registrations(id INTEGER PRIMARY KEY, user_id INTEGER, group_batch_id, olympiad_id INTEGER DEFAULT 5,
        participant_name, placement DEFAULT '1', supervisor_name DEFAULT 'Заявитель', organization DEFAULT 'Школа',
        city, competition_type DEFAULT 'всероссийская', participation_date DEFAULT '2026-12-17',
        diploma_template_id INTEGER DEFAULT 1, status DEFAULT 'pending');
    INSERT INTO users VALUES (1,'Тест','test@example.invalid',0,NULL,NULL),(4,'Контроль','control@example.invalid',0,NULL,NULL);
    INSERT INTO competitions VALUES (5,'Конкурс <тест>',149,'Тест');
    INSERT INTO olympiads VALUES (5,'Олимпиада',169,'test','Тест');
    SQL);

$groups = new ParticipantGroup($db);
$create = static function (int $owner, string $type, int $firstId) use ($db, $groups): string {
    $id = ParticipantGroup::generateBatchId();
    $groups->create(['id' => $id, 'user_id' => $owner, 'product_type' => $type, 'product_id' => 5,
        'size' => 2, 'discount_percent' => 10]);
    $table = $type === 'competition' ? 'registrations' : 'olympiad_registrations';
    $insert = $db->prepare("INSERT INTO $table (id,user_id,group_batch_id,participant_name) VALUES (?,?,?,?)");
    foreach ([$firstId, $firstId + 1] as $n) $insert->execute([$n, $owner, $id, "Участник $n"]);
    return $id;
};
$batch = $create(1, 'competition', 1);
$second = $create(1, 'competition', 3);
$olympiad = $create(1, 'olympiad', 1);
$control = $create(4, 'competition', 5);
$cart = '/pages/cart.php';
unset($_ENV['EMAIL_GROWTH_EXPERIMENTS']);
h20Check(EmailGrowthH20::redirect($db, 1, 'competition', $batch, 1) === $cart, 'По умолчанию обычная корзина');
h20Check(!$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn(), 'Назначение при выключенном опыте');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '20';
h20Check(EmailGrowthH20::redirect($db, 4, 'competition', $control, 5) === $cart
    && EmailGrowthExperiment::assigned($db, 20, 4) === 'A', 'Контроль');
h20Denied(fn() => EmailGrowthH20::scope($db, 4, $control, [], []));
h20Check(EmailGrowthH20::redirect($db, 1, 'competition', $batch, null) === $cart, 'Повтор без назначения');
foreach ([[$batch,'competition',1], [$second,'competition',3], [$olympiad,'olympiad',1]] as [$uuid,$type,$first]) {
    $url = '/korzina/?h20_group=' . $uuid;
    h20Check(EmailGrowthH20::redirect($db, 1, $type, $uuid, $first) === $url, 'Отдельная ссылка B');
    h20Check(EmailGrowthH20::redirect($db, 1, $type, $uuid, null) === $url, 'Повтор ведёт в ту же заявку');
}
h20Check((int)$db->query('SELECT COUNT(*) FROM email_growth_assignments')->fetchColumn() === 2, 'Одно назначение на организатора');
h20Check((int)$db->query("SELECT COUNT(*) FROM email_growth_events WHERE event_name='submitted'")->fetchColumn() === 4,
    'Заявки двух типов не смешиваются, повтор не учитывается повторно');

$data = ['supervisor_name' => 'Заявитель', 'organization' => 'Школа', 'nomination' => 'Номинация',
    'participation_date' => '2026-12-17', 'template_id' => 1];
$list = static fn(int $first): array => array_map(static fn(int $i): array =>
    ['fio' => "Участник $i", 'placement' => '1', 'work_title' => null], [$first, $first + 1]);
$db->prepare("UPDATE participant_groups SET created_at = datetime('now','-1 minute') WHERE id = ?")->execute([$batch]);
h20Check($groups->findRecentDuplicate(1, 'competition', 5, $list(1), $data, null)['id'] === $batch, 'Повтор более раннего списка');
h20Check($groups->findRecentDuplicate(1, 'competition', 5, $list(3), $data, [$second])['id'] === $second, 'Повтор гостя');
h20Check(!$groups->findRecentDuplicate(1, 'competition', 5, $list(1), $data, [$second]), 'Принадлежность гостевой заявки');
h20Check(!$groups->findRecentDuplicate(1, 'competition', 5, $list(7), $data, null), 'Новый список того же размера');
h20Check(!$groups->findRecentDuplicate(1, 'competition', 5, $list(1), ['template_id' => 2] + $data, null), 'Другой шаблон');
h20Check($groups->findRecentDuplicate(1, 'olympiad', 5, $list(1), $data, null)['id'] === $olympiad, 'Повтор олимпиады');

session_start();
$_SESSION = ['account_auth_version' => 2, 'cart_db_loaded' => 1, 'cart' => [1,2,3,4,5,6],
    'cart_olympiad_registrations' => [1,2], 'verified_account_id' => 1, 'user_id' => 1];
$account = verifiedAccountId($db);
$docs = loadCartDocuments($db, $account);
$scope = static fn($uuid, array $orders = []) => EmailGrowthH20::scope($db, $account, $uuid, $docs, $orders);
$group = $scope($batch);
$quote = quoteCart($db, $group['documents'], $account);
h20Check(array_column($quote['items'], 'id') === [1,2] && $quote['total'] == 268, 'Только первая группа со своей скидкой');
h20Check(quoteCart($db, $scope($second)['documents'], $account)['revision'] !== $quote['revision'], 'У параллельной группы своя ревизия');
h20Check(quoteCart($db, $scope($olympiad)['documents'], $account)['total'] == 304, 'Цена олимпиады');
h20Check(count($docs) === 6 && count($_SESSION['cart']) === 6, 'Не изменять остальную корзину');
$db->exec('UPDATE users SET has_lifetime_discount=1 WHERE id=1');
h20Check(quoteCart($db, $group['documents'], $account)['total'] == 201, 'Учитывается лояльность');
$db->exec("INSERT INTO subscription_plans (id) VALUES (5); INSERT INTO user_subscriptions (user_id,plan_id,status) VALUES (1,5,'active')");
SubscriptionService::clearCache();
h20Check(quoteCart($db, $group['documents'], $account)['total'] == 0, 'Учитывается подписка');

foreach ([$control, [$batch], '', $batch . "\n", ParticipantGroup::generateBatchId()] as $other) {
    h20Denied(fn() => $scope($other));
}
$_SESSION = ['account_auth_version' => 2, 'user_id' => 1, 'user_email' => 'test@example.invalid'];
h20Denied(fn() => EmailGrowthH20::scope($db, verifiedAccountId($db), $batch, $docs, []));
$_SESSION['guest_group_batches'][$batch] = true;
grantGuestResource('registration', 1, 1);
h20Denied(fn() => EmailGrowthH20::scope($db, null, $batch, $docs, []));
grantGuestResource('registration', 2, 1);
h20Check(count(EmailGrowthH20::scope($db, null, $batch, $docs, [])['documents']) === 2, 'Исходная гостевая сессия');
h20Denied(fn() => EmailGrowthH20::scope($db, null, $second, $docs, []));
h20Denied(fn() => EmailGrowthH20::scope($db, 4, $batch, $docs, []));
$db->exec('UPDATE registrations SET user_id=4 WHERE id=1');
h20Denied(fn() => $scope($batch));
$db->exec('UPDATE registrations SET user_id=1 WHERE id=1');

$order = ['id' => 12, 'user_id' => 1, 'items' => [['registration_id' => 1], ['registration_id' => 2]]];
$other = ['id' => 13, 'user_id' => 1, 'items' => [['olympiad_registration_id' => 1]]];
$reserved = $scope($batch, [$other, $order]);
h20Check($reserved['orders'] === [$order] && !CartPaymentRetry::unreservedItems($reserved['documents'], $reserved['orders']),
    'Для продолжения оставлен один заказ без второго платежа');
$order['items'][] = ['registration_id' => 3];
$mixed = $scope($batch, [$order]);
h20Check(!$mixed['documents'] && !$mixed['orders'] && !$mixed['restore'], 'Не оплачивать смешанный заказ по ссылке группы');
$partial = EmailGrowthH20::scope($db, null, $batch, array_slice($docs, 1), []);
$_SESSION['cart'] = [2,3];
h20Check(!$partial['documents'] && $partial['restore'] === [1], 'Не восстанавливать удалённые позиции автоматически');
$csrf = generateCSRFToken();
try {
    EmailGrowthH20::restore($partial, 'wrong');
    throw new RuntimeException('Обход CSRF');
} catch (DomainException $e) {
    h20Check($_SESSION['cart'] === [2,3], 'Неверный CSRF не меняет корзину');
}
EmailGrowthH20::restore($partial, $csrf);
EmailGrowthH20::restore($partial, $csrf);
h20Check($_SESSION['cart'] === [2,3,1], 'Повторное восстановление не дублирует позиции и сохраняет другие заявки');

$_SERVER['REQUEST_METHOD'] = 'GET';
$html = h20Render($db, $group);
h20Check(str_contains($html, 'Обязательные поля заполнены') && str_contains($html, 'Конкурс &lt;тест&gt;')
    && !str_contains($html, 'Участник 1') && !str_contains($html, $second), 'Сводка и экранирование');
h20Render($db, $group);
h20Check((int)$db->query("SELECT COUNT(*) FROM email_growth_events WHERE event_name='shown'")->fetchColumn() === 1,
    'Повторное открытие, отказ в доступе и отправка формы не увеличивают число показов');
$db->exec("UPDATE registrations SET nomination=' ',participant_name='' WHERE id=2");
$incomplete = $scope($batch);
h20Check(!$incomplete['documents'] && $incomplete['missing'] === ['ФИО участника' => [2], 'номинация' => [2]]
    && str_contains(h20Render($db, $incomplete), 'номинация — строки 2'), 'Названия пропусков и номера строк');
$db->exec("UPDATE registrations SET status='diploma_ready' WHERE id=2");
h20Check($scope($batch)['paid'] === 1 && count($scope($batch)['documents']) === 1, 'Частичная оплата');
$db->exec("UPDATE registrations SET status='paid' WHERE id=1");
h20Check(!$scope($batch)['documents'] && !$scope($batch)['restore']
    && str_contains(h20Render($db, $scope($batch)), 'Повторно платить не нужно'), 'Группа оплачена');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = '4,20';
h20Denied(fn() => $scope($batch));
h20Check(EmailGrowthH20::redirect($db, 1, 'competition', $batch, null) === $cart, 'Отключение по конфликту');
$_ENV['EMAIL_GROWTH_EXPERIMENTS'] = 'all';
$liveUrl = '/korzina/?h20_group=' . $control;
h20Check(EmailGrowthH20::redirect($db, 4, 'competition', $control, 5) === $liveUrl
    && EmailGrowthH20::redirect($db, 4, 'competition', $control, null) === $liveUrl,
    'В общем режиме организатор получает ссылку на группу при повторе и после прежнего контроля');
h20Check(count($scope($second)['documents']) === 2, 'В общем режиме открывается старая ссылка организатора');
h20Denied(fn() => EmailGrowthH20::scope($db, 4, $second, $docs, []));
session_abort();
echo "OK: H20, $checks проверок на SQLite в памяти\n";
