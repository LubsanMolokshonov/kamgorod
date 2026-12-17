<?php
declare(strict_types=1);

// Выбор в браузере всегда проверяется по тому же каталогу, из которого сделана форма.
$schoolView = $guide['view'];
$schoolStage = $guide['stage'] ?? '';
if ($schoolView === 'method') {
    $schoolStage = isset(SCHOOL_STAGES[schoolQuery('stage')]) ? schoolQuery('stage') : 'noo';
}
$schoolGrade = (int)schoolQuery('grade');
$schoolLevel = schoolQuery('level', 'base');
$schoolSubject = $guide['subject'] ?? schoolQuery('subject');
$schoolProgram = null;
$schoolNotice = '';
if ($schoolView === 'subject') {
    $variants = array_intersect_key(schoolPrograms(), array_flip($guide['programs']));
    uasort($variants, static fn($a,$b)=>[min($a['grades']),$a['level'] !== 'base'] <=> [min($b['grades']),$b['level'] !== 'base']);
    $first = reset($variants);
    if (!isset($_GET['grade'])) $schoolGrade = min($first['grades']);
    if (!isset($_GET['level'])) $schoolLevel = schoolProgram($schoolGrade, $schoolSubject, 'base') ? 'base' : 'advanced';
    $schoolProgram = schoolProgram($schoolGrade, $schoolSubject, $schoolLevel);
    if (!$schoolProgram || !isset($variants[$schoolProgram['id']]) || (isset($_GET['grade']) && (string)$schoolGrade !== schoolQuery('grade'))
        || (isset($_GET['level']) && $schoolLevel !== schoolQuery('level'))) {
        $schoolNotice = 'Это сочетание класса и уровня недоступно. Выберите вариант из списка.';
        $schoolProgram = null;
        $schoolGrade = 0;
    }
    $schoolLesson = $schoolProgram ? (schoolLessons()[schoolLessonKey($schoolGrade,$schoolSubject,$schoolLevel)] ?? null) : null;
} elseif (in_array($schoolView, ['school','standard','program'], true)) {
    if (isset($_GET['subject'])) {
        $selection = schoolProgram($schoolGrade, $schoolSubject, $schoolLevel);
        if ($selection && (!$schoolStage || $selection['stage'] === $schoolStage) && (string)$schoolGrade === schoolQuery('grade')
            && (schoolQuery('kits') !== '1' || isset(schoolLessons()[schoolLessonKey($schoolGrade,$schoolSubject,$schoolLevel)]))) {
            header('Location: ' . schoolSubjectUrl($selection, $schoolGrade), true, 302);
            exit;
        }
        $schoolNotice = 'Для этого класса выберите другой предмет или уровень. Список доступных программ приведён ниже.';
    }
    $schoolGrade = 0;
} else {
    $schoolGrade = 0;
}
$schoolDocs = array_filter(schoolStandards(), static fn($d) => (!$schoolStage || $d['stage'] === $schoolStage)
    && ($d['id'] !== 'fgos-soo-414' || ($guide['method'] ?? '') === 'izmeneniya'));
if ($schoolProgram) {
    $schoolDocs[] = ['name'=>isset($schoolProgram['section']) ? 'ФОП, раздел ' . $schoolProgram['section'] : 'Федеральная рабочая программа',
        'order'=>$schoolProgram['name'] . ', ' . $schoolProgram['edition'], 'url'=>$schoolProgram['url']];
}
if (($guide['method'] ?? '') === 'izmeneniya') {
    $guide['sources'] = ['Нормативные документы и поправки на ЕДСОО'=>SCHOOL_CHANGES,
        'Письмо Минпросвещения о переходе на новый стандарт СОО'=>SCHOOL_TRANSITION];
}
$guide['course'] = schoolCourseSlug($guide, $schoolStage);
$schoolContext = ['stage'=>$schoolStage, 'grade'=>$schoolGrade ?: '', 'level'=>$schoolProgram['level'] ?? '',
    'subject'=>$schoolProgram['subject'] ?? '', 'year'=>SCHOOL_YEAR];
