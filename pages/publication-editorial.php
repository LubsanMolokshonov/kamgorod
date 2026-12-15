<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
session_start();
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/publication-editorial-preview.php';
editorialPrivateHeaders();
require_once __DIR__ . '/../config/database.php';

$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$userId = verifiedAccountId($db);
if (!$userId || !$id) {
    http_response_code(404);
    exit('Редакция недоступна.');
}
$queue = new PublicationEditorial($db);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken($_POST['csrf_token'])) {
        http_response_code(403);
        exit('Срок действия формы истёк. Обновите страницу.');
    }
    $hash = $_POST['package_hash'] ?? null;
    if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
        || ($_POST['consent'] ?? '') !== PublicationEditorial::CONSENT_VERSION) {
        http_response_code(400);
        exit('Проверьте версию статьи и подтвердите согласие.');
    }
    try {
        $queue->consent($id, $userId, $hash);
        $_SESSION['editorial_consent_saved'] = true;
        header('Location: /kabinet/?tab=events', true, 303);
        exit;
    } catch (Throwable $e) {
        error_log('Согласие на редакцию #' . $id . ' (' . get_class($e) . ')');
        http_response_code(409);
        exit('Не удалось подтвердить эту версию. Откройте статью заново в личном кабинете.');
    }
}

[$job, $preview] = editorialLoadPreview($db, $queue, $id, $userId, false);
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Предпросмотр редакции · ФГОС-практикум</title>
    <link rel="stylesheet" href="/assets/css/fonts.css?v=<?= filemtime(__DIR__ . '/../assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="/assets/css/publication-editorial.css?v=<?= filemtime(__DIR__ . '/../assets/css/publication-editorial.css') ?>">
</head>
<body class="edition-author">
<main>
    <a href="/kabinet/?tab=events">← Вернуться в кабинет</a>
    <h1>Новая редакция статьи</h1>
    <p>Редакция подготовила эту версию с помощью ИИ. Пока вы её не одобрите, в журнале сохранится прежний вариант.</p>
    <?php editorialRenderPreview($job, $preview, false); ?>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= editorialEscape(generateCSRFToken()) ?>">
        <input type="hidden" name="package_hash" value="<?= editorialEscape($job['package_hash']) ?>">
        <label><input type="checkbox" name="consent" required value="<?= editorialEscape(PublicationEditorial::CONSENT_VERSION) ?>">
            Разрешаю заменить текст и аннотацию моей статьи в журнале этой версией с обложкой и иллюстрацией.</label>
        <div class="edition-actions">
            <button type="submit">Одобрить и обновить статью</button>
            <a href="/kabinet/?tab=events">Оставить как есть</a>
        </div>
    </form>
</main>
</body>
</html>
