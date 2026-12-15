<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../../includes/publication-editorial-preview.php';
editorialPrivateHeaders();
require_once __DIR__ . '/../../config/database.php';

$queue = new PublicationEditorial($db);
if (!$queue->enabled()) {
    http_response_code(503);
    exit('Редактура журнала пока недоступна.');
}
$labels = [
    'queued' => 'В очереди', 'processing' => 'В работе', 'review' => 'Проверка редактора',
    'waiting_consent' => 'Ждут согласия автора', 'ready' => 'Готовы к обновлению',
    'applied' => 'Обновлены', 'failed' => 'Ошибки', 'stale' => 'Изменён исходник',
    'rolled_back' => 'Восстановлены',
];
$modes = ['pilot' => 'Пилот', 'paused' => 'Очередь на паузе', 'running' => 'Автоматическая обработка'];
$stamp = static fn(int $ts): string => (new DateTimeImmutable('@' . $ts))
    ->setTimezone(new DateTimeZone('Asia/Tomsk'))->format('d.m.Y H:i');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (isset($_GET['id']) && !$id) {
    http_response_code(404);
    exit('Задание не найдено.');
}
$base = '/admin/publication-editorial/';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !validateCSRFToken($_POST['csrf_token'])) {
        http_response_code(403);
        exit('Срок действия формы истёк. Обновите страницу.');
    }
    $action = $_POST['action'] ?? '';
    $hash = $_POST['package_hash'] ?? '';
    $confirmed = ($_POST['confirm'] ?? '') === 'yes';
    try {
        if (!$id && $action === 'pause') {
            $queue->setMode('paused');
            $notice = 'Запуск новых заданий приостановлен.';
        } elseif (!$id && $action === 'start') {
            $pilotApproved = $queue->state()['pilot_approved'];
            $queue->setMode($pilotApproved ? 'running' : 'pilot');
            $notice = $pilotApproved ? 'Очередь включена.' : 'Обработка пилотного примера включена.';
        } elseif ($id && $action === 'retry' && $confirmed
            && is_string($_POST['status'] ?? null) && isset($labels[$_POST['status']])
            && !in_array($_POST['status'], ['processing', 'queued', 'applied'], true)
            && ($generation = filter_var($_POST['generation'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            $queue->retry($id, $generation, $_POST['status']);
            $notice = 'Статья возвращена в очередь.';
        } elseif ($id && $confirmed && is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash)
            && in_array($action, ['approve', 'rollback'], true)) {
            if ($action === 'approve') {
                $queue->approve($id, $hash);
                $approvedJob = $queue->getJob($id);
                if ($approvedJob['status'] === 'stale') throw new LogicException('Исходная статья изменилась');
                $notice = !empty($approvedJob['is_pilot'])
                    ? 'Пилот одобрен. На странице очереди можно запустить обработку остальных статей.'
                    : 'Проверка редакции завершена. Для обновления статьи требуется согласие автора.';
            } else {
                $queue->rollback($id, $hash);
                $notice = 'Восстановлена предыдущая версия статьи.';
            }
        } else {
            http_response_code(400);
            exit('Проверьте параметры действия.');
        }
        $_SESSION['edition_notice'] = $notice;
    } catch (Throwable $e) {
        error_log('Управление редактурой #' . (int)$id . ' (' . get_class($e) . ')');
        $_SESSION['edition_error'] = 'Не удалось выполнить действие. Проверьте текущий статус и версию статьи.';
    }
    header('Location: ' . $base . ($id ? '?id=' . $id : ''), true, 303);
    exit;
}

if ($id) {
    [$job, $preview] = editorialLoadPreview($db, $queue, $id, null, true);
} else {
    $state = $queue->state();
    $counts = $state['counts'];
    $all = array_sum($counts);
    $status = is_string($_GET['status'] ?? null) && isset($labels[$_GET['status']]) ? $_GET['status'] : '';
    $total = $status ? (int)($counts[$status] ?? 0) : $all;
    $pages = max(1, (int)ceil($total / 25));
    $page = min($pages, max(1, (int)filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT)));
    $rows = $queue->listJobs(25, 25 * ($page - 1), $status);
    $pageUrl = '?status=' . $status . '&page=';
    $used = $state['used_percent'];
    $approved = $state['pilot_approved'];
    $paused = $state['mode'] === 'paused';
}

