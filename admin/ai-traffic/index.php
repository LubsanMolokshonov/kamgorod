<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../classes/AiTrafficAnalytics.php';

header('Cache-Control: private, no-store');
$pageTitle = 'Переходы из ИИ';
$additionalCSS = ['/assets/css/admin-ai-traffic.css?v=' . filemtime(__DIR__ . '/../../assets/css/admin-ai-traffic.css')];
$filters = AiTrafficAnalytics::defaults();
$report = null;
try {
    $filters = AiTrafficAnalytics::filters($_GET);
    $report = (new AiTrafficAnalytics($db))->report($filters);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    $error = $e->getMessage();
} catch (Throwable $e) {
    http_response_code(500);
    error_log('Ошибка отчёта переходов из ИИ: ' . get_class($e) . ' ' . $e->getCode());
    $error = 'Не удалось загрузить отчёт. Повторите попытку позже.';
}
$h = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$number = static fn($value) => number_format($value, 0, ',', ' ');
$money = static fn($value) => number_format($value / 100, 2, ',', ' ') . ' ₽';
$percent = static fn($a, $b) => $b > 0 ? number_format($a * 100 / $b, 2, ',', ' ') . '%' : '—';
$average = static fn($row) => $row['paid'] ? $money($row['revenue'] / $row['paid']) : '—';
$url = static fn($parts) => '?' . http_build_query($parts + $filters);
$table = static function (string $section, string $label, array $rows) use ($h, $number, $money, $percent, $average, $url) {
    $columns = ['Визиты', 'Заказы', 'Оплачено', 'Конверсия', 'Выручка', 'Средний чек'];
    ?>
    <div class="ai-scroll" tabindex="0" role="region" aria-label="<?= $h($label) ?>">
        <table class="admin-table ai-table">
            <thead>
                <tr>
                    <th scope="col"><?= $h($label) ?></th>
                    <?php foreach ($columns as $column): ?><th scope="col"><?= $column ?></th><?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $name => $row): ?>
                <tr>
                    <th scope="row">
                        <?php if ($section === 'services'): ?>
                            <a href="<?= $h($url(['service' => $name])) ?>"><?= $h(AiTrafficAnalytics::SERVICES[$name]) ?></a>
                        <?php elseif ($section === 'days'): ?>
                            <?= $h(implode('.', array_reverse(explode('-', $name)))) ?>
                        <?php else: ?>
                            <?= $h($name) ?>
                        <?php endif; ?>
                    </th>
                    <?php foreach ([
                        $number($row['visits']), $number($row['orders']), $number($row['paid']),
                        $percent($row['converted'], $row['visits']), $money($row['revenue']), $average($row),
                    ] as $key => $value): ?>
                        <td data-label="<?= $columns[$key] ?>"><?= $h($value) ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
};

