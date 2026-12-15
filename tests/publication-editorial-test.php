<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/PublicationEditorial.php';

function checkEditorial(bool $condition, string $problem): void
{
    if (!$condition) throw new RuntimeException($problem);
}

function expectEditorialFailure(callable $fn, string $problem): void
{
    try {
        $fn();
    } catch (LogicException|RuntimeException $e) {
        if ($e instanceof PDOException) throw $e;
        return;
    }
    throw new RuntimeException($problem);
}

function sampleEditorialPackage(int $id, bool $passed = true, bool $companion = false): array
{
    $result = [
        'html' => '<p>Задание</p><!--illustration--><h2>Проверка</h2><p>Порядок</p>',
        'annotation' => 'Новая аннотация', 'cover_alt' => 'Урок', 'inline_alt' => 'Ответы',
        'review' => 'Проверили текст', 'passed' => $passed,
        // Две однотонные WebP-фикстуры 1200×675 и 1200×800.
        'cover' => 'UklGRkIAAABXRUJQVlA4TDYAAAAvr4SoAAcQEf0PCEiS/v8nI/qf8Z///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+jzk=',
        'inline' => 'UklGRkoAAABXRUJQVlA4TD0AAAAvr8THAAcQEf0PCEiS/u8PjOh/xn/+85///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+85///H8bAA==',
    ];
    if ($companion) {
        $result += ['companion' => true, 'heading' => 'Как обсудить решение с классом'];
    }
    return PublicationEditorialPackage::prepare(['id' => $id], $result);
}

function editorialSandbox(): PDO
{
    $database = getenv('EDITORIAL_TEST_DB');
    if ($database !== false && $database !== '') {
        // Только явно созданная одноразовая локальная БД, без настроек самого сайта.
        if (!preg_match('/^pedagogy_editorial_test_[a-z0-9_]{1,32}$/D', $database)) throw new LogicException('Недопустимая тестовая БД');
        $port = (int)(getenv('EDITORIAL_TEST_PORT') ?: 3306);
        $db = new PDO("mysql:host=127.0.0.1;port=$port;dbname=$database;charset=utf8mb4",
            (string)getenv('EDITORIAL_TEST_USER'), (string)getenv('EDITORIAL_TEST_PASS'),
            [PDO::ATTR_EMULATE_PREPARES => false]);
        if ($db->query('SHOW TABLES')->fetchColumn()) throw new LogicException('Тестовая БД должна быть пустой');
    } else {
        $db = new PDO('sqlite::memory:');
        $db->exec('PRAGMA foreign_keys=ON');
    }
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    checkEditorial(!(new PublicationEditorial($db))->enabled(), 'Нужна защита до миграции');
    $db->exec('CREATE TABLE users (id INT UNSIGNED PRIMARY KEY, full_name TEXT, organization TEXT)');
    $db->exec('CREATE TABLE publication_types (id INT UNSIGNED PRIMARY KEY, slug VARCHAR(50))');
    $db->exec("CREATE TABLE publications (id INT UNSIGNED PRIMARY KEY, user_id INT UNSIGNED NOT NULL DEFAULT 1,
        title VARCHAR(500) DEFAULT 'Занятие', slug VARCHAR(100) NOT NULL, annotation TEXT, content TEXT, content_original TEXT,
        publication_type_id INT UNSIGNED DEFAULT 1, source VARCHAR(16) NOT NULL, status VARCHAR(16) DEFAULT 'published',
        cover_status VARCHAR(16) DEFAULT 'pending', format_status VARCHAR(16) DEFAULT 'pending', cover_image_url TEXT,
        file_path TEXT, redirect_to_slug TEXT, published_at DATETIME, certificate_status VARCHAR(16) DEFAULT 'none')");
    $sql = file_get_contents(__DIR__ . '/../database/migrations/207_publication_editorial.sql');
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $sql = preg_replace(['~ ENGINE=InnoDB[^;]+~', '~ CHARACTER SET ascii~', '~^ +KEY [^\n]+\n~m',
            '~BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY~', '~INSERT IGNORE~'],
            ['', '', '', 'INTEGER PRIMARY KEY AUTOINCREMENT', 'INSERT OR IGNORE'], $sql);
    }
    $db->exec($sql);
    $db->exec($sql);
    $db->exec("INSERT INTO users VALUES (1,'Автор','Школа'),(2,'Другой','Сад')");
    $db->exec("INSERT INTO publication_types VALUES (1,'article'), (2,'program')");
    $db->exec("INSERT INTO publications (id,source,slug,title,annotation,content,published_at) VALUES
        (11,'upload','one','Тема','До','<p>Исходник</p>','2026-01-03 14:00:00'),
        (12,'upload','two','Курс','До','<p>Статья</p>','2026-02-01 11:00:00'),
        (13,'upload','three','Работа','До','<p>Задание</p>','2026-01-02 12:00:00'),
        (14,'blog','blog','Блог','','',NULL),
        (15,'upload','four','Программа','','',NULL),
        (16,'upload','five','Дубль','','',NULL),
        (17,'generator','six','Черновик','','',NULL),
        (18,'generator','seven','Генератор','','','2026-03-01 10:00:00')");
    $db->exec("UPDATE publications SET publication_type_id=2 WHERE id=15");
    $db->exec("UPDATE publications SET redirect_to_slug='two' WHERE id=16");
    $db->exec("UPDATE publications SET status='pending' WHERE id IN (12,17)");
    $db->exec("UPDATE publications SET content_original='Первый текст', file_path='sample.docx' WHERE id=12");
    return $db;
}