$csrf = editorialEscape(generateCSRFToken());
$pageTitle = 'Редактура журнала';
$additionalCSS = ['/assets/css/publication-editorial.css?v=' . filemtime(__DIR__ . '/../../assets/css/publication-editorial.css')];
require __DIR__ . '/../includes/header.php';
?>
<header class="page-header edition-actions">
    <h1>Редактура журнала</h1>
    <a href="<?= $base ?>"><?= $id ? '← К очереди' : 'Обновить данные' ?></a>
</header>
<?php if (!empty($_SESSION['edition_notice'])): ?>
    <p class="alert alert-success" role="status"><?= editorialEscape($_SESSION['edition_notice']) ?></p>
<?php endif; ?>
<?php if (!empty($_SESSION['edition_error'])): ?>
    <p class="alert alert-error" role="alert"><?= editorialEscape($_SESSION['edition_error']) ?></p>
<?php endif; ?>
<?php unset($_SESSION['edition_notice'], $_SESSION['edition_error']); ?>

<?php if (!$id): ?>
<section class="content-card card-body">
    <div class="edition-actions">
        <h2><?= $modes[$state['mode']] ?></h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <?php if ($paused || ($approved && $state['mode'] === 'pilot')): ?>
                <button class="btn btn-primary" name="action" value="start"><?= $approved ? 'Запустить очередь' : 'Возобновить пилот' ?></button>
            <?php endif; ?>
            <?php if (!$paused): ?>
                <button class="btn btn-secondary" name="action" value="pause">Приостановить</button>
            <?php endif; ?>
        </form>
    </div>
    <?php if (!$approved): ?>
        <p>До одобрения пилотного примера доступна обработка только одной статьи. <a href="?status=review">Открыть список для проверки</a></p>
    <?php endif; ?>
    <p>В архивную подборку входят 50 последних загруженных статей. После запуска добавляются новые работы из загрузки и генератора.</p>
    <p>Лимит ChatGPT
        <?php if ($used === null || empty($state['reset_at']) || $state['reset_at'] <= time()
            || empty($state['checked_at']) || strtotime($state['checked_at'] . ' UTC') < time() - 900): ?>
            · ждём актуальные данные
        <?php else: ?>
            · осталось <strong><?= 100 - (int)$used ?>%</strong>
            · обновление <?= $stamp((int)$state['reset_at']) ?> по Томску
            <?php if ($used >= 70): ?> · новые задания ждут обновления лимита<?php endif; ?>
        <?php endif; ?>
    </p>
    <p>Для других задач сохраняем резерв в 30%. При неизвестном остатке запуск приостановлен.</p>
</section>
<nav class="edition-counts" aria-label="Статус обработки">
    <?php foreach (['' => 'Все статьи'] + $labels as $key => $label): ?>
        <a href="?status=<?= $key ?>" <?= $key === $status ? 'aria-current="page"' : '' ?>>
            <?= $label ?><b><?= $key === '' ? $all : (int)($counts[$key] ?? 0) ?></b>
        </a>
    <?php endforeach; ?>
