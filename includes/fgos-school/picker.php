<?php
$subjects = $choices = [];
foreach (schoolPrograms() as $item) {
    if ($schoolStage && $schoolStage !== $item['stage']) continue;
    $subjects[$item['subject']] = $item['name'];
    foreach ($item['grades'] as $g) {
        $hasLesson = isset(schoolLessons()[schoolLessonKey($g,$item['subject'],$item['level'])]);
        $choices[$g][$item['subject']][$item['level']] = $hasLesson ? schoolSubjectUrl($item,$g) . '#lesson' : '';
    }
}
asort($subjects);
$initialGrade = SCHOOL_STAGES[$schoolStage][3] ?? 5;
?>
<form class="school-picker" action="<?= $guidePath ?>" method="get" data-choices="<?= fgosEscape(json_encode($choices)) ?>">
    <fieldset>
        <legend>Класс</legend>
        <div class="school-grades">
        <?php foreach (SCHOOL_STAGES as $key => [, , $abbr, $from, $to]):
            if ($schoolStage && $key !== $schoolStage) continue; ?>
            <span>
            <?php foreach (range($from,$to) as $g): ?>
                <label><input type="radio" name="grade" value="<?= $g ?>" aria-label="<?= $g ?> класс" <?= $initialGrade === $g ? 'checked' : '' ?>><b><?= $g ?></b></label>
            <?php endforeach; ?>
            </span>
        <?php endforeach; ?>
        </div>
    </fieldset>
    <div class="school-controls">
        <label>Предмет
            <select name="subject" required>
                <?php foreach ($subjects as $slug=>$name): ?>
                    <option value="<?= fgosEscape($slug) ?>" <?= $slug === 'matematika' ? 'selected' : '' ?>><?= fgosEscape($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Уровень изучения
            <select name="level"><option value="base">Базовый</option><option value="advanced">Углублённый</option></select>
        </label>
        <button class="fg-button" type="submit">Открыть программу <?= fgosIcon('arrow') ?></button>
    </div>
    <label class="school-only"><input type="checkbox" name="kits" value="1"> Только с комплектом Word</label>
    <span class="school-availability" role="status">
        <a class="fg-link" hidden>Сразу к уроку и комплекту Word <?= fgosIcon('arrow') ?></a>
        <span hidden>Есть программа и результаты</span>
    </span>
    <?php if ($schoolNotice): ?><p role="alert"><?= fgosEscape($schoolNotice) ?></p><?php endif; ?>
    <noscript><p>Если не уверены в уровне изучения, откройте список предметов в ФОП для своей ступени.</p></noscript>
</form>
