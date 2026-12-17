<?php
declare(strict_types=1);
require_once __DIR__ . '/fgos-school/catalog.php';

/** Даты меняются только после содержательной редакции или сверки с источниками. */
const FGOS_GUIDE_CHECKED = '2026-12-14';
const FGOS_GUIDE_EDITOR = 'Редакция ФГОС-практикума';
const FGOS_GUIDE_DOCS = [
    'fgos' => [
        'name' => 'ФГОС ДО',
        'order' => 'Приказ Минобрнауки России от 17.10.2013 № 1155 в редакции от 08.11.2022',
        'url' => 'https://fgosreestr.edsoo.ru/federal-standard/28',
        'path' => '/fgos/do/',
    ],
    'fop' => [
        'name' => 'ФОП ДО',
        'order' => 'Приказ Минпросвещения России от 25.11.2022 № 1028',
        'url' => 'https://publication.pravo.gov.ru/document/0001202212280044',
        'backup' => 'https://minjust.consultant.ru/special/documents/document/34113',
        'path' => '/fgos/fop-do/',
    ],
];
const FGOS_GUIDE_AGES = [1 => '2 месяца – 1 год', '1–2 года', '2–3 года', '3–4 года', '4–5 лет', '5–6 лет', '6–7 лет'];
const FGOS_GUIDE_AREAS = [
    18 => 'Социально-коммуникативное развитие', 19 => 'Познавательное развитие',
    20 => 'Речевое развитие', 21 => 'Художественно-эстетическое развитие', 22 => 'Физическое развитие',
];

const FGOS_CAREER_PERMIT = 'https://eduregion.ru/upload/razreshenie-skolkovo.pdf#page=8';
// Ссылки для проверки требований к работе. В индекс поиска по ФГОС и ФОП они не входят.
const FGOS_CAREER_SOURCES = [
    'Разрешение № 068, приложение № 3, п. 164. Переподготовка воспитателя, 620 часов' => FGOS_CAREER_PERMIT,
    'Закон об образовании, ст. 46. Допуск к педагогической работе' => 'https://www.consultant.ru/document/cons_doc_LAW_140174/c27004d0a000ba933a6f8defbeb15a2255b9cf24/',
    'Закон об образовании, ст. 47, ч. 5.2. Где можно проходить обучение' => 'https://www.consultant.ru/document/cons_doc_LAW_140174/72466f2c8cc0866b7dab921ae53b3ff96887e713/',
    'Закон об образовании, ст. 76. Приём на программы ДПО и выдача диплома' => 'https://www.consultant.ru/document/cons_doc_LAW_140174/18ecc06c654c0f2e1ffdf7fa3f8c1ef137f01615/',
    'Профстандарт «Педагог», приказ № 544н, п. 3.1. Образование воспитателя' => 'https://www.consultant.ru/document/cons_doc_LAW_155553/03a00332ec65f4d97cf36b7c0e8c108e0043e101/',
    'Квалификационный справочник, приказ № 761н. Воспитатель' => 'https://www.consultant.ru/document/cons_doc_LAW_105703/107320ea9c73dfaf2d091f1f4336be07e0df0487/',
    'Квалификационный справочник, приказ № 761н. Младший воспитатель' => 'https://www.consultant.ru/document/cons_doc_LAW_105703/203fc833808e46453e4616eb3563c5a87e0a5fce/',
    'Трудовой кодекс, ст. 65. Документы для заключения договора' => 'https://www.consultant.ru/document/cons_doc_LAW_34683/b618fae23b33471d3e7e3e373dd93fcced4356b8/',
    'Трудовой кодекс, ст. 331. Ограничения для педагогов' => 'https://www.consultant.ru/document/cons_doc_LAW_34683/71403b31593586529b94890913ae9136519d915d/',
    'Трудовой кодекс, ст. 220. Медицинские осмотры' => 'https://www.consultant.ru/document/cons_doc_LAW_34683/5e0181357c17e32b2f7eddb8c02e84b3a604d050/',
    'Приказ Минздрава № 342н, приложение 2, пп. 8 и 9. Психиатрическое освидетельствование' => 'https://www.consultant.ru/document/cons_doc_LAW_417970/bc2fd5352ad24f1e9629e1ef6d7a1041211155cf/',
    'Приказ Минздрава № 342н, приложение 1, пп. 4 и 5. Направление и повторное освидетельствование' => 'https://www.consultant.ru/document/cons_doc_LAW_417970/1b52d32c68d8cacdd3431014e1e05900aef260be/',
    'Приказ Минздрава № 90н, приложение 2. Личная медицинская книжка' => 'https://www.consultant.ru/document/cons_doc_LAW_410151/6c5600cdb9f3a2034c0c34bc03976c0012b125e1/',
];

