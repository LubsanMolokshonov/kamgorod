<?php
$sources = [
    'Пункт 35. Режим и распорядок дня' => 'https://www.consultant.ru/document/cons_doc_LAW_435832/f4070838a737641af08b3aa268d5f8aed8b65efe/',
    'СанПиН 1.2.3685-21, таблица 6.7' => 'https://sudact.ru/law/postanovlenie-glavnogo-gosudarstvennogo-sanitarnogo-vracha-rf-ot_1430/sanpin-1.2.3685-21/vi/tablitsa-6.7_1/',
    'СанПиН 2.3/2.4.4282-26, раздел VIII' => 'https://sudact.ru/law/postanovlenie-glavnogo-gosudarstvennogo-sanitarnogo-vracha-rf-ot_1448/prilozhenie/viii/',
];
?>
<section>
  <div class="fop-bar">
    <h2>Пример режима дня <small><?= fopEscape($caption) ?></small></h2>
    <a class="fop-btn" href="<?= fopEscape(fopUrl($slug, compact('age', 'season', 'duration') + ['file' => 'schedule'])) ?>" download><?= fopIcon('download') ?>Скачать таблицу DOCX</a>
  </div>
  <p class="fop-hint"><?= fopEscape($routineNote) ?></p>
  <table class="fop-table fop-routine">
    <thead><tr><th>Время</th><th>Распорядок группы</th></tr></thead>
    <tbody>
      <?php foreach ($schedule as [$interval, $activity]): ?>
        <tr><th scope="row"><?= fopEscape($interval) ?></th><td><?= fopEscape($activity) ?></td></tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>