define('PUBLICATION_EDITORIAL_TEST_ROOT', sys_get_temp_dir() . '/journal-test-' . bin2hex(random_bytes(6)));
if (!mkdir(PUBLICATION_EDITORIAL_TEST_ROOT, 0700)) throw new RuntimeException('Не создан тестовый каталог');
try {
    $db = editorialSandbox();
    $q = new PublicationEditorial($db);
    checkEditorial($q->enabled() && $q->state()['mode'] === 'pilot', 'Нужен закрытый режим пилота');
    // Две более свежие статьи из фикстуры и 60 с одинаковой датой и большими ID.
    $archive = $db->prepare("INSERT INTO publications (id,source,slug,published_at)
        VALUES (?, 'upload', ?, '2025-01-01 10:00:00')");
    foreach (range(9000001, 9000060) as $n) $archive->execute([$n, 'archive-' . $n]);
    checkEditorial($q->discover() === 50 && $q->discover() === 0, 'Архив не ограничен первыми 50');
    checkEditorial($q->byPublication(11) && $q->byPublication(13) && $q->byPublication(9000013)
        && !$q->byPublication(9000012), 'Неверная сортировка по дате публикации и ID');
    checkEditorial(!$q->byPublication(18) && $db->query('SELECT publication_id FROM publication_editorial_excluded
        WHERE publication_id=18')->fetchColumn(), 'Сгенерированная статья ошибочно включена в архив');
    $reference = sampleEditorialPackage(18, false);
    $response = $reference;
    $response['html'] = preg_replace('~<figure.*?</figure>~', '<!--illustration-->', $response['html']);
    $response['cover'] = $reference['cover_data'];
    $response['inline'] = $reference['inline_data'];
    $q->referencePilot(18, 'seven', hash('sha256',''), $response, $reference['hash']);
    checkEditorial(!$q->state()['pilot_approved'], 'Проверка образца не меняет очередь');
    expectEditorialFailure(fn() => $q->referencePilot(18, 'seven', hash('sha256',''), $response, 'wrong', true),
        'Нельзя согласовать другую версию образца');
    expectEditorialFailure(fn() => $q->referencePilot(18, 'seven', hash('sha256','old'), $response, $reference['hash'], true),
        'Нельзя согласовать устаревший образец');
    $q->referencePilot(18, 'seven', hash('sha256',''), $response, $reference['hash'], true);
    checkEditorial($q->state()['pilot_approved'] && !$q->byPublication(18)
        && !$q->applyReady() && $q->state()['mode'] === 'pilot', 'Образец не должен попадать в очередь');
    $db->exec('UPDATE publication_editorial_settings SET approved_pilot_hash=NULL');
    checkEditorial((int)$db->query('SELECT COUNT(*) FROM publication_editorial_excluded')->fetchColumn() === 14,
        'Список исключений не соответствует архиву');
    $db->exec("UPDATE publications SET published_at='2026-03-01 11:00:00' WHERE id=9000012");
    $db->exec("DELETE FROM publications WHERE id BETWEEN 9000013 AND 9000060");
    $q = new PublicationEditorial($db);
    checkEditorial($q->discover() === 0 && !$q->byPublication(9000012), 'Добор архива после удаления и перезапуска');
    $db->exec("UPDATE publications SET redirect_to_slug=NULL WHERE id=16");
    checkEditorial(!$q->discover() && !$q->byPublication(16), 'После снятия редиректа архив не должен пополняться');
    $archive->execute([9000061, 'new-article']);
    checkEditorial($q->discover() === 1 && $q->byPublication(9000061) && !$q->discover(),
        'Новые работы учитываются один раз даже с более ранней датой');
    $db->exec("UPDATE publications SET status='published' WHERE id=17");
    checkEditorial($q->discover() === 1 && $q->byPublication(17) && !$q->byPublication(18) && !$q->discover(),
        'Допуск генератора после запуска должен распространяться только на новые публикации');
    $db->exec("DELETE FROM publications WHERE id IN (9000061,17)");
    expectEditorialFailure(fn() => $q->recordSubmission(12, 1), 'Отметка без транзакции подачи');
    $db->beginTransaction();
    $q->recordSubmission(11, 1); // Архив уже в очереди.
    $q->recordSubmission(12, 2); // Чужой аккаунт.
    $q->recordSubmission(15, 1); // Не статья.
    checkEditorial(!(int)$db->query('SELECT COUNT(*) FROM publication_editorial_consents')->fetchColumn(),
        'Отметка для чужой статьи, архива или материала другого типа');
    $q->recordSubmission(12, 1);
    $db->commit();
    $db->exec("UPDATE publications SET status='published' WHERE id=12");
    checkEditorial($q->discover() === 1 && count($q->listJobs(10, 0, 'queued')) === 3, 'Пропущено одобрение после модерации');
    expectEditorialFailure(fn() => $q->setMode('running'), 'Нельзя обходить приёмку');
    checkEditorial(!$q->claim(11), 'Неизвестный остаток квоты');
    $q->updateQuota(70, time()+3600);
    checkEditorial(!$q->claim(11), 'Исчерпана квота');
    $q->updateQuota(69, time()+3600);
    checkEditorial(!$q->claim(), 'Без ID пилот запрещён');
    $job = $q->claim(11);
    $id = (int)$job['id'];
    checkEditorial($job['publication']['author_name'] === 'Автор' && !$q->claim(11), 'Ожидался один исполнитель');
    $lease = $job['lease'];
    $q->defer($id, $lease, time()-1);
    $job = $q->claim(11);
    checkEditorial((int)$job['attempts'] === 1 && $job['lease'] !== $lease, 'Пауза не считается попыткой');
    $pkg = sampleEditorialPackage(11);
    expectEditorialFailure(fn() => $q->complete($id, $lease, $pkg), 'Повторный ответ со старым lease');
    $q->complete($id, $job['lease'], $pkg);
    checkEditorial($q->getJob($id)['status'] === 'review' && !$q->applyReady(), 'Самовольная замена пилота');
    checkEditorial($q->preview($id)['original'] === '<p>Исходник</p>' &&
        base64_encode($q->image($id, 'cover')) === $pkg['cover_data'], 'Предпросмотр неверен');
    expectEditorialFailure(fn() => $q->approve($id, 'ошибка'), 'Подмена хеша');
    $q->approve($id, $pkg['hash']);
    checkEditorial($q->state()['pilot_approved'] && $q->state()['mode'] === 'pilot', 'Проверка ещё не включает поток');
    checkEditorial($q->getJob($id)['status'] === 'ready' && !$q->applyReady(),
        'Одобрение пилота готовит версию, но не запускает выпуск');
    $q->setMode('paused');
    $q->retry($id, 1, 'ready');
    checkEditorial(!$q->state()['pilot_approved'], 'Одобрение относится только к проверенному пилоту');
    expectEditorialFailure(fn() => $q->setMode('running'), 'Одобрение старой версии пилота');
    $q->setMode('pilot');
    $job = $q->claim(11);
    $q->complete($id, $job['lease'], $pkg);
    $q->approve($id, $pkg['hash']);
    $q->setMode('running');
    checkEditorial($q->getJob($id)['status'] === 'ready', 'Проверенная версия не готова к обновлению');
    $q->setMode('paused');
    checkEditorial(!$q->claim() && !$q->applyReady(), 'Пауза выдачи и записи');
    $q->setMode('running');
    $db->exec("UPDATE publications SET certificate_status='ready' WHERE id=11");
    checkEditorial($q->applyReady(1, true) === 1 && !is_file(PUBLICATION_EDITORIAL_TEST_ROOT . $pkg['cover'])
        && $q->byPublication(11)['status'] === 'ready', 'Dry-run изменил данные');
    checkEditorial($q->applyReady() === 1 && !$q->applyReady() && !$q->discover(), 'Запись должна выполняться один раз');
    $after = $db->query('SELECT * FROM publications WHERE id=11')->fetch();
    checkEditorial($after['content_original'] === '<p>Исходник</p>' && $after['content'] === $pkg['html']
        && $after['certificate_status'] === 'ready' && $after['title'] === 'Тема'
        && is_file(PUBLICATION_EDITORIAL_TEST_ROOT . $pkg['inline']), 'Потерян оригинал или связь с файлом');
    $db->exec("UPDATE publications SET annotation='Смена' WHERE id=11");
    expectEditorialFailure(fn() => $q->rollback($id, $pkg['hash']), 'Откат затёр правку');
    $db->exec("UPDATE publications SET annotation='Новая аннотация' WHERE id=11");
    $q->rollback($id, $pkg['hash']);
    checkEditorial(!$q->discover() && $q->getJob($id)['status'] === 'rolled_back'
        && $db->query('SELECT content FROM publications WHERE id=11')->fetchColumn() === '<p>Исходник</p>', 'Откат');

    $job = $q->claim();
    checkEditorial((int)$job['publication_id'] === 12, 'Приоритет новых статей');
    checkEditorial($job['companion'] === false, 'Подтверждённая подача допускает редактуру всей работы');
    $q->complete((int)$job['id'], $job['lease'], sampleEditorialPackage(12));
    checkEditorial($q->byPublication(12)['status'] === 'ready', 'Успешная проверка не привела к готовности');
    $q->updateQuota(null, null);
    checkEditorial($q->applyReady() === 1 && $db->query('SELECT content_original FROM publications WHERE id=12')
        ->fetchColumn() === 'Первый текст', 'Квота не влияет на применение готовых версий');
    checkEditorial($q->companion($db->query('SELECT * FROM publications WHERE id=12')->fetch()) === null,
        'Прямая редактура не должна показывать текст повторно');
    $q->updateQuota(8, time()+3600);
    $job = $q->claim();
    $other = (int)$job['id'];
    $db->exec("UPDATE publications SET title='Изменено вручную' WHERE id=13");
    $q->complete($other, $job['lease'], sampleEditorialPackage(13));
    checkEditorial($q->getJob($other)['status'] === 'stale', 'Нет контроля изменений во время генерации');
    $q->retry($other, 1);
    expectEditorialFailure(fn() => $q->retry($other, 1), 'Повторный клик в старой вкладке');
    $job = $q->claim();
    $q->fail($other, $job['lease'], "Ошибка обработки\nstack trace", true);
    checkEditorial($q->getJob($other)['error'] === 'Ошибка обработки' && !$q->claim(), 'Задержка повтора и отсечение трассировки');
    $q->retry($other);
    $job = $q->claim();
    $db->exec("UPDATE publication_editorial_jobs SET next_attempt='2020-01-01 00:00:00' WHERE status='processing'");
    $next = $q->claim();
    checkEditorial($next['lease'] !== $job['lease'] && $next['generation'] === $job['generation'], 'Возврат истёкшей аренды');
    $q->fail($other, $next['lease'], 'Недостаточно данных', false);
    checkEditorial($q->getJob($other)['status'] === 'skipped' && !$q->getJob($other)['package_hash'],
        'Безопасно пропускаем статьи, для которых не удалось собрать комплект');
    $q->setMode('paused');
    expectEditorialFailure(fn() => $q->retry($id, 2, 'ready'), 'Изменившийся статус между кликами администратора');
    $q->retry($id);
    checkEditorial($q->state()['pilot_approved'], 'Повтор после запуска не сбрасывает пилот');
    $q->setMode('running');
    $job = $q->claim();
    checkEditorial($job['companion'] === true, 'Одобрение пилота не разрешает править источник в новой версии');
    $q->complete($id, $job['lease'], sampleEditorialPackage(11, true, true));
    checkEditorial($q->getJob($id)['status'] === 'ready', 'Проверенная самостоятельная статья зависла в ожидании');
    $db->exec("UPDATE publications SET user_id=2 WHERE id=11");
    checkEditorial(!$q->applyReady() && $q->getJob($id)['status'] === 'stale', 'Обновление после смены автора');
    expectEditorialFailure(fn() => $q->preview($id), 'Выдача старой редакции после смены автора');
    $db->beginTransaction();
    $archive->execute([9000062, 'filtered-upload']);
    $db->exec("UPDATE publications SET content='<p>Только у автора</p>', annotation='Исходная аннотация',
        content_original='Первый вариант', cover_image_url='/assets/images/blog/previous.jpg', cover_status='done',
        file_path='sample.docx', certificate_status='ready' WHERE id=9000062");
    $q->recordSubmission(9000062, 1);
    $db->commit();
    checkEditorial($q->discover() === 1, 'Нужна новая загрузка');
    $job = $q->claim();
    $filtered = (int)$job['id'];
    checkEditorial((int)$job['publication_id'] === 9000062, 'Получена другая загрузка');
    $q->markFiltered($filtered, $job['lease']);
    $q->complete($filtered, $job['lease'], sampleEditorialPackage(9000062));
    checkEditorial($q->getJob($filtered)['status'] === 'skipped' && !$q->applyReady(),
        'Даже при принятых условиях нельзя заменить исходник по сокращённому тексту');
    $q->retry($filtered);
    $job = $q->claim();
    $q->markFiltered($filtered, $job['lease']);
    $filteredPkg = sampleEditorialPackage(9000062, true, true);
    $readFiltered = fn() => $db->query('SELECT * FROM publications WHERE id=9000062')->fetch();
    $before = $readFiltered();
    $q->complete($filtered, $job['lease'], $filteredPkg);
    checkEditorial($q->getJob($filtered)['status'] === 'ready' && $q->applyReady(1, true) === 1
        && $q->companion($before) === null && $readFiltered() === $before && !is_file(PUBLICATION_EDITORIAL_TEST_ROOT . $filteredPkg['cover']),
        'До выпуска закрыты и самостоятельный текст, и его изображения');
    checkEditorial($q->applyReady() === 1 && !$q->applyReady(), 'Самостоятельный материал публикуется ровно один раз');
    $current = $readFiltered();
    checkEditorial($current === array_replace($before, ['cover_image_url' => $filteredPkg['cover'], 'cover_status' => 'done']),
        'При обработке неполного текста допустима только замена обложки');
    $published = $q->companion($current);
    $allowed = array_intersect_key($filteredPkg, array_flip(['heading','annotation','html','cover','cover_alt']));
    checkEditorial(is_array($published) && count($published) === 5 && !array_diff_assoc($allowed, $published)
        && is_file(PUBLICATION_EDITORIAL_TEST_ROOT . $filteredPkg['inline']),
        'Публичный материал не должен содержать закрытый отчёт, исходник, файлы и служебные поля');
    $db->exec("UPDATE publications SET content='Правка педагога' WHERE id=9000062");
    checkEditorial($q->companion($readFiltered()) === null, 'Комплект не относится к изменённому исходнику');
    expectEditorialFailure(fn() => $q->rollback($filtered, $filteredPkg['hash']), 'Откат поверх правок педагога');
    checkEditorial($readFiltered()['content'] === 'Правка педагога', 'Потеряны изменения педагога');
    $db->exec("UPDATE publications SET content='<p>Только у автора</p>' WHERE id=9000062");
    $q->rollback($filtered, $filteredPkg['hash']);
    checkEditorial($readFiltered() === $before && $q->companion($readFiltered()) === null && $q->companion($current) === null,
        'Откат возвращает прежнюю обложку и скрывает самостоятельную статью, в том числе для старой копии строки');

    $archive->execute([9000063, 'legacy-upload']);
    checkEditorial($q->discover() === 1, 'Не обнаружена статья для проверки совместимости');
    $job = $q->claim();
    $legacy = (int)$job['id'];
    checkEditorial($job['companion'] === true, 'Архив не должен запросить замену исходника');
    $legacyPkg = sampleEditorialPackage(9000063);
    $q->complete($legacy, $job['lease'], $legacyPkg);
    checkEditorial($q->getJob($legacy)['status'] === 'skipped' && !$q->applyReady(),
        'Ответ обработчика не даёт прав на замену исходника');
    $db->exec("UPDATE publication_editorial_jobs SET status='waiting_consent' WHERE publication_id=9000063");
    checkEditorial(!$q->applyReady(1, true) && !$q->applyReady(), 'Старый статус не должен приводить к замене');
    $pending = $q->resumeAutomatic();
    checkEditorial($pending['eligible'] === 1 && !$pending['queued']
        && $q->getJob($legacy)['status'] === 'waiting_consent', 'Проверка состава изменила очередь');
    expectEditorialFailure(fn() => $q->resumeAutomatic(str_repeat('b', 64)), 'Замена состава очереди');
    checkEditorial($q->resumeAutomatic($pending['sha256'])['queued'] === 1
        && !$q->resumeAutomatic()['eligible'] && $q->getJob($legacy)['generation'] == 2,
        'Прежние проверки возвращаются в очередь один раз');
    $job = $q->claim();
    checkEditorial($q->previousImages($job) === ['cover' => $legacyPkg['cover_data'], 'inline' => $legacyPkg['inline_data']]
        && $q->previousImages(['input_hash' => hash('sha256', 'Другой исходник')] + $job) === [],
        'Из закрытого комплекта той же статьи можно повторно взять только кадры для неизменённого исходника');
    expectEditorialFailure(fn() => $q->previousImages(['publication_id' => 9000064] + $job),
        'Нельзя повторно использовать кадры другой статьи');
    $standalone = sampleEditorialPackage(9000063, true, true);
    $q->complete($legacy, $job['lease'], $standalone);
    checkEditorial($q->applyReady() === 1 && !$q->applyReady() && $q->getJob($legacy)['status'] === 'applied'
        && $q->companion($db->query('SELECT * FROM publications WHERE id=9000063')->fetch())['html'] === $standalone['html'],
        'На странице архива должна появиться проверенная самостоятельная статья');

    $db->beginTransaction();
    $archive->execute([9000064, 'quality-review']);
    $q->recordSubmission(9000064, 1);
    $db->commit();
    checkEditorial($q->discover() === 1, 'Не обнаружена работа с замечаниями');
    $job = $q->claim();
    $q->complete((int)$job['id'], $job['lease'], sampleEditorialPackage(9000064, false));
    checkEditorial($q->byPublication(9000064)['status'] === 'skipped' && !$q->applyReady(),
        'Автоматический выпуск при замечаниях к качеству');
    $db->beginTransaction();
    $archive->execute([9000065, 'guest-article']);
    $db->exec("UPDATE publications SET source='generator' WHERE id=9000065");
    $q->recordSubmission(9000065, null);
    $db->commit();
    checkEditorial($q->discover() === 1, 'Нужна новая статья генератора');
    $job = $q->claim();
    $q->complete((int)$job['id'], $job['lease'], sampleEditorialPackage(9000065));
    checkEditorial($q->applyReady() === 1 && !$q->applyReady() && $q->byPublication(9000065)['status'] === 'applied',
        'Проверенную статью из новой формы нужно выпустить без повторного подтверждения');
    checkEditorial((int)$db->query('SELECT COUNT(*) FROM publication_editorial_consents')->fetchColumn() === 4
        && (string)$db->query('SELECT user_id FROM publication_editorial_consents WHERE publication_id=9000065')->fetchColumn() === '0',
        'Нельзя записывать согласие от имени владельца аккаунта или дописывать отметки задним числом');
    $db->beginTransaction();
    $archive->execute([9000066, 'changed-after-submission']);
    $q->recordSubmission(9000066, 1);
    $db->commit();
    $db->exec("UPDATE publications SET annotation='Другая версия' WHERE id=9000066");
    $q->discover();
    $job = $q->claim();
    checkEditorial($job['companion'] === true, 'Отметка при подаче не относится к другому исходнику');
    $failed = sampleEditorialPackage(9000066, false, true);
    $q->complete((int)$job['id'], $job['lease'], $failed);
    checkEditorial($q->byPublication(9000066)['status'] === 'skipped' && !$q->applyReady()
        && !is_file(PUBLICATION_EDITORIAL_TEST_ROOT . $failed['cover']),
        'Неуспешная автоматическая проверка исключает выпуск самостоятельного комплекта');
    $db->exec("UPDATE publications SET title='Задание изменилось' WHERE id=9000064");
    checkEditorial($q->retryTopics() >= 1 && !$q->retryTopics()
        && $q->byPublication(9000064)['status'] === 'stale', 'Только неизменённые пропуски повторяются однократно');
    while ($next = $q->claim()) {
        checkEditorial($next['title_only'] && $next['companion'], 'Нельзя повторно запрашивать полные данные');
        $q->fail((int)$next['id'], $next['lease'], 'Нет темы', false);
    }
    checkEditorial(!$q->retryTopics(), 'Нельзя зациклить повторную генерацию');
    $brief = PublicationEditorialPackage::shortTopic(['title'=>'Работа в парах «Два ответа» с учащимися начальной школы',
        'content'=>'<p>Полный текст</p>', 'annotation'=>'Не передавать', 'cover_image_url'=>'/file.jpg']);
    checkEditorial(!$brief['cover'] && !$brief['inline'] && $brief['annotation']===''
        && !str_contains($brief['html'], 'Полный текст') && !str_contains($brief['title'], 'ответа'),
        'Повтор использует только короткую обезличенную тему');
    expectEditorialFailure(fn() => PublicationEditorialPackage::shortTopic(['title'=>'Класс «А»']), 'Нет безопасной темы');
    echo "OK: очередь, контроль качества, пилот, самостоятельная статья, квота, версии, закрытые изображения, откат\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PUBLICATION_EDITORIAL_TEST_ROOT,
        FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) {
        if ($item->isDir()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir(PUBLICATION_EDITORIAL_TEST_ROOT);
}