function fgosGuidePages(): array
{
    static $pages = [
        '/fgos/' => [
            'file' => 'home', 'label' => 'ФГОС и ФОП', 'updated' => SCHOOL_UPDATED,
            'title' => 'ФГОС и ФОП для детского сада и школы — программы и материалы',
            'h1' => 'ФГОС и ФОП для педагогов',
            'lead' => 'Выберите ступень образования. Найдите требование, подберите занятие для группы или скачайте материалы к уроку.',
            'description' => 'Справочник для воспитателей и учителей 1–11 классов. ФГОС, федеральные программы, поиск по документам, примеры занятий и редактируемые материалы Word.',
            'prompt' => 'Чем ФГОС ДО отличается от ФОП ДО?',
            'course' => 2,
        ],
        '/fgos/do/' => [
            'file' => 'standard', 'label' => 'ФГОС ДО', 'updated' => '2026-12-14',
            'title' => 'ФГОС ДО — требования к дошкольному образованию по приказу № 1155',
            'h1' => 'ФГОС дошкольного образования',
            'lead' => 'Что должно быть в программе детского сада, какие условия нужны детям и как понимать целевые ориентиры. Разбираем четыре раздела стандарта.',
            'description' => 'ФГОС ДО по приказу № 1155 в редакции от 8 ноября 2022 года. Требования к программе детского сада, условиям и результатам с примерами для воспитателя.',
            'prompt' => 'К чему относится соотношение 60 и 40 процентов?',
            'course' => 2,
        ],
        '/fgos/fop-do/' => [
            'file' => 'program', 'label' => 'ФОП ДО', 'updated' => '2026-12-14',
            'title' => 'ФОП ДО по возрастам и образовательным областям — приказ № 1028',
            'h1' => 'ФОП ДО по возрастам и областям развития',
            'lead' => 'Выберите возраст детей и направление развития. Для каждой группы мы разобрали одну задачу из программы и придумали, как попробовать её в игре.',
            'description' => 'Как работать с ФОП ДО по приказу № 1028. Навигатор по пяти образовательным областям для детей от двух месяцев до семи лет, задачи и примеры занятий.',
            'prompt' => 'Как поддержать инициативу ребёнка в игре?',
            'course' => 25,
        ],
        '/fgos/kak-stat-vospitatelem/' => [
            'file' => 'career', 'label' => 'Как стать воспитателем', 'updated' => '2026-12-14',
            'title' => 'Как стать воспитателем детского сада — образование и переподготовка',
            'h1' => 'Как стать воспитателем детского сада',
            'lead' => 'Найдите в дипломе специальность и квалификацию. Сравните их с требованиями к вакансии, прежде чем выбирать курс.',
            'description' => 'Какое образование нужно воспитателю, как перейти с должности младшего воспитателя, когда нужна переподготовка и какие документы подготовить для детского сада.',
            'prompt' => 'Какие требования к работникам детского сада есть в пункте 3.4.1 ФГОС ДО?',
            'tool' => 'Список документов для трудоустройства', 'course' => 64,
            'sources' => FGOS_CAREER_SOURCES,
        ],
        '/fgos/do/rpps/' => [
            'file' => 'rpps', 'label' => 'Развивающая среда', 'updated' => '2026-12-14',
            'title' => 'РППС в ДОУ по ФГОС ДО и ФОП ДО — требования и чек-лист',
            'h1' => 'Как проверить развивающую среду в группе',
            'lead' => 'Посмотрите на комнату с высоты ребёнка. Что он может выбрать, достать и перестроить сам? Разберём требования к развивающей предметно-пространственной среде (РППС).',
            'description' => 'Требования к РППС в детском саду с примерами. Как проверить доступность материалов, возможность менять пространство и уединяться. Чек-лист для печати.',
            'prompt' => 'Нужен ли в каждой группе отдельный уголок уединения?',
            'tool' => 'Чек-лист осмотра группы', 'course' => 17,
        ],
        '/fgos/do/diagnostika/' => [
            'file' => 'diagnostics', 'label' => 'Педагогическая диагностика', 'updated' => '2026-12-14',
            'title' => 'Педагогическая диагностика по ФОП ДО и ФГОС ДО — карта наблюдения',
            'h1' => 'Как вести наблюдения за детьми в детском саду',
            'lead' => 'Педагогическая диагностика помогает выбрать следующий шаг в работе с ребёнком. Разберём, что записать после игры и почему целевые ориентиры нельзя превращать в отметки.',
            'description' => 'Чем педагогическая диагностика в ДОУ отличается от оценки целевых ориентиров. Пример записи и карта наблюдения для воспитателя по ФОП ДО.',
            'prompt' => 'Можно ли оценивать целевые ориентиры в баллах?',
            'tool' => 'Карта наблюдения', 'course' => 2,
        ],
        '/fgos/do/planirovanie/' => [
            'file' => 'planning', 'label' => 'Планирование', 'updated' => '2026-12-14',
            'title' => 'Планирование в ДОУ по ФОП ДО — пример плана на неделю',
            'h1' => 'Как составить план на неделю по ФОП ДО',
            'lead' => 'Выберем задачу для группы, найдём для неё место в обычном дне и оставим детям возможность изменить ход игры.',
            'description' => 'Как воспитателю выбрать задачу по возрасту, распределить работу на неделю и учесть инициативу детей. Образец гибкого плана для детского сада.',
            'prompt' => 'Как учесть интересы детей при планировании недели?',
            'tool' => 'План на неделю', 'course' => 25,
        ],
        '/fgos/do/rabota-s-roditelyami/' => [
            'file' => 'parents', 'label' => 'Работа с родителями', 'updated' => '2026-12-14',
            'title' => 'Взаимодействие с родителями в ДОУ по ФОП ДО — пример разговора',
            'h1' => 'Как обсудить с родителями жизнь ребёнка в группе',
            'lead' => 'Что рассказать семье, о чём спросить и как договориться о следующем шаге. Пример беседы, который можно изменить под свою ситуацию.',
            'description' => 'Какие формы общения с семьями предусматривают ФГОС ДО и ФОП ДО. Пример диалога с родителями и памятка для подготовки к встрече.',
            'prompt' => 'Как привлечь семью к совместной работе с группой?',
            'tool' => 'Сценарий беседы', 'course' => 5,
        ],
    ];
    static $all;
    return $all ??= $pages + schoolGuidePages();
}

