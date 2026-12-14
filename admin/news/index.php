<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../classes/News.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$news = new News($db);
$esc = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$stamp = static fn(string $utc): string => News::date($utc)->format('d.m.Y H:i');
$sourceLink = static function (array $row) use ($esc): string {
    $label = $esc($row['source_name']);
    $url = $row['source_url'];
    if (!str_starts_with($url, 'https://') || !filter_var($url, FILTER_VALIDATE_URL)) return $label;
    return '<a href="' . $esc($url) . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
};
$editId = filter_var($_GET['edit'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$article = null;
if (isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT id, slug, title, `lead`, body, category, source_name, source_url, published_at, modified_at
        FROM news_articles WHERE id = ? AND status = 'published'");
    $stmt->execute([$editId ?: 0]);
    $article = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$article) {
        http_response_code(404);
        exit('Опубликованная новость не найдена');
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $field = static fn(string $key): string => is_string($_POST[$key] ?? null)
        ? str_replace(["\r\n", "\r"], "\n", trim($_POST[$key])) : '';
    if (!validateCSRFToken($field('csrf_token'))) {
        http_response_code(403);
        exit('Срок действия формы истёк. Обновите страницу.');
    }
    try {
        $action = $field('action');
        if (!$article && in_array($action, ['enable', 'disable'], true)) {
            $news->setEnabled($action === 'enable');
            $notice = $action === 'enable' ? 'Автоматический выпуск включён.' : 'Автоматический выпуск выключен.';
        } elseif ($article && $action === 'save') {
            foreach (['category', 'title', 'lead', 'body'] as $name) {
                $article[$name] = $field($name);
            }
            $news->edit($editId, $article['category'], $article['title'], $article['lead'], $article['body']);
            $notice = 'Изменения сохранены.';
        } elseif ($article && $action === 'withdraw' && $field('confirm') === 'yes') {
            $news->withdraw($editId);
            $notice = 'Новость снята с публикации.';
        } else {
            http_response_code(400);
            exit('Некорректное действие');
        }
        $_SESSION['news_notice'] = $notice;
        header('Location: /admin/news/', true, 303);
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Ошибка управления новостями (' . get_class($e) . ' ' . $e->getCode() . ')');
        $error = 'Не удалось сохранить изменения. Повторите попытку позже.';
    }
}

$csrf = $esc(generateCSRFToken());
$notice = $_SESSION['news_notice'] ?? '';
unset($_SESSION['news_notice']);
$pageTitle = $article ? 'Редактирование новости' : 'Новости';
$additionalCSS = ['/admin/news/news.css?v=' . filemtime(__DIR__ . '/news.css')];

if (!$article) {
    $enabled = $news->enabled();
    $sources = $db->query('SELECT source_name, state, detail, checked_at FROM news_sources ORDER BY source_name')->fetchAll(PDO::FETCH_ASSOC);
    $counts = $db->query('SELECT status, COUNT(*) FROM news_queue GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $totalReceived = array_sum($counts);
    $totalPublished = $news->countPublished();
    $queue = ($_GET['tab'] ?? '') === 'queue';
    $labels = [
        'pending' => 'Ожидают', 'processing' => 'В работе', 'skipped' => 'Пропущены',
        'failed' => 'Ошибки', 'published' => 'Выпущены',
    ];
    $status = is_string($_GET['status'] ?? null) && isset($labels[$_GET['status']]) ? $_GET['status'] : '';
    $total = $queue ? ($status ? ($counts[$status] ?? 0) : $totalReceived) : $totalPublished;
    $perPage = 20;
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min($pages, max(1, (int)filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT)));
    $offset = ($page - 1) * $perPage;
    if ($queue) {
        $stmt = $db->prepare('SELECT source_title, source_name, source_url, updated_at, status, reason, attempts
            FROM news_queue ' . ($status ? 'WHERE status = ? ' : '') . 'ORDER BY updated_at DESC, id DESC LIMIT ? OFFSET ?');
        $stmt->execute($status ? [$status, $perPage, $offset] : [$perPage, $offset]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = $news->published($perPage, $offset);
    }
    $pageUrl = $queue ? '?tab=queue&status=' . $status . '&page=' : '?page=';
}
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header news-admin-bar">
    <h1><?= $pageTitle ?></h1>
    <a href="<?= $article ? '/admin/news/' : '/novosti/' ?>"><?= $article ? '← К списку новостей' : 'Открыть на сайте →' ?></a>
</div>
<?php if ($error): ?><p role="alert" class="alert alert-error"><?= $esc($error) ?></p><?php endif; ?>
<?php if ($notice): ?><p role="status" class="alert alert-success"><?= $esc($notice) ?></p><?php endif; ?>
<?php if ($article): ?>
    <form method="post" class="content-card card-body">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="save">
        <p class="form-group">Опубликовано <?= $stamp($article['published_at']) ?> мск · <?= $sourceLink($article) ?> ·
            <a href="<?= $esc(News::url($article)) ?>" target="_blank" rel="noopener">Открыть новость</a></p>
        <div class="form-group">
            <label for="category">Рубрика</label>
            <select class="form-control" id="category" name="category" required>
                <?php foreach (News::CATEGORIES as $key => $title): ?>
                    <option value="<?= $esc($key) ?>" <?= $article['category'] === $key ? 'selected' : '' ?>><?= $esc($title) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="title">Заголовок</label>
            <input id="title" class="form-control" name="title" required minlength="15" maxlength="120" value="<?= $esc($article['title']) ?>">
            <p class="form-help">От 15 до 120 символов, без точки в конце. Используйте обычный регистр.</p>
        </div>
        <div class="form-group">
            <label for="lead">Вступление</label>
            <textarea class="form-control" id="lead" name="lead" required rows="4" minlength="40" maxlength="550"><?= $esc($article['lead']) ?></textarea>
            <p class="form-help">От 40 до 550 символов.</p>
        </div>
        <div class="form-group">
            <label for="body">Основной текст</label>
            <textarea class="form-control" id="body" name="body" required rows="16" minlength="100" maxlength="8000"><?= $esc($article['body']) ?></textarea>
            <p class="form-help">От 100 до 8000 символов. Разделяйте абзацы пустой строкой. HTML не поддерживается.</p>
        </div>
        <button type="submit" class="btn btn-primary">Сохранить изменения</button>
    </form>
    <details class="content-card card-body">
        <summary>Снять с публикации</summary>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="withdraw">
            <p class="form-group"><label><input type="checkbox" name="confirm" value="yes" required>
                Убрать новость с сайта, из карт сайта и лент. Вернуть её через админку нельзя.</label></p>
            <button type="submit" class="btn btn-danger">Подтвердить снятие</button>
        </form>
    </details>
<?php else: ?>
    <form method="post" class="content-card card-body news-admin-bar">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <div><strong>Автоматический выпуск <?= $enabled ? 'включён' : 'выключен' ?></strong>
            <p>Проверка каждые 30 минут. До пяти новостей в сутки. Время указано по Москве.</p>
        </div>
        <button type="submit" class="btn <?= $enabled ? 'btn-secondary' : 'btn-primary' ?>" name="action" value="<?= $enabled ? 'disable' : 'enable' ?>">
            <?= $enabled ? 'Выключить' : 'Включить' ?>
        </button>
    </form>
    <div class="stats-grid news-admin-stats">
        <?php foreach (['Получено всего' => $totalReceived, 'На сайте' => $totalPublished, 'Пропущено' => $counts['skipped'] ?? 0, 'Ошибок' => $counts['failed'] ?? 0] as $label => $number): ?>
            <div class="stat-card"><div class="stat-label"><?= $label ?></div><div class="stat-value"><?= (int)$number ?></div></div>
        <?php endforeach; ?>
    </div>
    <section class="content-card">
        <div class="card-header"><h2>Проверка источников</h2></div>
        <?php if (!$sources): ?><p class="card-body">Проверок пока не было.</p><?php else: ?>
            <div class="news-admin-table">
                <table class="admin-table">
                    <thead><tr><th>Источник</th><th>Результат</th><th>Детали</th><th>Проверен</th></tr></thead>
                    <tbody>
                    <?php foreach ($sources as $source): ?>
                        <tr>
                            <td><?= $esc($source['source_name']) ?></td>
                            <td><?= $source['state'] === 'ok' ? '<span class="badge badge-success">Доступен</span>' : '<span class="badge badge-danger">Ошибка</span>' ?></td>
                            <td><?= $esc($source['detail']) ?></td>
                            <td><?= $stamp($source['checked_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <section class="content-card">
        <nav class="card-header news-admin-tabs" aria-label="Разделы новостей">
            <a href="/admin/news/" <?= !$queue ? 'aria-current="page"' : '' ?>>На сайте</a>
            <a href="?tab=queue" <?= $queue ? 'aria-current="page"' : '' ?>>Журнал обработки</a>
        </nav>
        <?php if ($queue): ?>
            <nav class="card-header news-admin-tabs" aria-label="Статус обработки">
                <?php foreach (['' => 'Все'] + $labels as $key => $label): ?>
                    <a href="?tab=queue&amp;status=<?= $key ?>" <?= $status === $key ? 'aria-current="page"' : '' ?>>
                        <?= $label ?> (<?= $key === '' ? $totalReceived : (int)($counts[$key] ?? 0) ?>)
                    </a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
        <?php if (!$rows): ?><p class="card-body">Здесь пока нет материалов.</p><?php else: ?>
            <div class="news-admin-table">
                <table class="admin-table">
                    <thead><tr>
                        <?php if ($queue): ?><th>Изменено</th><th>Исходное сообщение</th><th>Статус</th><th>Попытки</th><th>Причина</th>
                        <?php else: ?><th>Опубликовано</th><th>Новость</th><th>Рубрика</th><th>Действие</th><?php endif; ?>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr>
                            <?php if ($queue): ?>
                                <td><?= $stamp($row['updated_at']) ?></td>
                                <td><?= $esc($row['source_title']) ?><br><?= $sourceLink($row) ?></td>
                                <td><?= $esc($labels[$row['status']] ?? $row['status']) ?></td>
                                <td><?= (int)$row['attempts'] ?></td>
                                <td><?= $esc($row['reason'] ?: '—') ?></td>
                            <?php else: ?>
                                <td><?= $stamp($row['published_at']) ?></td>
                                <td><a href="<?= $esc(News::url($row)) ?>"><?= $esc($row['title']) ?></a><br><?= $sourceLink($row) ?></td>
                                <td><?= $esc(News::CATEGORIES[$row['category']]) ?></td>
                                <td><a class="btn btn-secondary btn-sm" href="?edit=<?= (int)$row['id'] ?>">Изменить</a></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if ($pages > 1): ?>
            <nav class="card-body news-admin-tabs" aria-label="Страницы">
                <?php if ($page > 1): ?><a href="<?= $esc($pageUrl . ($page - 1)) ?>">← Назад</a><?php endif; ?>
                Страница <?= $page ?> из <?= $pages ?>
                <?php if ($page < $pages): ?><a href="<?= $esc($pageUrl . ($page + 1)) ?>">Далее →</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
