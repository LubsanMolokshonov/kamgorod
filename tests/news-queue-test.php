<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../classes/NewsQueue.php';

function queueCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function queueReject(string $type, callable $action, string $message): void
{
    try {
        $action();
    } catch (Throwable $e) {
        if ($e instanceof $type) return;
        throw $e;
    }
    throw new RuntimeException($message);
}

// Синтетические материалы и ответы модели. Сеть и рабочая БД не используются.
function queueSource(string $topic): array
{
    return [
        'source_name' => 'Учебный институт',
        'source_url' => 'https://edu.gov.ru/press/' . rawurlencode($topic) . '/',
        'source_date' => gmdate('Y-m-d H:i:s', time() - 7200),
        'source_links' => ['https://edu.gov.ru/documents/program.pdf'],
        'source_title' => 'Методические материалы. ' . $topic,
        'source_text' => 'Педагогам стали доступны методические разработки по теме «' . $topic . '». '
            . 'Институт опубликовал 12 упражнений и комментарии к каждому заданию. '
            . 'Для обсуждения с коллегами авторы приглашают прислать отзывы до 5 мая 2026 года. '
            . 'Вторая часть сборника запланирована на 6 июня 2027 года.',
    ];
}

function queueAnswer(string $topic): array
{
    return [
        'draft' => [
            'publish' => true, 'reason' => '', 'category' => 'school', 'event' => 'Первая подборка ' . $topic,
            'title' => 'Учителя получили задания по теме «' . $topic . '»',
            'lead' => 'В сборник по теме «' . $topic . '» вошли 12 упражнений с пояснениями авторов.',
            'paragraphs' => [
                'Педагоги могут выбрать задание для своего класса и посмотреть, как его предлагают разбирать составители.',
                'Учителя могут отправить отзыв о заданиях до 5 мая 2026 года.',
            ],
            'document_url' => 'https://edu.gov.ru/documents/program.pdf',
        ],
        'review' => ['verified' => true, 'reason' => '', 'evidence' => [
            'Институт опубликовал 12 упражнений и комментарии к каждому заданию.',
        ]],
    ];
}

$topic = 'Правописание безударных гласных';
$source = queueSource($topic);
$answer = queueAnswer($topic);
$valid = NewsRules::evaluate($source, $answer, []);
queueCheck($valid['document'] === $source['source_links'][0]
    && News::paragraphs($valid) === $answer['draft']['paragraphs'], 'Потеряны абзацы или документ');
queueReject(UnexpectedValueException::class, fn() => NewsRules::evaluate($source, ['draft' => $answer['draft']], []),
    'Нельзя публиковать без результатов второй проверки');

$cases = [
    'Отказ редактора' => ['draft' => ['publish' => false]],
    'Отказ проверяющего' => ['review' => ['verified' => false]],
    'Вымышленная цитата' => ['review' => ['evidence' => ['Всем учителям предоставят дополнительную выплату.']]],
    'Прямая речь без источника' => ['draft' => ['lead' => '«Мы бесплатно разошлём сборник педагогам всех школ страны», — заявили авторы.']],
    'Слишком короткое подтверждение' => ['review' => ['evidence' => ['12 упражнений']]],
    'Чужой номер документа' => ['draft' => ['title' => 'Педагогам представили приказ № 89']],
    'Неверное количество' => ['draft' => ['title' => 'Учителям предложили 21 упражнение']],
    'Подмена месяца' => ['draft' => ['title' => 'Отзывы педагогов ждут до 5 июня 2026 года']],
    'Год от другой даты' => ['draft' => ['title' => 'Отзывы педагогов ждут до 5 мая 2027 года']],
    'Документ отсутствует в источнике' => ['draft' => ['document_url' => 'https://edu.gov.ru/other.pdf']],
    'Норма без документа' => ['draft' => ['document_url' => '', 'title' => 'Учителя обязаны применять задания сборника']],
    'Посторонняя рубрика' => ['draft' => ['category' => 'other']],
    'Разметка в заголовке' => ['draft' => ['title' => '<b>Институт разослал задания</b>']],
    'Копирование' => ['draft' => ['lead' => $source['source_text'], 'paragraphs' => [$source['source_text'], $source['source_text']]]],
];
foreach ($cases as $failure => $changes) {
    $mutated = array_replace_recursive($answer, $changes);
    queueReject(DomainException::class, fn() => NewsRules::evaluate($source, $mutated, []), $failure);
}
$foreign = $source;
$foreign['source_links'][] = 'https://edu.gov.ru.example.org/other.pdf';
$offsite = $answer;
$offsite['draft']['document_url'] = $foreign['source_links'][1];
queueReject(DomainException::class, fn() => NewsRules::evaluate($foreign, $offsite, []), 'Документ с чужого домена');
$project = $source;
$project['source_text'] .= ' Опубликован проект приказа № 144, который вступит в силу после обсуждения.';
$mandatory = $answer;
$mandatory['draft']['title'] = 'Приказ № 144 вступил в силу';
queueReject(DomainException::class, fn() => NewsRules::evaluate($project, $mandatory, []), 'Проект выдан за принятый приказ');
$confirmed = $source;
$confirmed['source_text'] .= ' Приказ № 144 вступил в силу.';
queueCheck(NewsRules::evaluate($confirmed, $mandatory, [])['document'] === $source['source_links'][0],
    'Отклонены подтверждённые реквизиты приказа');
