<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/asset-helpers.php';
require_once __DIR__ . '/../classes/EmailGrowthH14.php';

header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
$id = filter_var($_GET['registration_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id || !EmailGrowthH14::enabled()) {
    header('Location: /korzina/', true, 303);
    exit;
}
$userId = verifiedAccountId($db);
if (!$userId) {
    header('Location: /vhod/?return=' . rawurlencode(EmailGrowthH14::path($id)), true, 303);
    exit;
}

$error = null;
$review = null;
try {
    if ($method === 'POST') {
        try {
            EmailGrowthH14::submit($db, $id, $_POST);
            header('Location: /korzina/?updated=1', true, 303);
            exit;
        } catch (DomainException $e) {
            http_response_code(422);
            $error = $e->getMessage();
        }
    }
    $review = EmailGrowthH14::review($db, $id);
    if (!$review) {
        http_response_code(404);
        $error = 'Заявка недоступна для исправления. Если вы уже оплатили участие, проверьте документы в кабинете.';
    } elseif ($method === 'POST' && $review['order_number'] === null
        && ($_POST['revision'] ?? null) === $review['revision']
        && is_string($_POST['csrf_token'] ?? null) && validateCSRFToken($_POST['csrf_token'])) {
        // Ошибка в одном поле не должна стирать остальные исправления.
        foreach (EmailGrowthH14::FIELDS as $key => $field) {
            if (is_string($_POST[$key] ?? null)) {
                $review[$key] = $_POST[$key];
            }
        }
    }
} catch (Throwable $e) {
    http_response_code(503);
    error_log('H14: ошибка обработки заявки');
    $error = 'Не удалось проверить заявку. Попробуйте ещё раз позже или ответьте на письмо.';
}
$escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Проверка заявки на конкурс — ФГОС-практикум</title>
    <link rel="stylesheet" href="<?= assetUrl('/assets/css/bundle.min.css') ?>">
    <link rel="stylesheet" href="<?= assetUrl('/assets/css/auth-redesign.css') ?>">
</head>
<body class="rd-page">
<main class="auth-shell auth-confirmation">
    <section class="login-card">
        <h1>Заявка на конкурс</h1>
        <?php if ($error): ?>
            <p class="alert alert-error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>
        <?php if (!$review): ?>
            <a class="btn btn-primary" href="/kabinet/">Открыть кабинет</a>
        <?php elseif ($review['order_number'] !== null): ?>
            <p class="login-description"><?= $escape($review['title']) ?></p>
            <p><?= $escape($review['work_title'] ?: 'Без названия') ?> · <?= $escape($review['participant_name']) ?></p>
            <p>Заявка входит в заказ № <?= $escape($review['order_number']) ?> на сумму <?= $escape($review['amount']) ?> ₽.</p>
            <p class="login-description">Проверьте этот заказ в корзине. Пока идёт оплата, исправить данные здесь нельзя. Если нашли ошибку, ответьте на письмо.</p>
            <a class="btn btn-primary" href="/korzina/">Проверить заказ в корзине</a>
        <?php else: ?>
            <p class="login-description"><?= $escape($review['title']) ?></p>
            <p>Эта заявка отдельно — <strong><?= $escape($review['amount']) ?> ₽</strong>.</p>
            <p class="login-description">Проверьте данные для диплома. Итог за все позиции вы увидите в корзине до оплаты.</p>
            <form class="login-form" method="post" action="<?= $escape(EmailGrowthH14::path($id)) ?>">
                <input type="hidden" name="csrf_token" value="<?= $escape(generateCSRFToken()) ?>">
                <input type="hidden" name="revision" value="<?= $escape($review['revision']) ?>">
                <?php foreach (EmailGrowthH14::FIELDS as $key => [$label, $limit, $required]): ?>
                    <div class="form-group">
                        <label for="<?= $key ?>"><?= $escape($label) ?><?= $required ? '' : ' (необязательно)' ?></label>
                        <input type="text" id="<?= $key ?>" name="<?= $key ?>" maxlength="<?= $limit ?>"
                               value="<?= $escape($review[$key]) ?>" <?= $required ? 'required' : '' ?>>
                    </div>
                <?php endforeach; ?>
                <button class="btn btn-primary" type="submit">Сохранить и перейти в корзину</button>
            </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
<?php
if ($review && $method === 'GET') {
    EmailGrowthExperiment::event($db, 14, $userId, 'shown', $id);
}
