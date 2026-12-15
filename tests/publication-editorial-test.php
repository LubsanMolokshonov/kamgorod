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

function sampleEditorialPackage(int $id, bool $passed = true): array
{
    $result = [
        'html' => '<p>Задание</p><!--illustration--><h2>Проверка</h2><p>Порядок</p>',
        'annotation' => 'Новая аннотация', 'cover_alt' => 'Урок', 'inline_alt' => 'Ответы',
        'review' => 'Проверили текст', 'passed' => $passed,
        // Две однотонные WebP-фикстуры 1200×675 и 1200×800.
        'cover' => 'UklGRkIAAABXRUJQVlA4TDYAAAAvr4SoAAcQEf0PCEiS/v8nI/qf8Z///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+jzk=',
        'inline' => 'UklGRkoAAABXRUJQVlA4TD0AAAAvr8THAAcQEf0PCEiS/u8PjOh/xn/+85///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+85///H8bAA==',
    ];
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
    $db->beginTransaction();
    $q->recordConsent(12, 1);
    $q->recordConsent(15, 1);
    $db->commit();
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
    checkEditorial((int)$q->pendingForAuthor(1)[11] === $id && !$q->pendingForAuthor(2), 'Изоляция владельцев');
    $q->setMode('paused');
    $q->retry($id, 1, 'waiting_consent');
    checkEditorial(!$q->state()['pilot_approved'], 'Одобрение относится только к проверенному пилоту');
    expectEditorialFailure(fn() => $q->setMode('running'), 'Одобрение старой версии пилота');
    $q->setMode('pilot');
    $job = $q->claim(11);
    $q->complete($id, $job['lease'], $pkg);
    $q->approve($id, $pkg['hash']);
    $q->setMode('running');
    checkEditorial(!$q->applyReady(), 'Нет согласия');
    expectEditorialFailure(fn() => $q->consent($id, 2, $pkg['hash']), 'Чужое согласие');
    $q->consent($id, 1, $pkg['hash']);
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
    checkEditorial((int)$job['publication_id'] === 12 && $job['has_consent'], 'Приоритет новых статей и первичное согласие');
    $q->complete((int)$job['id'], $job['lease'], sampleEditorialPackage(12));
    $q->updateQuota(null, null);
    checkEditorial($q->applyReady() === 1 && $db->query('SELECT content_original FROM publications WHERE id=12')
        ->fetchColumn() === 'Первый текст', 'Квота не влияет на применение готовых версий');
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
    $q->fail($other, $next['lease'], 'Нужна ручная проверка', false);
    checkEditorial($q->getJob($other)['status'] === 'review' && !$q->getJob($other)['package_hash'], 'Изоляция сомнительных статей');
    $q->setMode('paused');
    expectEditorialFailure(fn() => $q->retry($id, 2, 'ready'), 'Изменившийся статус между кликами администратора');
    $q->retry($id);
    checkEditorial($q->state()['pilot_approved'], 'Повтор после запуска не сбрасывает пилот');
    $q->setMode('running');
    $job = $q->claim();
    $q->complete($id, $job['lease'], $pkg);
    checkEditorial($q->getJob($id)['status'] === 'waiting_consent', 'Повтор использовал согласие для предыдущего поколения');
    $q->consent($id, 1, $pkg['hash']);
    $db->exec("UPDATE publications SET user_id=2 WHERE id=11");
    checkEditorial(!$q->applyReady() && $q->getJob($id)['status'] === 'stale', 'Обновление после смены автора');
    expectEditorialFailure(fn() => $q->preview($id), 'Выдача старой редакции после смены автора');
    $archive->execute([9000062, 'filtered-upload']);
    $q->recordConsent(9000062, 1);
    checkEditorial($q->discover() === 1, 'Нужна новая загрузка');
    $job = $q->claim();
    $filtered = (int)$job['id'];
    checkEditorial($job['has_consent'] && (int)$job['publication_id'] === 9000062, 'Отсутствует начальное согласие');
    $q->markFiltered($filtered, $job['lease']);
    $q->complete($filtered, $job['lease'], sampleEditorialPackage(9000062, true));
    checkEditorial($q->getJob($filtered)['status'] === 'review' && !$q->applyReady(),
        'Сокращённый при обработке материал всегда требует сверки редактором');
    echo "OK: очередь, согласия, пилот, квота, версии, закрытые изображения, откат\n";
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(PUBLICATION_EDITORIAL_TEST_ROOT,
        FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) {
        if ($item->isDir()) rmdir($item->getPathname());
        else unlink($item->getPathname());
    }
    rmdir(PUBLICATION_EDITORIAL_TEST_ROOT);
}
