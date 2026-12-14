<?php
require_once __DIR__ . '/calendar.php';
$sources = ['Пункт 36.4. Памятные даты' => FOP_LAW . 'iv/36/36.4/'];
$monthName = FOP_MONTHS[$month];
$events = fopCalendarEvents($calendarYear, $month, $age);
$monthUrl = fopEscape(fopUrl('', compact('age', 'year', 'month')));
$byDay = array_column($events, 'title', 'day');
$firstDay = $now->setDate($calendarYear, $month, 1);
$today = $now->format('Y-m') === $firstDay->format('Y-m') ? (int)$now->format('j') : 0;
$upcoming = array_filter(array_keys($byDay), static fn($day) => $day >= $today);
$openDay = $upcoming ? min($upcoming) : array_key_first($byDay);
?>
<div class="fop-layout">
  <aside class="fop-sheet fop-calendar">
    <div class="fop-bar">
      <?php foreach ([-1, 1] as $shift):
          $next = $firstDay->modify("$shift month");
          $m = (int)$next->format('n');
          $y = (int)$next->format('Y') - (int)($m < 9);
          if ($shift === 1): ?>
            <h2><?= $monthName ?> <?= $calendarYear ?></h2>
          <?php endif; ?>
          <?php if (isset($years[$y])): ?>
            <a class="fop-shift" href="<?= fopEscape(fopUrl('', ['age' => $age, 'year' => $y, 'month' => $m])) ?>#selection"
               aria-label="<?= FOP_MONTHS[$m] ?> <?= $next->format('Y') ?>"><?= fopIcon('arrow') ?></a>
          <?php else: ?><span></span><?php endif; ?>
      <?php endforeach; ?>
    </div>
    <div class="fop-grid">
      <?php foreach (['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'] as $weekday): ?>
        <small><?= $weekday ?></small>
      <?php endforeach; ?>
      <?= str_repeat('<span></span>', (int)$firstDay->format('N') - 1) ?>
      <?php for ($day = 1; $day <= (int)$firstDay->format('t'); $day++): ?>
        <div <?= $day === $today ? 'aria-current="date"' : '' ?>>
          <?php if (isset($byDay[$day])): ?>
            <a href="<?= $monthUrl ?>#event-<?= $day ?>" aria-label="<?= $day ?> <?= FOP_DATES[$month] ?>. <?= fopEscape($byDay[$day]) ?>"><?= $day ?></a>
          <?php else: ?><?= $day ?><?php endif; ?>
        </div>
      <?php endfor; ?>
    </div>
    <p class="fop-legend">Выделены дни со сценариями</p>
  </aside>
  <section class="fop-events">
    <h2>События месяца <span class="fop-print-only">· <?= $monthName ?> <?= $calendarYear ?> · <?= $ageLabel ?></span></h2>
    <?php foreach ($events as $event): ?>
      <details class="fop-sheet fop-event" id="event-<?= $event['day'] ?>" <?= $event['day'] === $openDay ? 'open' : '' ?>>
        <summary>
          <span class="fop-date"><b><?= $event['day'] ?></b><?= FOP_DATES[$month] ?></span>
          <span><small><?= fopEscape($event['source']) ?></small><strong><?= fopEscape($event['title']) ?></strong></span>
          <?= fopIcon('down') ?>
        </summary>
        <div class="fop-event-body">
          <h3>«<?= fopEscape($event['idea']) ?>»</h3>
          <p><b>Материалы для игры</b><br><?= fopEscape($event['materials']) ?></p>
          <ol><?php foreach ($event['steps'] as $step): ?><li><?= fopEscape($step) ?></li><?php endforeach; ?></ol>
          <div class="fop-bar">
            <h4>Карточки для взрослого</h4>
            <button type="button" class="fop-link" data-print="event" hidden><?= fopIcon('print') ?>Печать сценария</button>
          </div>
          <div class="fop-cards">
            <?php foreach ($event['cards'] as $card): ?><span><?= fopEscape($card) ?></span><?php endforeach; ?>
          </div>
        </div>
      </details>
    <?php endforeach; ?>
    <p class="fop-hint">Здесь собраны отдельные даты из федерального плана и дополнительные идеи редакции. Сценарии и карточки подготовил «ФГОС-практикум». Выбирайте события с учётом интересов детей и программы сада.</p>
  </section>
</div>