</nav>
<div class="content-card">
    <?php if (!$rows): ?>
        <p class="card-body">В этой группе пока нет статей.</p>
    <?php else: ?>
        <div class="edition-table">
            <table class="admin-table">
                <thead><tr><th>Статья</th><th>Статус</th><th>Согласие автора</th><th>Обновлено, Томск</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $item): ?>
                    <tr>
                        <td><a href="?id=<?= (int)$item['id'] ?>">
                            <?= $item['is_pilot'] ? 'Пилот · ' : '' ?>№ <?= (int)$item['publication_id'] ?> · <?= editorialEscape($item['title']) ?>
                        </a></td>
                        <td><?= $labels[$item['status']] ?></td>
                        <td><?= $item['has_consent'] ? 'Есть' : 'Нет' ?></td>
                        <td><?= $stamp(strtotime($item['updated_at'] . ' UTC')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <nav class="card-body edition-actions" aria-label="Страницы">
            <?php if ($page > 1): ?><a href="<?= editorialEscape($pageUrl . ($page - 1)) ?>">← Назад</a><?php endif; ?>
            <span>Страница <?= $page ?> из <?= $pages ?></span>
            <?php if ($page < $pages): ?><a href="<?= editorialEscape($pageUrl . ($page + 1)) ?>">Далее →</a><?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="content-card card-body">
    <p><?= $job['is_pilot'] ? 'Пилот · ' : '' ?>Статья № <?= (int)$job['publication_id'] ?>
        · <?= $labels[$job['status']] ?> · <?= $job['has_consent'] ? 'Есть согласие автора' : 'В ожидании согласия автора' ?></p>
    <?php if ($job['error']): ?><p class="alert alert-warning"><?= editorialEscape($job['error']) ?></p><?php endif; ?>
    <?php if ($job['filtered_input']): ?>
        <p class="alert alert-warning">Часть исходного материала осталась на сайте при обезличивании.
        Перед одобрением сравните версии, проверьте факты, авторские примеры и список литературы.</p>
    <?php endif; ?>
    <?php if ($preview): ?>
        <?php editorialRenderPreview($job, $preview, true); ?>
        <p class="edition-hash">SHA256 · <?= editorialEscape($job['package_hash']) ?></p>
    <?php else: ?>
        <h2><?= editorialEscape($job['title']) ?></h2>
        <?php if ($job['package_hash']): ?>
            <p class="alert alert-error">Не удалось проверить сохранённую версию. Её нельзя согласовать.</p>
        <?php else: ?>
            <p>Готовой версии пока нет.</p>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($preview && $job['status'] === 'review'): ?>
        <form method="post" class="edition-action">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="package_hash" value="<?= editorialEscape($job['package_hash']) ?>">
            <label><input type="checkbox" name="confirm" value="yes" required>
                <?= $job['is_pilot'] ? 'Владелец портала одобрил пилотную версию.' : 'Текст и обе иллюстрации проверены.' ?>
                Это подтверждение не заменяет согласия автора.</label>
            <button type="submit" class="btn btn-primary" name="action" value="approve">
                <?= $job['is_pilot'] ? 'Одобрить пилот' : 'Подтвердить качество' ?>
            </button>
        </form>
    <?php endif; ?>
    <?php if (!in_array($job['status'], ['processing','queued'], true)): ?>
        <?php $rollback = $job['status'] === 'applied'; ?>
        <details>
            <summary><?= $rollback ? 'Восстановить прежнюю версию' : 'Подготовить версию заново' ?></summary>
            <form method="post" class="edition-action">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="package_hash" value="<?= editorialEscape($job['package_hash']) ?>">
                <input type="hidden" name="generation" value="<?= (int)$job['generation'] ?>">
                <input type="hidden" name="status" value="<?= editorialEscape($job['status']) ?>">
                <label><input type="checkbox" name="confirm" value="yes" required>
                    <?= $rollback ? 'Вернуть текст и оформление до редакторской правки.' : 'Согласен на повторный расход лимита ChatGPT. Подготовка начнётся заново.' ?>
                </label>
                <button class="btn <?= $rollback ? 'btn-danger' : 'btn-secondary' ?>" name="action" value="<?= $rollback ? 'rollback' : 'retry' ?>">
                    <?= $rollback ? 'Восстановить' : 'Повторить обработку' ?>
                </button>
            </form>
        </details>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
