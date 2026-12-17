<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/FgosAssistant.php';

// Настоящие индексы, счётчики вместо квоты и синтетический ответ вместо внешней модели.
function checkSchoolSearch(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

$assistant = new FgosAssistant();
$pages = fgosGuidePages();
$paths = array_keys($pages);
$reservations = $calls = 0;
$prompt = null;
$substitutions = [];
$reserve = static function () use (&$reservations): array {
    $reservations++;
    return ['allowed'=>true, 'remaining'=>2];
};
$chat = static function (array $messages) use (&$calls, &$prompt, &$substitutions): string {
    $calls++;
    $prompt = json_decode($messages[1]['content'],true,16,JSON_THROW_ON_ERROR);
    $claim = $substitutions + ['id'=>$prompt['sources'][0]['id'], 'part'=>1,
        'explanation'=>'Программа школы включает три раздела.'];
    return json_encode(['claims'=>[$claim], 'example'=>'Сопоставьте оглавление программы с перечнем разделов.'],JSON_THROW_ON_ERROR);
};
$ask = static fn(string $question, array $fields = []) => $assistant->respond(
    $fields + ['mode'=>'ask', 'question'=>$question],$paths,$reserve,$chat
);

// Для каждого класса каждого предмета проверяем подсказку со страницы и связанный с ней первоисточник.
$count = 0;
foreach (schoolPrograms() as $program) {
    $path = schoolSubjectPath($program);
    $rows = schoolRecords($program['id']);
    foreach ($program['grades'] as $grade) {
        $fields = ['mode'=>'search', 'page'=>$path, 'grade'=>(string)$grade, 'level'=>$program['level'],
            'stage'=>$program['stage'], 'subject'=>$program['subject'], 'year'=>SCHOOL_YEAR];
        $reply = $ask($pages[$path]['prompt'],$fields);
        $label = $program['id'] . ' ' . $grade;
        checkSchoolSearch($reply['mode']==='search' && ($reply['sources'][0]['doc'] ?? '')===$program['id'], $label);
        foreach ($reply['sources'] as $source) {
            if (in_array($source['doc'],['fgos-'.$program['stage'],'fop-'.$program['stage']],true)) continue;
            $row = $rows[explode(':',$source['id'])[1]];
            checkSchoolSearch($source['doc']===$program['id'] && in_array($row['grade'],[0,$grade],true)
                && $source['text']===$row['text'] && $source['url']===$program['url'].'#page='.$row['page'], $label);
        }
        $count++;
    }
}

foreach ([
    ['Как оценивают русский язык во 2 кл.?','noo-russkiy-yazyk-base'],
    ['Результаты по английскому языку в 5-м классе','ooo-en-base-5'],
    ['Результаты по английскому языку в 7 классе','ooo-en-base'],
    ['Результаты по второму иностранному языку в 7 классе, английский','ooo-en2-base'],
    ['Орфография, результаты по английскому как второму в 7 классе','ooo-en2-base'],
    ['Результаты по английскому в 7 классе','ooo-en2-base',['page'=>SCHOOL_ROOT.'ooo/fop/en2/']],
    ['Результаты по математике, 7 класс, углублённый уровень','ooo-matematika-advanced'],
    ['ФГОС НОО, п. 29, 3 класс','fgos-noo'],
    ['Система оценки в 10 классе в 2026–2027 учебном году','fop-soo'],
    ['ФГОС ДО, п. 3.2.3','fgos'],
] as $case) {
    [$q,$doc] = $case;
    $reply = $ask($q,['mode'=>'search'] + ($case[2] ?? []));
    checkSchoolSearch(($reply['sources'][0]['doc'] ?? '')===$doc, $q . ' → ' . $doc);
}
foreach ([
    ['Результаты по геометрии в 8 классе','Геометрия'],
    ['Что изучают по алгебре в 11 классе?','Алгебра и начала анализа'],
    ['Результаты по вероятности и статистике в 9 классе','Вероятность и статистика'],
] as [$q,$course]) {
    $reply = $ask($q,['mode'=>'search']);
    checkSchoolSearch(str_starts_with($reply['sources'][0]['point'] ?? '',$course),$q);
    checkSchoolSearch(isset($reply['link'])===str_starts_with($course,'Алгебра'),"Комплект для курса $course");
    foreach ($reply['sources'] as $source) {
        if (str_contains($source['doc'],'matematika')) checkSchoolSearch(str_starts_with($source['point'],$course),$q);
    }
}

$history = $ask('Содержание курса истории нашего края в 7 классе',['mode'=>'search']);
checkSchoolSearch(str_starts_with($history['sources'][0]['point'] ?? '','История нашего края') && !isset($history['link']), 'Отдельный курс истории');
$language = $ask('Результаты по родному русскому языку в 4 классе');
checkSchoolSearch(($language['link'] ?? '')===SCHOOL_ROOT.'noo/fop/#languages' && !$language['sources'], 'Уточнить программу родного языка');
foreach ([
    ['Результаты по русскому языку'], ['Оценивание',['page'=>SCHOOL_ROOT]],
    ['Программа по истории нашего края в 9 классе'],
    ['Математика, 4–5 классы'], ['Результаты в 5-м и 10-м классах'], ['Учебный план 5–9-х кл.'],
    ['Оценивание в 12 классе',['stage'=>'ooo']], ['Оценивание в 5 классе',['stage'=>'noo']],
    ['ФГОС СОО и ФГОС ООО, п. 6'], ['ФГОС ДО в 5 классе'], ['ФГОС ООО, п. 4',['area'=>'20']],
    ['Результаты по физике и алгебре в 8 классе'], ['Результаты по математике в 8 классе на базовом и углублённом уровнях'],
    ['Результаты по английскому как первому иностранному в 7 классе',['page'=>SCHOOL_ROOT.'ooo/fop/en2/']],
    ['Результаты по английскому как первому и второму иностранному в 7 классе'],
    ['Результаты по углублённой математике в 4 классе'], ['ФГОС ООО, п. 99999'],
    ['Как оценивают в 10 классе в 2027-2028 году?'], ['ФГОС СОО, планируемые результаты в 2025/26'],
    ['Подробнее про планируемые результаты',['previous'=>'ФГОС СОО №414']],
    ['Как приготовить борщ?',['page'=>SCHOOL_ROOT.'ooo/fop/matematika/', 'grade'=>'7']],
] as $case) {
    $reply = $ask($case[0],$case[1] ?? []);
    checkSchoolSearch($reply['mode']==='search' && !$reply['sources'] && $reply['message']!=='',$case[0]);
}
foreach (['stage'=>'bad','year'=>'2028/29','grade'=>'12','level'=>'bad','subject'=>'../','source_ids'=>'../'] as $name=>$value) {
    checkSchoolSearch(!$ask('ФГОС НОО, п. 29',[$name=>$value])['success'],'Отклонить поле ' . $name);
}
checkSchoolSearch(!$reservations && !$calls, 'Поиск, ошибки и уточнения не расходуют квоту');

$question = 'ФГОС НОО, п. 29';
$search = $ask($question,['mode'=>'search']);
$original = $search['sources'][0];
$reply = $ask($question);
checkSchoolSearch($reply['mode']==='answer' && $reply['remaining']===2 && $calls===1 && $reservations===1
    && $reply['sources'][0]['url']===$original['url'] && $reply['sources'][0]['text']===$original['text']
    && $prompt['school']['stage']==='НОО' && $prompt['school']['year']===SCHOOL_YEAR, 'Цитата и редакция');
$context = ['previous'=>$question,'source_ids'=>$original['id']];
foreach (['Ученик должен решить задание.', 'Текст [1]', 'https://example.invalid'] as $badExample) {
    $result = $assistant->respond(['mode'=>'ask','question'=>$question],$paths,
        static fn()=>['allowed'=>true,'remaining'=>1],static fn()=>json_encode([
            'claims'=>[['id'=>$original['id'],'part'=>1,'explanation'=>'В программе три раздела.']],
            'example'=>$badExample]));
    checkSchoolSearch($result['mode']==='answer' && $result['example']==='' && $result['sources'][0]['text']===$original['text'],
        'Убрать неподходящий пример и сохранить проверенный тезис');
}
$reply = $ask('Объясни проще',$context);
checkSchoolSearch($prompt['previous_question']===$question && $reply['sources'][0]['id']===$original['id'], 'Сохранить пункт в уточнении');
$reply = $ask('ФГОС ООО, п. 4',$context);
checkSchoolSearch($prompt['previous_question']==='' && $reply['sources'][0]['doc']==='fgos-ooo', 'Сбросить контекст при новой теме');
$reply = $ask('Приведи пример',['previous'=>'Результаты по геометрии в 8 классе на углублённом уровне']);
checkSchoolSearch($prompt['school']['course']==='Геометрия' && $prompt['school']['grade']===8
    && $prompt['school']['level']==='Углублённый' && $reply['sources'][0]['doc']==='ooo-matematika-advanced',
    'Уточнение сохраняет курс, класс и уровень');
foreach ([['id'=>'fop:1'],['id'=>'fgos-ooo:8'],['part'=>0],['part'=>'1'],['part'=>99],['quote'=>'Собственная цитата.']] as $substitutions) {
    $reply = $ask($question);
    checkSchoolSearch($reply['mode']==='search' && !$reply['answer'] && $reply['sources']===$search['sources'], 'Подмена цитаты');
}
$limit = $assistant->respond(['mode'=>'ask','question'=>$question],$paths,
    static fn()=>['allowed'=>false,'remaining'=>0,'message'=>'Лимит','login'=>true], $chat);
checkSchoolSearch($limit['mode']==='limit' && $limit['login'] && $limit['sources'] && $calls===$reservations, 'Лимит без вызова модели');
echo "OK. Программ по классам и уровням — $count. Контекст, цитаты и квота проверены.\n";