queueReject(DomainException::class, fn() => NewsRules::evaluate($source, $answer, [
    ['event_hash' => hash('sha256', 'other'), 'title' => mb_strtoupper($valid['title'])],
]), 'Новый идентификатор при одинаковом заголовке');

date_default_timezone_set('Asia/Tomsk');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE news_settings (id INTEGER PRIMARY KEY, enabled INTEGER);
    INSERT INTO news_settings VALUES (1, 0);
    CREATE TABLE news_sources (source_name TEXT PRIMARY KEY, state TEXT, detail TEXT, checked_at TEXT);
    CREATE TABLE news_queue (id INTEGER PRIMARY KEY, source_name TEXT, source_url TEXT, source_date TEXT,
        source_title TEXT, source_text TEXT, source_links TEXT, url_hash TEXT UNIQUE, text_hash TEXT UNIQUE,
        status TEXT DEFAULT 'pending', reason TEXT DEFAULT '', attempts INTEGER DEFAULT 0,
        lease TEXT, next_attempt TEXT, updated_at TEXT);
    CREATE TABLE news_articles (id INTEGER PRIMARY KEY, queue_id INTEGER UNIQUE, event_hash TEXT UNIQUE,
        slug TEXT UNIQUE, category TEXT, title TEXT, `lead` TEXT, body TEXT, source_name TEXT, source_url TEXT,
        document_url TEXT, source_date TEXT, published_at TEXT, modified_at TEXT, cover_url TEXT,
        status TEXT DEFAULT 'published');");
