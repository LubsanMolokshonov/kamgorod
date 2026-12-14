<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/fop-do/tools.php';

$toolRoot = __DIR__ . '/../includes/fop-do/';
$requestedPath = rtrim((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/') . '/';
$slug = trim(substr($requestedPath, strlen(fopPath(''))), '/');
if (!isset(FOP_TOOLS[$slug]) || fopPath($slug) !== $requestedPath) {
    http_response_code(404);
    exit;
}

$now = new DateTimeImmutable('today', new DateTimeZone('Asia/Tomsk'));
$thisMonth = (int)$now->format('n');
$start = (int)$now->format('Y') - (int)($thisMonth < 9);
$years = [];
foreach (range($start - 1, $start + 2) as $first) {
    $years[$first] = $first . '/' . ($first + 1);
}
$year = fopChoice($_GET['year'] ?? null, $years, $start);
$month = fopChoice($_GET['month'] ?? null, FOP_MONTHS, $thisMonth);
$calendarYear = $year + (int)($month < 9);
$ages = match ($slug) {
    'rezhim-dnya' => [0 => '1–1,5 года', 1 => '1,5–2 года'] + FOP_AGES,
    'rezultaty' => FOP_STAGES,
    'chtenie' => [0 => 'Все возрасты'] + FOP_AGES,
    default => FOP_AGES,
};
$age = fopChoice($_GET['age'] ?? null, $ages, $slug === 'chtenie' ? 0 : 4);
$ageLabel = $ages[$age];
$file = $_GET['file'] ?? null;
$view = match ($slug) {
    '' => 'calendar',
    'rezhim-dnya' => 'routine',
    'chtenie' => 'books',
    'rezultaty' => 'results',
    'rabochaya-programma' => 'program',
};

if ($view === 'routine') {
    require_once $toolRoot . 'routine.php';
    $season = fopChoice($_GET['season'] ?? null, FOP_SEASONS, in_array($thisMonth, [6, 7, 8]) ? 'warm' : 'cold');
    $duration = fopChoice($_GET['duration'] ?? null, FOP_HOURS, 720);
    $schedule = fopDaySchedule($age, $season, $duration);
    $routineNote = FOP_ROUTINE_NOTE . ($duration <= 600 ? FOP_SHORT_DAY_NOTE : '');
    $caption = $ageLabel . ' · ' . FOP_SEASONS[$season] . ' сезон · ' . FOP_HOURS[$duration];
    if ($file === 'schedule') {
        require_once $toolRoot . 'documents.php';
        fopDownloadSchedule($caption, $schedule, $routineNote);
        exit;
    }
} elseif ($view === 'program') {
    require_once $toolRoot . 'program.php';
    $sections = fopProgram($age, $years[$year]);
    $plan = fopPlan($age, $year);
    if (in_array($file, ['example', 'template'], true)) {
        require_once $toolRoot . 'documents.php';
        fopDownloadProgram($ageLabel, $years[$year], $sections, $plan, $file === 'template');
        exit;
    }
}

require_once __DIR__ . '/../config/database.php';
[, $heading, $intro] = FOP_TOOLS[$slug];
$pageTitle = $heading . (str_contains($heading, 'ФОП ДО') ? '' : ' · ФОП ДО') . ' | ' . PUBLIC_SITE_NAME;
$pageDescription = $intro;
$canonicalUrl = rtrim(SITE_URL, '/') . fopPath($slug);
$rdActivePage = 'materialy';
$additionalCSS = ['/assets/css/fop-do.css'];
$additionalJS = ['/assets/js/fop-do.js'];
include __DIR__ . '/../includes/header-redesign.php';
?>
<div class="fop rd-wrap">
  <header class="fop-hero">
    <div>
      <p class="fop-eyebrow">Детский сад <span>•</span> ФОП ДО</p>
      <h1><?= fopEscape($heading) ?></h1>
      <p><?= fopEscape($intro) ?></p>
    </div>
    <img src="<?= fopEscape(assetUrl('/assets/images/fop-do.svg')) ?>" width="360" height="170" alt="">
  </header>
  <nav class="fop-nav" aria-label="Инструменты воспитателя">
    <?php foreach (FOP_TOOLS as $key => [$title]):
        $params = [];
        if (isset($_GET['age']) && ($age > 0 || $view !== 'books')) {
            $params['age'] = match ($key) {
                'rezultaty' => max(2, $age),
                'rezhim-dnya' => $age,
                default => max(1, $age),
            };
        }
        if (in_array($key, ['', 'rabochaya-programma'], true) && (isset($_GET['year']) || isset($_GET['month']))) {
            $params += compact('month', 'year');
        }
    ?>
      <a href="<?= $slug === $key ? '#selection' : fopEscape(fopUrl($key, $params)) ?>" <?= $slug === $key ? 'aria-current="page"' : '' ?>><?= fopIcon($key) ?><?= fopEscape($title) ?></a>
    <?php endforeach; ?>
  </nav>

  <form class="fop-filters" action="<?= fopPath($slug) ?>#selection" method="get" id="selection">
    <?php
    fopSelect('age', $view === 'results' ? 'Возрастной ориентир' : 'Возраст детей', $ages, $age);
    if ($view === 'calendar' || $view === 'program') {
        fopSelect('year', 'Учебный год', $years, $year);
        fopSelect('month', $view === 'program' ? 'Месяц для примера' : 'Месяц', FOP_MONTHS, $month);
    } elseif ($view === 'routine') {
        fopSelect('season', 'Сезон', FOP_SEASONS, $season);
        fopSelect('duration', 'Время в саду', FOP_HOURS, $duration);
    } elseif ($view === 'books') {
        $books = require $toolRoot . 'books.php';
        $authors = array_unique(array_column($books, 1));
        $genres = array_unique(array_column($books, 3));
        sort($authors);
        sort($genres);
        $authors = ['' => 'Все авторы'] + array_combine($authors, $authors);
        $genres = ['' => 'Все жанры'] + array_combine($genres, $genres);
        $author = fopChoice($_GET['author'] ?? null, $authors, '');
        $genre = fopChoice($_GET['genre'] ?? null, $genres, '');
        fopSelect('author', 'Автор или традиция', $authors, $author);
        fopSelect('genre', 'Жанр', $genres, $genre);
        $query = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
        ?>
        <label><span>Поиск</span><input type="search" name="q" value="<?= fopEscape($query) ?>" maxlength="100" placeholder="Книга или автор"></label>
        <?php
    }
    ?>
    <button class="fop-btn fop-apply">Показать</button>
    <button type="button" class="fop-btn fop-light" data-print hidden><?= fopIcon('print') ?><?= $view === 'calendar' ? 'Печать месяца' : 'Распечатать' ?></button>
  </form>
  <?php include $toolRoot . $view . '-view.php'; ?>
  <aside class="fop-sources">
    <strong>Методическая основа</strong>
    <p>Федеральная образовательная программа дошкольного образования, приказ Минпросвещения России от 25.11.2022 № 1028.</p>
    <?php foreach ($sources as $label => $href): ?>
      <a href="<?= fopEscape($href) ?>" target="_blank" rel="noopener noreferrer"><?= fopEscape($label) ?> ↗</a>
    <?php endforeach; ?>
  </aside>
</div>
<?php include __DIR__ . '/../includes/footer-redesign.php'; ?>
