<section id="choose">
    <h2>Класс и уровень изучения</h2>
    <?php if ($schoolNotice): ?><p role="alert"><?= fgosEscape($schoolNotice) ?></p><?php endif; ?>
    <?php foreach (SCHOOL_LEVELS as $code=>$name):
        $levelPrograms = array_filter($variants, static fn($v)=>$v['level'] === $code);
        if (!$levelPrograms) continue; ?>
        <div class="school-switch">
            <?php if (count(array_unique(array_column($variants,'level'))) > 1): ?><b><?= $name ?></b><?php endif; ?>
            <?php foreach ($levelPrograms as $item): foreach ($item['grades'] as $g): ?>
                <a href="<?= fgosEscape(schoolSubjectUrl($item,$g)) ?>#choose" data-grade="<?= $g ?>" data-level="<?= $code ?>"
                    <?= $schoolProgram && $schoolGrade === $g && $schoolLevel === $code ? 'aria-current="true"' : '' ?>><?= $g ?> класс</a>
            <?php endforeach; endforeach; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($schoolProgram): ?>
        <p><a class="fg-link" href="<?= fgosEscape($schoolProgram['url']) ?>" target="_blank" rel="noopener noreferrer"><?= isset($schoolProgram['section']) ? 'Открыть ФОП, раздел ' . fgosEscape($schoolProgram['section']) : 'Открыть федеральную рабочую программу' ?> <?= fgosIcon('external') ?></a></p>
        <?php if ($schoolSubject === 'obzr'): ?>
            <p>Показаны выдержки из курса «Безопасность жизнедеятельности». Результаты даны для всей ступени. Распределение модулей по классам проверьте по программе школы.</p>
        <?php elseif ($schoolSubject === 'muzyka'): ?>
            <p>Результаты даны по модулям для всей ступени. Для выбранного класса показаны модули из тематического планирования.</p>
        <?php elseif (in_array($schoolProgram['id'],['ooo-es-base','ooo-zh-base'],true)): ?>
            <p>Для переходного периода в 6–9 классах приведены выдержки из редакции ФОП от 10.11.2025. <a href="<?= SCHOOL_ROOT ?>izmeneniya/?stage=ooo#now">Сроки перехода для иностранных языков</a>.</p>
        <?php endif; ?>
        <?php if ($schoolLesson): ?><a href="#files" class="fg-link">Скачать материалы к уроку ↓</a><?php endif; ?>
    <?php endif; ?>
    <a class="fg-link" href="<?= SCHOOL_ROOT . $schoolStage ?>/fop/#subjects">Все предметы ступени <?= fgosIcon('arrow') ?></a>
</section>
<?php if (!$schoolProgram) return;
$records = schoolRecords($schoolProgram['id']);
foreach (['content'=>'Содержание обучения', 'result'=>'Планируемые результаты'] as $kind=>$heading):
    $rows = array_filter($records,static fn($r)=>$r['kind'] === $kind && in_array($r['grade'],[0,$schoolGrade],true));
    $example = schoolExcerpt($rows, $schoolLesson['keywords'] ?? []);
    $groups = [];
    foreach ($rows as $row) {
        if ($row !== $example) $groups[$row['point']][] = $row;
    }
?>
<section id="<?= $kind ?>">
    <h2><?= $heading ?> · <?= $schoolGrade ?> класс</h2>
    <?php if ($example): ?>
        <p class="school-cite"><?= fgosEscape($example['point']) ?> · <?= schoolSourceLink($schoolProgram,$example) ?></p>
        <blockquote><?= fgosEscape($example['text']) ?></blockquote>
        <?php foreach ($groups as $point=>$group): ?>
            <details class="school-more">
                <summary><?= count($groups) === 1 && $point === $example['point'] ? 'Другие выдержки из программы' : fgosEscape($point) ?> (<?= count($group) ?>)</summary>
                <?php foreach ($group as $row): ?>
                    <p><?= schoolSourceLink($schoolProgram,$row) ?><br><?= fgosEscape($row['text']) ?></p>
                <?php endforeach; ?>
            </details>
        <?php endforeach; ?>
    <?php else: ?>
        <p>Откройте раздел «<?= $heading ?>» в <a href="<?= fgosEscape($schoolProgram['url']) ?>">программе предмета</a>. Отдельной выдержки для выбранного класса пока нет.</p>
    <?php endif; ?>
</section>
<?php endforeach; ?>
<?php if ($schoolLesson): $lesson = $schoolLesson; ?>
<section id="lesson">
    <h2><?= fgosEscape($lesson['title']) ?></h2>
    <span class="fg-kicker">Пример урока · <?= $schoolGrade ?> класс<?= $schoolLevel==='advanced' ? ' · углублённый уровень' : '' ?></span>
    <h3>Чему научится ученик</h3><p><?= fgosEscape($lesson['goal']) ?></p>
    <p><b>Какое УУД отрабатываем.</b> <?= fgosEscape($lesson['uud']) ?></p>
    <h3>Что понадобится</h3>
    <p><?= fgosEscape($lesson['materials']) ?></p>
    <h3>С чего начать</h3>
    <aside><?= fgosEscape($lesson['start']) ?></aside>
    <p><?= fgosEscape($lesson['demo']) ?></p>
    <?php foreach (['practice'=>'Задания для класса','check'=>'Самостоятельная работа'] as $kind=>$title): ?>
        <h3><?= $title ?></h3>
        <ol>
            <?php foreach ($lesson[$kind] as [$task,$answer]): ?>
                <li><?= fgosEscape($task) ?><details class="school-answer"><summary>Как проверить</summary><p><?= fgosEscape($answer) ?></p></details></li>
            <?php endforeach; ?>
        </ol>
    <?php endforeach; ?>
    <aside><b>Если ученик застрял</b><p><?= fgosEscape($lesson['support']) ?></p></aside>
    <h3>Для тех, кто справился раньше</h3>
    <p><?= fgosEscape($lesson['extra']) ?></p>
    <a class="fg-link" href="<?= fgosEscape(schoolLessonUrl($lesson)) ?>">Ссылка на этот урок</a>
</section>
<section id="files">
    <h2>Материалы к уроку в Word</h2>
    <p>Все файлы можно редактировать и скачать бесплатно без входа. Ученикам распечатайте первую страницу проверочной. На второй — ответы и критерии для учителя.</p>
    <?php schoolDownloads($lesson['id']); ?>
    <a class="fg-link" href="<?= SCHOOL_ROOT ?>komplekty/?grade=<?= $schoolGrade ?>#library">Другие уроки для <?= $schoolGrade ?> класса <?= fgosIcon('arrow') ?></a>
</section>
<?php endif; ?>
<section id="tools">
    <h2><?= $schoolLesson ? 'Ещё одна идея для занятия' : 'Задание для класса' ?></h2>
    <span class="fg-kicker">Пример для ступени · <?= SCHOOL_STAGES[$schoolStage][1] ?></span>
    <p><?= fgosEscape($guide['lead']) ?></p>
    <aside><?= fgosEscape($guide['note']['task']) ?></aside>
    <h3>Как проверить ответ</h3>
    <p><?= fgosEscape($guide['note']['check']) ?></p>
    <a class="fg-link" href="<?= SCHOOL_ROOT ?>ocenivanie/?stage=<?= $schoolStage ?>">Как подобрать критерии <?= fgosIcon('arrow') ?></a>
</section>
