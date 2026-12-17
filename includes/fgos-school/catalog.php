<?php
declare(strict_types=1);

const SCHOOL_ROOT = '/fgos/shkola/';
const SCHOOL_SOURCES = __DIR__ . '/../../editorial/source-library/school/';
const SCHOOL_FILES = '/assets/docs/fgos-shkola/';
const SCHOOL_YEAR = '2026/27';
const SCHOOL_UPDATED = '2026-12-17';
const SCHOOL_STAGES = [
    'noo' => ['Начальная школа', '1–4 классы', 'НОО', 1, 4],
    'ooo' => ['Основная школа', '5–9 классы', 'ООО', 5, 9],
    'soo' => ['Старшая школа', '10–11 классы', 'СОО', 10, 11],
];
const SCHOOL_LEVELS = ['base'=>'Базовый', 'advanced'=>'Углублённый'];
const SCHOOL_DOWNLOADS = ['plan.docx'=>'План урока', 'list.docx'=>'Рабочий лист', 'proverka.docx'=>'Проверочная с ответами', 'komplekt.zip'=>'Весь комплект'];
const SCHOOL_TRANSITION = 'https://www.garant.ru/products/ipo/prime/doc/415183067/';
const SCHOOL_CHANGES = 'https://edsoo.ru/normativnye-dokumenty-_/';

function schoolStage(int $grade): string
{
    if ($grade < 1 || $grade > 11) return '';
    return $grade <= 4 ? 'noo' : ($grade <= 9 ? 'ooo' : 'soo');
}

function schoolPrograms(): array
{
    static $programs;
    return $programs ??= array_column(json_decode(file_get_contents(SCHOOL_SOURCES . 'programs.json'), true, 16, JSON_THROW_ON_ERROR), null, 'id');
}

function schoolStandards(): array
{
    static $docs;
    return $docs ??= array_column(json_decode(file_get_contents(SCHOOL_SOURCES . 'standards.json'), true, 16, JSON_THROW_ON_ERROR), null, 'id');
}

/** Только идентификаторы из локального реестра, независимо от параметров запроса. */
function schoolRecords(string $id): array
{
    if (isset(schoolPrograms()[$id])) $folder = 'subjects';
    elseif (isset(schoolStandards()[$id])) $folder = 'standards';
    else return [];
    $path = SCHOOL_SOURCES . "$folder/$id.json";
    if (!is_readable($path)) return [];
    return json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
}

function schoolProgram(int $grade, string $subject, string $level): ?array
{
    foreach (schoolPrograms() as $item) {
        if ($item['subject'] === $subject && $item['level'] === $level && in_array($grade, $item['grades'], true)) return $item;
    }
    return null;
}

function schoolSubjectPath(array $program): string
{
    return SCHOOL_ROOT . $program['stage'] . '/fop/' . $program['subject'] . '/';
}

function schoolSubjectUrl(array $program, int $grade): string
{
    return schoolSubjectPath($program) . '?grade=' . $grade . '&level=' . $program['level'];
}

function schoolLessonKey(int $grade, string $subject, string $level): string
{
    return sprintf('%02d-%s-%s', $grade, $subject, $level);
}

function schoolLessons(): array
{
    static $lessons;
    if (isset($lessons)) return $lessons;
    $lessons = [];
    foreach (glob(__DIR__ . '/lessons/*.php') as $file) {
        foreach (require $file as $lesson) {
            $id = schoolLessonKey($lesson['grade'], $lesson['subject'], $lesson['level']);
            if (isset($lessons[$id])) throw new LogicException("Повтор темы $id");
            $lessons[$id] = ['id'=>$id] + $lesson;
        }
    }
    ksort($lessons);
    return $lessons;
}

function schoolLessonUrl(array $lesson): string
{
    return schoolSubjectUrl(schoolProgram($lesson['grade'], $lesson['subject'], $lesson['level']), $lesson['grade']) . '#lesson';
}

/** Выдержки факультативны. Отсутствие текста не должно скрывать ссылку на документ. */
function schoolExcerpt(array $rows, array $keywords): ?array
{
    $best = null;
    $max = -1;
    foreach ($rows as $row) {
        $text = mb_strtolower($row['text']);
        $score = 0;
        foreach ($keywords as $word) {
            $stem = mb_substr(mb_strtolower($word),0,5);
            if (str_contains($text,$stem)) $score += 5 + min(3,mb_substr_count($text,$stem));
        }
        if ($score > $max) {
            $best = $row;
            $max = $score;
        }
    }
    return $best;
}

