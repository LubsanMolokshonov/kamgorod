<?php
$sources = [
    'Пункт 15. Планируемые результаты' => FOP_LAW . 'ii/15/',
    'Пункт 15.3. Дошкольный возраст' => FOP_LAW . 'ii/15/15.3/',
    'Пункт 16. Педагогическая диагностика' => FOP_LAW . 'ii/16/',
];
$examples = require $toolRoot . 'results.php';
?>
<section class="fop-observations">
  <h2><?= $ageLabel ?></h2>
  <p class="fop-note">У каждого ребёнка свой темп. Замечайте его инициативу, интерес и изменения в привычных ситуациях. Один эпизод не даёт оснований для вывода об уровне развития. Не ставьте баллы и не сравнивайте детей между собой.</p>
  <?php foreach ($examples[$age] as [$topic, $signal, $example, $support, $family]): ?>
    <article class="fop-observation">
      <div><h3><?= fopEscape($topic) ?></h3><p><?= fopEscape($signal) ?></p></div>
      <dl>
        <dt>Пример наблюдения</dt><dd><?= fopEscape($example) ?></dd>
        <dt>В группе</dt><dd><?= fopEscape($support) ?></dd>
        <dt>Дома с родителями</dt><dd><?= fopEscape($family) ?></dd>
      </dl>
    </article>
  <?php endforeach; ?>
  <p class="fop-hint">Это примеры наблюдений. В следующий раз отметьте, что ребёнок начал сам, к кому обратился, чем помог взрослый и что изменилось. Наблюдайте в разных ситуациях, когда ребёнку комфортно.</p>
</section>