$root = sys_get_temp_dir() . '/fgos-news-queue-' . bin2hex(random_bytes(12));
if (!mkdir($root, 0700)) throw new RuntimeException('Не удалось создать временный каталог');
try {
    $queue = new NewsQueue($db, $root);
    $news = new News($db, $root);
    $finish = static fn(array $job, ?array $response) => $queue->finish($job['id'], $job['lease'], $response);
    $state = static fn() => $db->query('SELECT * FROM news_queue ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $expire = static fn() => $db->exec("UPDATE news_queue SET next_attempt='2000-01-01 00:00:00' WHERE status IN ('failed','processing')");
    $queue->sourceStatus('Институт', 'ok', 'Проверен');
    $queue->sourceStatus('Центр', 'ok', 'Проверен');
    $queue->sourceStatus('Институт', 'error', 'Сбой загрузки');
    queueCheck($db->query('SELECT source_name, state FROM news_sources ORDER BY source_name')->fetchAll(PDO::FETCH_KEY_PAIR)
        === ['Институт' => 'error', 'Центр' => 'ok'], 'Сбой одного источника не должен менять статус другого');
    foreach ([-172900, 600] as $shift) {
        queueCheck(!$queue->add(['source_date' => gmdate('Y-m-d H:i:s', time() + $shift)] + $source), 'Нарушена граница давности');
    }
    queueCheck($queue->add($source) && !$queue->add(['source_text' => 'Изменённый текст'] + $source), 'Дубль URL');
    queueCheck(!$queue->add(['source_url' => 'https://edsoo.ru/test/', 'source_text' => mb_strtoupper($source['source_text']) . '!!']
        + $source), 'Повтор текста у другого ведомства');
    queueCheck($queue->claim() === null && $state()['attempts'] === 0, 'Выключатель не останавливает очередь');

    $news->setEnabled(true);
    $job = $queue->claim();
    queueCheck(strlen($job['lease']) === 32 && $queue->claim() === null
        && $job['input']['source'] == array_replace($source, ['source_date' => News::date($source['source_date'])->format(DATE_ATOM)])
        && $job['input']['recent'] === [], 'Повторная выдача задания или неверные данные на входе ИИ');
    foreach ([null, ['unexpected' => 'format']] as $i => $response) {
        $start = time();
        $delay = 1800 * ($i + 1);
        queueCheck($finish($job, $response)['status'] === 'failed', 'Сбой ИИ не запланировал повтор');
        $failed = $state();
        $retry = strtotime($failed['next_attempt'] . ' UTC');
        queueCheck($failed['attempts'] === $i + 1 && $failed['lease'] === null && $failed['reason'] !== ''
            && $retry >= $start + $delay && $retry <= time() + $delay && !$queue->claim(), 'Неверное время повтора');
        $expire();
        $job = $queue->claim();
    }
    $expire();
    queueCheck($finish($job, $answer)['status'] === 'failed' && !$news->countPublished(), 'Принят просроченный ответ');
    $job = $queue->claim();
    $expire();
    $reclaimed = $queue->claim();
    queueCheck($job['id'] === $reclaimed['id'] && $job['lease'] !== $reclaimed['lease'], 'Зависшее задание не восстановлено');
    queueReject(LogicException::class, fn() => $finish($job, $answer), 'Принят ответ от прошлого обработчика');
    $news->setEnabled(false);
    queueCheck($finish($reclaimed, $answer)['status'] === 'pending' && !$news->countPublished() && !$queue->claim(),
        'Отключение посреди проверки не остановило выпуск');
    $news->setEnabled(true);
    $job = $queue->claim();
    $result = $finish($job, $answer);
    queueCheck($result['status'] === 'published' && $state()['status'] === 'published', 'Проверенная новость не вышла');
    queueReject(LogicException::class, fn() => $finish($job, $answer), 'Принят повторный ответ');
    $row = $news->bySlug($result['slug']);
    $image = getimagesize($root . $row['cover_url']);
    queueCheck($row['source_date'] === $source['source_date'] && $row['published_at'] > $source['source_date']
        && $row['published_at'] === $row['modified_at'] && $row['document_url'] === $valid['document']
        && $image[0] === 1200 && $image[1] === 630 && $image['mime'] === 'image/jpeg', 'Даты, документ или обложка не соответствуют выпуску');
    queueCheck($news->countPublished('school') === 1 && $news->published(1, 0, 'exams') === [], 'Нарушена выборка по рубрикам');

    $queue->add(queueSource('Другое сообщение о той же теме'));
    $copy = $queue->claim();
    queueCheck($copy['input']['recent'] === [$row['title']], 'Нет сведений о недавних событиях');
    $same = $answer;
    $same['draft']['title'] = 'Сборник новых упражнений поможет подготовить урок';
    queueCheck($finish($copy, $same)['status'] === 'skipped' && $news->countPublished() === 1, 'Дубль события');
    $queue->add(queueSource('Служебное поздравление'));
    queueCheck($finish($queue->claim(), ['draft' => ['publish' => false, 'reason' => 'Поздравление']])['status'] === 'skipped'
        && $state()['reason'] === 'Поздравление', 'Не сохранена причина редакционного отказа');
    $queue->add(queueSource('Просроченная запись'));
    $db->exec("UPDATE news_queue SET source_date='2000-01-01 00:00:00' WHERE status='pending'");
    queueCheck(!$queue->claim() && $state()['status'] === 'skipped', 'Устаревший материал повторно ушёл на проверку');

    $db->exec("UPDATE news_articles SET modified_at='2020-01-01 00:00:00'");
    $news->edit($row['id'], $row['category'], $row['title'], $row['lead'], $row['body']);
    queueCheck($news->bySlug($row['slug'])['modified_at'] === '2020-01-01 00:00:00', 'Ложное обновление при сохранении без изменений');
    $news->edit($row['id'], 'exams', 'Учителя получили подборку заданий по орфографии', $row['lead'], $row['body']);
    $updated = $news->bySlug($row['slug']);
    queueCheck($updated['published_at'] === $row['published_at'] && $updated['source_date'] === $source['source_date']
        && $updated['modified_at'] > '2020-01-01 00:00:00' && $updated['cover_url'] !== $row['cover_url']
        && is_file($root . $updated['cover_url']) && $news->countPublished('exams') === 1, 'Редактирование изменило URL, дату или не обновило обложку');

    foreach (['Сложение простых дробей', 'Механическая энергия тел', 'Обособленные определения речи'] as $name) {
        queueCheck($queue->add(queueSource($name)) && $finish($queue->claim(), queueAnswer($name))['status'] === 'published',
            'Не опубликовано новое событие');
    }
    $queue->add(queueSource('Молекулярное строение газов'));
    $fifth = $queue->claim();
    $queue->add(queueSource('Внешнее строение клетки'));
    $sixth = $queue->claim();
    queueCheck($finish($fifth, queueAnswer('Молекулярное строение газов'))['status'] === 'published'
        && $finish($sixth, queueAnswer('Внешнее строение клетки'))['status'] === 'pending'
        && $news->countPublished() === 5 && !$queue->claim(), 'Параллельное завершение обошло суточный лимит');
    $news->withdraw($row['id']);
    queueCheck(!$news->bySlug($row['slug']) && $news->countPublished() === 4 && !$queue->claim(), 'Снятие восстановило дневную квоту');
    $yesterday = News::date(gmdate('Y-m-d H:i:s'))->setTime(0, 0)->modify('-1 second');
    $db->prepare('UPDATE news_articles SET published_at=? WHERE id=?')->execute([gmdate('Y-m-d H:i:s', $yesterday->getTimestamp()), $row['id']]);
    queueCheck($queue->claim()['id'] === $sixth['id'], 'Вчерашняя публикация расходует лимит текущего дня по Москве');
    echo "OK — проверка фактов, очередь, отказ, повторы, обложки, исправления и суточный лимит новостей.\n";
} finally {
    foreach (glob($root . '/uploads/news/*.jpg') as $file) unlink($file);
    foreach ([$root . '/uploads/news', $root . '/uploads', $root] as $dir) {
        if (is_dir($dir)) rmdir($dir);
    }
}
