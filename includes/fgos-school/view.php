<?php
require_once __DIR__ . '/helpers.php';
$stageQuery = $schoolStage ? '?stage=' . $schoolStage : '';
if ($schoolView === 'school'): ?>
<div class="school-shortcuts">
    <a href="<?= SCHOOL_ROOT ?>komplekty/"><b>49 комплектов Word</b><span>Планы, задания и ответы</span><?= fgosIcon('arrow') ?></a>
    <a href="<?= SCHOOL_ROOT ?>izmeneniya/"><b>Что изменилось в <?= SCHOOL_YEAR ?> году</b><span>Когда переходить на новые программы</span><?= fgosIcon('arrow') ?></a>
</div>
<section class="fg-compare">
    <h2>Когда открыть ФГОС, а когда ФОП</h2>
    <p>Если нужен результат к концу конкретного класса, откройте федеральную образовательную программу (ФОП) и выберите предмет. Требования ко всей ступени школы собраны в стандарте (ФГОС).</p>
    <div class="school-hubs school-three">
        <?php foreach (SCHOOL_STAGES as $stageKey=>[$name,$grades,$abbr]): ?>
            <div><span><?= $grades ?></span><h3><?= $name ?></h3>
                <a href="<?= SCHOOL_ROOT . $stageKey ?>/">ФГОС <?= $abbr ?> <?= fgosIcon('arrow') ?></a>
                <a href="<?= SCHOOL_ROOT . $stageKey ?>/fop/">ФОП и предметы <?= fgosIcon('arrow') ?></a>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<section class="fg-compare">
    <h2>К уроку и к работе с классом</h2>
    <?php schoolNextLinks('', $guidePath, true); ?>
</section>
<section class="fg-compare">
    <h2>Как проверить, что дети поняли дроби</h2>
    <?php $sample = schoolLessons()['05-matematika-base']; ?>
    <div class="fg-scene">
        <h3>5 класс · <?= fgosEscape($sample['title']) ?></h3>
        <dl><dt>Результат урока</dt><dd><?= fgosEscape($sample['goal']) ?></dd>
            <dt>Задание</dt><dd><?= fgosEscape($sample['practice'][0][0]) ?></dd>
            <dt>Проверка</dt><dd><?= fgosEscape($sample['practice'][0][1]) ?></dd>
        </dl>
        <a class="fg-link" href="<?= fgosEscape(schoolLessonUrl($sample)) ?>">Разобрать урок и скачать комплект <?= fgosIcon('arrow') ?></a>
    </div>
</section>
<?php elseif ($schoolView === 'library'):
    require __DIR__ . '/library.php';
elseif ($schoolView === 'subject'):
    require __DIR__ . '/subject.php';
else:
    $abbr = SCHOOL_STAGES[$schoolStage][2];
    $points = SCHOOL_POINTS[$schoolStage];
    $standardLink = SCHOOL_ROOT . $schoolStage . '/';
    $programLink = $standardLink . 'fop/';
    $ref = static fn(string $name) => schoolRef($schoolStage, $name);
    if ($schoolView === 'method') require __DIR__ . '/methods.php';
    else require __DIR__ . '/stage.php';
endif; ?>