include __DIR__ . '/../includes/header.php';
?>
<div class="ai-traffic">
    <div class="page-header">
        <h1>Переходы из ИИ</h1>
        <p>Визиты по московскому времени. Оплаты и возвраты отнесены к дате визита, даже если они прошли позже.</p>
    </div>
    <form method="get" class="content-card ai-filters">
        <label>С даты <input type="date" name="date_from" required value="<?= $h($filters['date_from']) ?>"></label>
        <label>По дату <input type="date" name="date_to" required value="<?= $h($filters['date_to']) ?>"></label>
        <?php foreach ([
            'service' => ['Источник', ['all' => 'Все сервисы'] + AiTrafficAnalytics::SERVICES],
            'product_type' => ['Направление', ['all' => 'Все направления'] + AiTrafficAnalytics::PRODUCTS],
        ] as $field => [$title, $options]): ?>
            <label><?= $h($title) ?>
                <select name="<?= $field ?>">
                    <?php foreach ($options as $key => $name): ?>
                        <option value="<?= $h($key) ?>" <?= $key === $filters[$field] ? 'selected' : '' ?>><?= $h($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endforeach; ?>
        <button type="submit" class="btn btn-primary">Применить</button>
        <a href="/admin/ai-traffic/">Сбросить</a>
    </form>
    <?php if (isset($error)): ?>
        <p class="alert alert-error" role="alert"><?= $h($error) ?></p>
    <?php else:
        $total = $report['totals'];
        $cards = [
            ['Визиты из ИИ', $number($total['visits'])],
            ['Доля всех визитов', $percent($total['visits'], $report['all_visits'])],
            ['Создано заказов', $number($total['orders'])],
            ['Оплачено заказов', $number($total['paid'])],
            ['Конверсия в оплату', $percent($total['converted'], $total['visits'])],
            ['Выручка после возвратов', $money($total['revenue'])],
            ['Средний чек', $average($total)],
        ];
        ?>
        <dl class="ai-cards">
            <?php foreach ($cards as [$title, $value]): ?>
                <div class="stat-card">
                    <dt class="stat-label"><?= $h($title) ?></dt>
                    <dd class="stat-value"><?= $h($value) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <details class="ai-info" <?= $filters['product_type'] !== 'all' ? 'open' : '' ?>>
            <summary>Как считаются показатели</summary>
            <p>Учитываем явный источник в ссылке и, если его нет, домен перехода. Обычная выдача поисковиков и визиты без признаков ИИ в выборку не входят. Всего за период зарегистрировано <?= $number($report['all_visits']) ?> визитов без известных ботов.</p>
            <p>Конверсия показывает долю визитов с оплатой. Несколько покупок в одном визите дают одну конверсию. Полный возврат исключает оплату, частичный уменьшает выручку. Учитываются только заказы со связью с визитом.</p>
            <p>Направление фильтрует заказы, сохраняя общее число визитов выбранного источника. Смешанный заказ входит в каждое своё направление, а в общий итог попадает один раз. Выручка распределяется пропорционально ценам платных позиций.</p>
        </details>
        <?php if ($total['visits'] === 0): ?>
            <div class="content-card empty-state"><h2>Переходов из ИИ не найдено</h2><p>Проверьте выбранный период и источник.</p></div>
        <?php else: ?>
            <section class="content-card">
                <div class="card-header"><h2>Источники переходов</h2></div>
                <?php $table('services', 'Сервис', $report['services']); ?>
            </section>
            <section class="content-card">
                <div class="card-header"><h2>Визиты по дням</h2></div>
                <?php $max = max(array_column($report['days'], 'visits')); ?>
                <div class="ai-chart" tabindex="0" role="region" aria-label="Число визитов по дням">
                    <?php foreach ($report['days'] as $day => $row):
                        $label = implode('.', array_reverse(explode('-', substr($day, 5))));
                        ?>
                        <div class="ai-column" title="<?= $h($label) ?> · <?= $number($row['visits']) ?> визитов">
                            <span><?= $number($row['visits']) ?></span>
                            <i style="height: <?= (int)round(110 * $row['visits'] / $max) ?>px"></i>
                            <time datetime="<?= $h($day) ?>"><?= $h($label) ?></time>
                        </div>
                    <?php endforeach; ?>
                </div>
                <details class="ai-daily">
                    <summary>Заказы и выручка по дням</summary>
                    <?php $table('days', 'Дата визита', array_reverse($report['days'], true)); ?>
                </details>
            </section>
            <?php
            $pageCount = (int)ceil(count($report['pages']) / 25);
            $pageNum = min($pageCount, max(1, (int)filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT)));
            ?>
            <section id="landing-pages" class="content-card">
                <div class="card-header"><h2>Страницы входа по выручке</h2></div>
                <?php $table('pages', 'Страница', array_slice($report['pages'], 25 * ($pageNum - 1), 25, true)); ?>
                <?php if ($pageCount > 1): ?>
                    <nav class="ai-pages" aria-label="Страницы входа">
                        <?php if ($pageNum > 1): ?><a href="<?= $h($url(['p' => $pageNum - 1])) ?>#landing-pages">← Назад</a><?php endif; ?>
                        <span><?= $pageNum ?> из <?= $pageCount ?></span>
                        <?php if ($pageNum < $pageCount): ?><a href="<?= $h($url(['p' => $pageNum + 1])) ?>#landing-pages">Далее →</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