function schoolGuidePages(): array
{
    $pages = [];
    $add = static function(string $suffix, string $view, string $label, string $h1, string $lead, string $prompt, array $more = []) use (&$pages): void {
        $pages[SCHOOL_ROOT . $suffix] = $more + compact('view','label','h1','lead','prompt') + [
            'file'=>'school', 'title'=>$h1 . ' — ' . SCHOOL_YEAR . ' учебный год', 'description'=>$lead,
            'updated'=>SCHOOL_UPDATED, 'course'=>null,
        ];
    };
    $add('', 'school', 'Школа', 'ФГОС и ФОП для учителя',
        'Выберите класс и предмет. В программе можно посмотреть, чему дети должны научиться к концу года, а в примерах — как это проверить на уроке.',
        'Как в 5 классе проверить, умеют ли дети сравнивать обыкновенные дроби?');
    $add('komplekty/', 'library', 'Комплекты Word', 'Готовые материалы для уроков',
        'В каждом комплекте три файла Word — план урока, рабочий лист и проверочная с ответами. Можно изменить задания под свой класс и сразу распечатать. Скачивание бесплатное, без регистрации.',
        'Что нужно уметь по математике к концу 5 класса?');
    $intro = [
        'noo'=>[
            'Как перейти от устных заданий в детском саду к работе с записью и схемой в первом классе? Посмотрим на примере счёта.',
            'Когда ребёнок учится читать, пересказывать и работать с планом текста? Выберите предмет и класс, чтобы найти нужный раздел программы.',
        ],
        'ooo'=>[
            'Что уже знакомо пятиклассникам и где понадобится помощь предметника? Как меняется курс математики к седьмому классу?',
            'У истории и математики несколько курсов. В карточке предмета можно открыть каждый из них и посмотреть, что изучают в выбранном классе.',
        ],
        'soo'=>[
            'Какие предметы изучать углублённо и как сверить индивидуальный план с программой профиля? Здесь же собраны сроки перехода на новый стандарт.',
            'Сравните базовый и углублённый уровни по одному предмету. Для десятых и одиннадцатых классов программы приведены с учётом переходных сроков.',
        ],
    ];
    foreach (SCHOOL_STAGES as $stage => [$name,$grades,$abbr]) {
        $add("$stage/", 'standard', $name, "ФГОС $abbr. $name, $grades",
            $intro[$stage][0],
            "Какие требования к результатам устанавливает ФГОС $abbr?", compact('stage'));
        $add("$stage/fop/", 'program', "ФОП $abbr", "ФОП $abbr и рабочие программы, $grades",
            $intro[$stage][1],
            "Где в ФОП $abbr описана система оценки?", compact('stage'));
    }
    $notes = require __DIR__ . '/subject-notes.php';
    foreach (schoolPrograms() as $program) {
        ['subject'=>$subject, 'stage'=>$stage, 'name'=>$name] = $program;
        $path = schoolSubjectPath($program);
        if (!isset($pages[$path])) {
            $abbr = SCHOOL_STAGES[$stage][2];
            $note = $notes["$stage-$subject"];
            $description = "$name. ФОП $abbr, " . mb_strtolower(SCHOOL_STAGES[$stage][0]) . ". Выдержки из программы, планируемые результаты и задание с разбором ответа.";
            $add("$stage/fop/$subject/", 'subject', $name, "$name. Рабочая программа $abbr", $note['lead'],
                'Что к концу года ученик сможет делать самостоятельно? Какие результаты можно проверить на уроке?', compact('stage','subject','note','description'));
        }
        $pages[$path]['programs'][] = $program['id'];
    }
    foreach (SCHOOL_METHODS as $slug => [$name,$title,$lead,$prompt]) {
        $add("$slug/", 'method', $name, $title, $lead, $prompt, ['method'=>$slug]);
    }
    return $pages;
}

const SCHOOL_METHODS = [
    'rezultaty' => ['Планируемые результаты','Как сформулировать результат урока','«Периметр прямоугольника» — тема урока. А что именно ученик сможет сделать к концу занятия? Посмотрим на примерах для трёх ступеней школы.','Чем предметные результаты отличаются от метапредметных?'],
    'uud' => ['Универсальные учебные действия','Как заметить УУД на уроке','Ученик выслушал соседа, нашёл ошибку в своём решении и объяснил, что исправил. Какие учебные действия здесь видны?','Какие регулятивные действия формируются на уроке?'],
    'ocenivanie' => ['Оценивание','Как проверить результат урока','Ответ верный, но ход решения непонятен. Как выяснить, что ученик понял, и какую подсказку дать вместо «подумай ещё»?','Для чего нужна текущая оценка?'],
    'rabochaya-programma' => ['Рабочая программа и КТП','Как составить календарно-тематический план','Как перенести тему из программы в КТП, отвести на неё время и записать способ проверки. Для каждой ступени есть пример строки плана.','Что входит в рабочую программу учебного предмета?'],
    'vospitanie' => ['Классное руководство','Воспитательная работа и внеурочная деятельность','Что поручить ребятам до встречи, как распределить роли и о чём поговорить с классом после неё.','Как связаны программа воспитания и календарный план?'],
    'izmeneniya' => ['Изменения по классам','Что изменилось в школе в 2026/27 учебном году','Какие программы открывать в этом году и когда переходить на новые. Выберите ступень, чтобы увидеть сроки и разъяснения по предметам.','Где в ФОП найти учебный план?'],
    'zavuch' => ['Для завуча','Как проверить образовательную программу школы','Проследите, как одна тема проходит от учебного плана до задания в тетради. В листе проверки можно отметить расхождения и записать, кто их исправит.','Из каких разделов состоит основная образовательная программа?'],
];

function schoolQuery(string $name, string $default = ''): string
{
    return is_string($_GET[$name] ?? null) ? $_GET[$name] : $default;
}

function schoolCourseSlug(array $guide, string $stage): string
{
    return match ($guide['method'] ?? '') {
        'zavuch'=>'protsess-realizatsii-fgos-v-sovremennoy-obrazovatelnoy-organizatsii-deyatelnost-rukovoditelya',
        'vospitanie'=>'deyatelnost-klassnogo-rukovoditelya-v-oblasti-vospitaniya-obuchayuschihsya-v-sootvetstvii-s-fgos',
        'rezultaty','uud'=>'formirovanie-lichnostnyh-i-metapredmetnyh-rezultatov-u-obuchayuschihsya-v-sootvetstvii-s-trebovaniyami-obnovlennogo-fgos',
        default=>$stage === 'noo' ? 'organizatsiya-obrazovatelnogo-protsessa-v-sootvetstvii-s-obnovlennym-fgos-noo' :
            'razvitie-professionalnoy-kompetentnosti-uchitelya-po-formirovaniyu-funktsionalnoy-gramotnosti-obuchayuschihsya',
    };
}
