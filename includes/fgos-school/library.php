<?php
$librarySubjects = [];
foreach (schoolLessons() as $item) {
    $source = schoolProgram($item['grade'],$item['subject'],$item['level']);
    $librarySubjects[$item['subject']] = $source['name'];
}
asort($librarySubjects);
$filters = ['grade'=>[''=>'Все классы'] + array_combine(range(1,11),array_map(fn($g)=>"$g класс",range(1,11))),
    'subject'=>[''=>'Все предметы'] + $librarySubjects, 'level'=>[''=>'Любой уровень'] + SCHOOL_LEVELS];
$selection = [];
foreach ($filters as $field=>$options) {
    $selection[$field] = isset($options[schoolQuery($field)]) ? schoolQuery($field) : '';
}
$items = array_filter(schoolLessons(),static function(array $item) use ($selection): bool {
    foreach ($selection as $key=>$value) {
        if ($value !== '' && (string)$item[$key] !== $value) return false;
    }
    return true;
});
?>
<section class="school-library" id="library">
    <form method="get" action="<?= $guidePath ?>#library" class="school-controls">
        <?php foreach (['grade'=>'Класс','subject'=>'Предмет','level'=>'Уровень изучения'] as $field=>$label): ?>
            <label><?= $label ?><select name="<?= $field ?>">
            <?php foreach ($filters[$field] as $value=>$name): ?>
                <option value="<?= fgosEscape((string)$value) ?>" <?= $selection[$field] === (string)$value ? 'selected' : '' ?>><?= fgosEscape($name) ?></option>
            <?php endforeach; ?>
            </select></label>
        <?php endforeach; ?>
        <button class="fg-button">Подобрать</button>
        <a class="fg-link" href="<?= $guidePath ?>#library">Сбросить</a>
    </form>
    <div class="school-summary">
        <h2>Комплекты · <?= count($items) ?></h2>
    </div>
    <?php if (!$items): ?>
        <p>Для этого сочетания пока нет готового урока. <a href="<?= $guidePath ?>#library">Показать все темы</a> или <a href="<?= SCHOOL_ROOT ?>">найти программу своего предмета</a>.</p>
    <?php endif; ?>
    <?php foreach ($items as $item): ?>
        <article class="school-kit" id="kit-<?= $item['id'] ?>">
            <div>
                <span class="fg-kicker"><?= $item['grade'] ?> класс · <?= fgosEscape($librarySubjects[$item['subject']]) ?><?= $item['level']==='advanced' ? ' · углублённый' : '' ?></span>
                <h3><a href="<?= fgosEscape(schoolLessonUrl($item)) ?>"><?= fgosEscape($item['title']) ?> <?= fgosIcon('arrow') ?></a></h3>
                <p><?= fgosEscape($item['goal']) ?></p>
            </div>
            <?php schoolDownloads($item['id']); ?>
        </article>
    <?php endforeach; ?>
</section>