function fgosBlogLinks(): array
{
    return [
        'tehnologicheskaya-karta-uroka-po-fgos' => SCHOOL_ROOT . 'ooo/fop/matematika/',
        'etapy-uroka-po-fgos' => SCHOOL_ROOT . 'komplekty/',
        'fgos-2026-2027-izmeneniya-dlya-uchitelya' => SCHOOL_ROOT . 'izmeneniya/',
        'metapredmetnye-rezultaty-v-nachalnoy-shkole' => SCHOOL_ROOT . 'rezultaty/',
        'samoanaliz-otkrytogo-uroka-po-fgos' => SCHOOL_ROOT . 'ocenivanie/',
        'ugolok-eksperimentirovaniya-v-detskom-sadu' => '/fgos/do/rpps/',
        'pravila-gruppy-detskogo-sada' => '/fgos/do/',
        'kak-vybrat-kurs-povysheniya-kvalifikatsii-vospitatelyu' => '/fgos/',
        'obrazovatelnye-oblasti-v-dou' => '/fgos/fop-do/',
    ];
}

function fgosEscape(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fgosRef(string $doc, string $point): string
{
    $source = FGOS_GUIDE_DOCS[$doc];
    $label = fgosEscape($source['name'] . ', п. ' . $point);
    return '<a class="fg-ref" data-point="' . fgosEscape($point) . '" data-doc="' . $doc . '" href="'
        . $source['url'] . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
}

/** Только выбранная редакцией программа, с тем же вариантом цены, что и на её странице. */
function fgosCourse(PDO $db, int|string $id): ?array
{
    require_once __DIR__ . '/../classes/Database.php';
    require_once __DIR__ . '/../classes/Course.php';
    require_once __DIR__ . '/../classes/CoursePriceAB.php';
    require_once __DIR__ . '/url-helper.php';
    $courses = new Course($db);
    $row = is_int($id) ? $courses->getById($id) : $courses->getBySlug($id);
    if (!$row || !$row['is_active'] || $row['program_type'] !== ($id === 64 ? 'pp' : 'kpk')) return null;
    // В приложении № 3 к разрешению указана конкретная программа на 620 часов.
    if ($id === 64 && (int)$row['hours'] !== 620) return null;
    $row['url'] = getCourseUrl((string)$row['slug'], (int)$row['id']);
    if (!$row['url']) return null;
    $row['amount'] = CoursePriceAB::getAdjustedPrice((float)$row['price'], CoursePriceAB::getVariant(), $row['program_type']);
    return $row;
}

function fgosIcon(string $type): string
{
    $paths = [
        'arrow' => 'M4 12h16m-6-6 6 6-6 6',
        'search' => 'M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0zm-2 6 6 6',
        'ask' => 'M11 3c1.2 6 2 7 8 8-6 1.2-6.8 2-8 9-1.2-7-2-7.8-9-9 7-1 7.8-2 9-8zm8-1v5m-2.5-2.5h5M19 16v6m-3-3h6',
        'book' => 'M12 6Q7 3 2 4v15q5-1 10 2 5-3 10-2V4q-5-1-10 2v15',
        'rpps' => 'M2 12h9v9H2zM6.5 2 2 9h9zM14 21v-9h8v9zM22 6a4 4 0 1 1-8 0 4 4 0 1 1 8 0',
        'diagnostics' => 'M8 5H5v16h14V5h-3M8 3h8v4H8zM8 14l3 3 5-6',
        'planning' => 'M3 5h18v16H3zM7 3v4m10-4v4M3 10h18M7 14h2m4 0h4M7 17h4',
        'parents' => 'M7 17H3V4h15v10h-7l-4 3zM12 18h4l4 3v-3h2V8M7 8h7M7 11h4',
        'career' => 'M2 9l10-5 10 5-10 5L2 9zm4 2v6q6 5 12 0v-6m4-2v7',
        'external' => 'M11 5H4v15h15v-7M10 14 21 3m-8 0h8v8',
    ];
    return '<svg class="fg-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' . $paths[$type] . '"/></svg>';
}
