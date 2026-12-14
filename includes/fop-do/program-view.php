<?php
$sources = [
    'ФОП ДО. Общие положения' => FOP_LAW . 'i/',
    'Пункт 17. Образовательные области' => FOP_LAW . 'iii/17/',
    'Пункт 36. Календарный план' => 'https://www.consultant.ru/document/cons_doc_LAW_435832/cf8db9c9bf8774b715a17075af0a2dbf125d01b5/',
];
[$planMonth, $theme, $activity, $exampleDay] = $plan[$month];
?>
<section>
  <div class="fop-bar">
    <h2>Программа группы <small><?= $ageLabel ?> · <?= $years[$year] ?> учебный год</small></h2>
    <div class="fop-actions">
      <a class="fop-btn" href="<?= fopEscape(fopUrl($slug, compact('age', 'year') + ['file' => 'example'])) ?>" download><?= fopIcon('download') ?>Образец DOCX</a>
      <a class="fop-btn fop-light" href="<?= fopEscape(fopUrl($slug, compact('age', 'year') + ['file' => 'template'])) ?>" download><?= fopIcon('download') ?>Шаблон DOCX</a>
    </div>
  </div>
  <p class="fop-hint"><?= fopEscape(FOP_PROGRAM_NOTE) ?> В обоих файлах есть таблица на 12 месяцев.</p>
  <div class="fop-month-example">
    <h3><?= $planMonth ?> · <?= fopEscape($theme) ?></h3>
    <p><?= fopEscape($activity) ?></p>
    <div class="fop-actions">
      <a class="fop-btn" href="/material-generator/ktp-fragment/?fop_age=<?= $age ?>&amp;fop_month=<?= $month ?>#generator-form">Открыть в ИИ-генераторе <?= fopIcon('arrow') ?></a>
      <a class="fop-link" href="<?= fopEscape(fopUrl('', compact('age', 'year', 'month'))) ?>#event-<?= $exampleDay ?>">Сценарий и карточки</a>
    </div>
    <p class="fop-hint">Генератор подготовит фрагмент календарно-тематического плана. Возраст, программа, область и тема уже выбраны. Проверьте поля и укажите объём перед запуском.</p>
  </div>
  <?php foreach ($sections as $sectionTitle => $items): ?>
    <details class="fop-sheet fop-section" open>
      <summary><strong><?= fopEscape($sectionTitle) ?></strong><?= fopIcon('down') ?></summary>
      <dl>
        <?php foreach ($items as [$label, $example]): ?>
          <dt><?= fopEscape($label) ?></dt><dd><?= fopEscape($example) ?></dd>
        <?php endforeach; ?>
      </dl>
    </details>
  <?php endforeach; ?>
</section>
