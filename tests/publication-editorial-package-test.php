<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/PublicationEditorialPackage.php';

function check(bool $ok, string $message): void
{
    if (!$ok) { throw new RuntimeException($message); }
    echo 'OK ', $message, PHP_EOL;
}

function rejects(callable $fn, string $message): void
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        check(!str_contains($e->getMessage(), 'example.org'), $message);
        return;
    }
    throw new RuntimeException('Ожидался отказ — ' . $message);
}

function picture(int $height): string
{
    // Однотонные WebP без метаданных. Работают и в сборке PHP без декодера WebP в GD.
    return match ($height) {
        675 => 'UklGRkIAAABXRUJQVlA4TDYAAAAvr4SoAAcQEf0PCEiS/v8nI/qf8Z///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+jzk=',
        800 => 'UklGRkoAAABXRUJQVlA4TD0AAAAvr8THAAcQEf0PCEiS/u8PjOh/xn/+85///Oc///nPf/7zn//85z//+c9//vOf//znP//5z3/+85///H8bAA==',
    };
}

/** Копия публичного обработчика с изолированной тестовой БД. Настройки проекта не загружаются. */
function publicCard(string $root): array
{
    mkdir($root . '/config', 0700);
    mkdir($root . '/ajax', 0700);
    foreach (['classes', 'includes'] as $name) {
        symlink(dirname(__DIR__) . '/' . $name, $root . '/' . $name);
    }
    copy(__DIR__ . '/../ajax/get-publications.php', $root . '/ajax/get-publications.php');
    file_put_contents($root . '/config/database.php', '<?php /* Используется SQLite теста. */');
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec("
        CREATE TABLE publications(id INT, title TEXT, slug TEXT, status TEXT, source TEXT,
          published_at TEXT, redirect_to_slug TEXT, publication_type_id INT, user_id INT, content_original TEXT,
          content TEXT, file_path TEXT, moderation_comment TEXT, future_private_field TEXT);
        INSERT INTO publications VALUES (9999999, 'Заголовок', 'example', 'published', 'generator',
          '2026-01-01', '', 3, 5, 'private', 'private', 'private', 'private', 'private');
        CREATE TABLE publication_types(id INT, name TEXT, slug TEXT);
        CREATE TABLE users(id INT, full_name TEXT, organization TEXT);
        CREATE TABLE publication_tags(id INT, name TEXT, display_order INT, future_private_field TEXT);
        INSERT INTO publication_tags VALUES(1, 'Тема', 1, 'private');
        CREATE TABLE publication_tag_relations(publication_id INT, tag_id INT);
        INSERT INTO publication_tag_relations VALUES(9999999, 1);
    ");
    ob_start();
    try {
        require $root . '/ajax/get-publications.php';
        return json_decode(ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        ob_end_clean();
    }
}

$root = sys_get_temp_dir() . '/journal-test-' . bin2hex(random_bytes(12));
mkdir($root, 0700);
define('PUBLICATION_EDITORIAL_TEST_ROOT', $root);
try {
    $cards = publicCard($root);
    check($cards['success'] && $cards['data'][0]['url'] === '/publikaciya/example/'
        && $cards['data'][0]['tags'][0]['name'] === 'Тема'
        && !str_contains(json_encode($cards), 'private'), 'Карточки и теги не раскрывают оригинал или служебные поля');

    $row = [
        'id' => 19, 'title' => 'Опыт', 'source' => 'generator', 'annotation' => 'Пояснение',
        'content' => '<section data-id="private"><h2>План</h2><p class="private">Сравнение</p></section>',
        'author_name' => 'Примеров Иван', 'author_organization' => 'Школа тестов',
        'user_id' => 99999, 'file_original_name' => 'private.doc', 'file_path' => 'private/path',
        'email' => 'private@example.org',
    ];
    $data = PublicationEditorialPackage::input($row);
    check($data === ['title' => 'Опыт', 'annotation' => 'Пояснение', 'html' => '<h2>План</h2><p>Сравнение</p>',
        'cover' => null, 'inline' => null], 'На VPS передаются только разрешённые поля, без файлов, профиля и атрибутов');
    $summary = 'Дети сравнивают узоры и объясняют решение классу. Как подобрать вопросы к наглядному заданию.';
    $topicSource = ['title' => 'Занятие с карточками', 'annotation' => $summary, 'source' => 'upload',
        'content' => '<p>Закрытый текст с адресом teacher@example.org</p><img src="/private/image.jpg">',
        'cover_image_url' => '/private/cover.jpg'] + $row;
    $topic = PublicationEditorialPackage::topic($topicSource);
    $topicKeys = array_keys($topic);
    sort($topicKeys);
    check($topicKeys === ['annotation', 'cover', 'html', 'inline', 'title'] && $topic['cover'] === null && $topic['inline'] === null
        && $topic['title'] === $topicSource['title'] && $topic['annotation'] === $summary
        && !preg_match('~private|example|Закрытый|Примеров|99999~u', json_encode($topic, JSON_UNESCAPED_UNICODE)),
        'Для самостоятельной статьи передаётся только проверенная тема без исходника и вложений');
    $badTitle = 'Подготовил Примеров Иван';
    $safe = PublicationEditorialPackage::topic(['title' => $badTitle] + $topicSource);
    check(trim($safe['title']) !== '' && $safe['annotation'] === $summary
        && !str_contains(json_encode($safe, JSON_UNESCAPED_UNICODE), 'Примеров'),
        'Небезопасный заголовок заменяется нейтральным при содержательной аннотации');
    foreach (['Примеров Иван', 'teacher&#64;example.org', 'Телефон 12-34-56', 'https://example.org/private'] as $sensitive) {
        rejects(fn() => PublicationEditorialPackage::topic([
            'title' => $badTitle, 'annotation' => $summary . ' ' . $sensitive,
        ] + $topicSource), 'Вместо двух полей с личными данными нельзя отправлять исходный документ');
    }
    $reference = 'https://publication.pravo.gov.ru/document/0001202305220005';
    $cited = PublicationEditorialPackage::input([
        'content' => '<h1>План</h1><p><a href="' . $reference . '">' . $reference . '</a></p>',
    ] + $row);
    check(substr_count($cited['html'], $reference) === 2 && str_contains($cited['html'], '<h2>План</h2>'),
        'Нормализация заголовка DOCX и сохранение адреса первоисточника');
    foreach ([
        'Почта' => '<p>teacher&#64;example.org</p>',
        'Телефон' => '<p>+7 (900) 000-00-00</p>',
        'Подпись' => '<p>Примеров</p><p>Иван</p>',
        'Школа' => '<p>Школа&nbsp;тестов</p>',
        'Инициалы' => '<p>А. Б. Примерова</p>',
        'Неизвестный адрес' => '<p><a href="/uploads/publications/private.doc">Текст</a></p>',
        'Подозрительная ссылка' => '<p><a href="https://edu.ru/?t=private">Текст</a></p>',
        'Адрес с параметрами' => '<p>https://publication.pravo.gov.ru/document/123?name=private</p>',
        'Обрыв' => '<p>Содержание публикации сокращено из-за большого объёма.</p>',
        'Пустой текст' => '<p> </p>',
    ] as $test => $html) {
        rejects(fn() => PublicationEditorialPackage::input(['content' => $html] + $row), 'До передачи проверено — ' . $test);
    }
    // В этих проверках нет полей профиля, чтобы срабатывали именно признаки в тексте.
    foreach ([
        'Подпись с классом' => '<p>Фамилия Имя, 3 класс</p>',
        'Имя с классом' => '<p>Иванов Иван, 3 класс</p>',
        'Имя прописными рядом с классом' => '<p>3 класс — ИВАНОВ ИВАН</p>',
        'Короткая фамилия в списке' => '<ul><li>Ли Анна</li></ul>',
        'Имя после класса' => '<p>3 «А» класс — Ли Анна</p>',
        'Параллель класса' => '<p>Работа ученицы 7-го класса: Анна Ли</p>',
        'Роль ученика' => '<p>Обучающийся: Ли Алексей</p>',
        'Имя в списке' => '<ul><li>Иванов Иван</li></ul>',
        'Имя в разных ячейках' => '<table><tr><td>Петрова</td><td>Мария</td><td>5</td></tr></table>',
        'Обратный порядок' => '<ol><li><b>Кира</b> Максимова — результат</li></ol>',
        'Заглавные буквы' => '<table><tr><td>ИВАНОВ ИВАН</td></tr></table>',
        'Дата рождения' => '<p>Девочка 2016 г.р.</p>',
        'Короткий телефон' => '<p>Тел. 12-34-56</p>',
    ] as $test => $html) {
        rejects(fn() => PublicationEditorialPackage::input(['title' => 'Занятие', 'content' => $html]), $test);
    }
    $normal = PublicationEditorialPackage::input([
        'title' => 'ФГОС НОО, 3 класс',
        'content' => '<p>В 3 классе учащиеся анализируют слова.</p><ul><li>Сравнить окончания слов</li>'
            . '<li>Что можно улучшить?</li></ul><table><tr><td>Цель</td><td>Результат</td></tr></table>',
    ]);
    check(str_contains($normal['html'], 'Результат'), 'Класс, аббревиатуры и таблица без имён разрешены');
    $normal = PublicationEditorialPackage::input([
        'title' => 'Занятие', 'annotation' => 'Задание',
        'content' => '<h2>План</h2><p>Ученики изучают слова.</p><h2>3 класс</h2><p>Урок</p><p>Сегодня сравним слова.</p>',
    ]);
    check(str_contains($normal['html'], 'Ученики'), 'Соседние заголовки не распознаются как ФИО');
    $paragraph = '<p>' . str_repeat('Дети выбирают карточку, сравнивают узоры и объясняют решение классу. ', 6) . '</p>';
    $main = '<h2>Введение</h2>' . $paragraph . '<h2>Игра</h2>' . $paragraph . $paragraph;
    $head = '<p>Школа тестов</p><p>Примеров Иван</p><p>Александрович</p><p>Педагог</p>';
    $refs = '<h2>Список использованной литературы</h2><p>Смирнов А. В. Статья.</p><p>Отдельная запись.</p>';
    $upload = ['source' => 'upload', 'content' => $head . $main . $refs, 'annotation' => 'Примеров Иван'] + $row;
    $draft = PublicationEditorialPackage::forWorker($upload);
    check($draft['filtered'] && $draft['input']['annotation'] === '' && $draft['input']['title'] === $row['title']
        && str_replace("\n", '', $draft['input']['html']) === $main && $upload['content'] === $head . $main . $refs,
        'Для редактора удалены целые подпись, учреждение и библиография, оригинал не меняется');
    check(PublicationEditorialPackage::forWorker($row) === ['input' => $data, 'filtered' => false],
        'Обычная обработка возвращает исходный результат');
    foreach ([
        '<p><a href="https://example.org/article?a=b">Подробности</a></p>',
        '<ol><li>Петров Иван</li><li>Другая запись</li></ol>',
        '<table><tr><td>Петров</td><td>Дмитрий</td></tr><tr><td>Другой</td><td>Пункт</td></tr></table>',
    ] as $privateBlock) {
        $filtered = PublicationEditorialPackage::forWorker(['content' => $main . $privateBlock, 'annotation' => 'План'] + $upload);
        check($filtered['filtered'] && str_replace("\n", '', $filtered['input']['html']) === $main,
            'Сомнительный блок удалён целиком');
    }
    foreach ([
        ['source' => 'generator'],
        ['title' => 'Примеров Иван'],
        ['content' => $head . '<p>Короткий фрагмент.</p>'],
        ['content' => $main . str_repeat($refs, 25)],
        ['content' => $main . '<p>Ученик Антон Ли, 3 класс. Телефон 12-34-56</p>'],
        ['content' => $head . $main . '<p>Данные: teacher@example.org</p>'],
        ['content' => $head . $main . '<p onclick="alert(1)">Задание</p>'],
        ['content' => $main . '<p><a href="javascript:bad()">Ссылка</a></p>'],
        ['content' => $head . $main . '<script>bad()</script>'],
        ['content' => $head . $main . '<p>Содержание публикации сокращено из-за большого объёма.</p>'],
    ] as $unsafe) {
        rejects(fn() => PublicationEditorialPackage::forWorker($unsafe + $upload),
            'Небезопасный или неполный текст не уходит на обработку');
    }

    $profile = ['author_name' => 'Примеров Иван Александрович', 'annotation' => 'Описание'] + $upload;
    $exercise = '<p>Задание предложил <strong>Примеров Иван Александрович</strong> (Школа тестов). '
        . 'Продолжаем упражнение (Смирнов А. В., 1999, с. 12). <a href="https://example.org/ref">Источник</a>. '
        . str_repeat('— Сравните стороны. — Какие из них одинаковые? ', 5) . '</p>';
    $clean = PublicationEditorialPackage::forWorker(['content' => $main . $exercise] + $profile);
    check($clean['filtered'] && str_contains($clean['input']['html'], '<strong>педагог</strong>')
        && str_contains($clean['input']['html'], 'образовательная организация')
        && !preg_match('~Примеров|Иван|Александрович|Школа тестов|Смирнов|example\.org~u', $clean['input']['html'])
        && substr_count($clean['input']['html'], 'Какие из них одинаковые?') === 5,
        'Длинный абзац сохраняет задание, диалог и форматирование без профиля и ссылок');
    foreach (['Примеров Иван', 'Ученик Антон Ли, 3 класс', '8 (900) 000-00-00', 'teacher@example.org',
              'Смирнов А. В. отвечает', '<a href="https://example.org/p">Иванов Иван</a>'] as $sensitive) {
        rejects(fn() => PublicationEditorialPackage::forWorker([
            'content' => $main . str_replace('</p>', $sensitive . '</p>', $exercise),
        ] + $profile), 'Повторная проверка не пропускает посторонние данные внутри длинного абзаца');
    }

    $result = [
        'html' => '<h2>Замысел</h2><p>Порядок</p><!--illustration--><table><tr><td colspan="2">Итог</td></tr></table>',
        'annotation' => 'Как организовать работу', 'cover_alt' => 'Урок', 'inline_alt' => 'Игра «Дождь»',
        'cover' => picture(675), 'inline' => picture(800), 'review' => 'Проверено', 'passed' => true,
    ];
    $package = PublicationEditorialPackage::prepare($row, $result);
    PublicationEditorialPackage::verify($package, 19);
    $extra = ['companion' => true, 'heading' => 'Как обсудить решение с классом'] + $result;
    $supplement = PublicationEditorialPackage::prepare($row, $extra);
    PublicationEditorialPackage::verify($supplement, 19);
    check($supplement['companion'] === true && $supplement['heading'] === $extra['heading']
        && $supplement['hash'] !== $package['hash'], 'Режим выпуска и заголовок входят в контрольную сумму');
    foreach (['', '<img src=x>', 'Примеров Иван', 'teacher@example.org', str_repeat('а', 500)] as $heading) {
        rejects(fn() => PublicationEditorialPackage::prepare($row, ['heading' => $heading] + $extra),
            'У самостоятельной статьи должен быть безопасный отдельный заголовок');
    }
    foreach (['heading' => 'Подмена заголовка', 'companion' => false] as $field => $replacement) {
        rejects(fn() => PublicationEditorialPackage::verify([$field => $replacement] + $supplement, 19),
            'Подмена данных редакционной статьи после проверки запрещена');
    }
    check(!file_exists($root . $package['cover']) && str_contains($package['html'], '<figure class="pub-inline-img">')
        && str_contains($package['html'], 'loading="lazy"') && str_contains($package['html'], '<td colspan="2">'),
        'Закрытый комплект до выпуска не создаёт публичных файлов и сохраняет таблицу');
    foreach ([
        'Разметка' => ['html' => '<h2 onclick="bad()">Тема</h2><!--illustration-->'],
        'Ссылка' => ['html' => '<a href="javascript:bad()">Тема</a><!--illustration-->'],
        'Подмена картинки' => ['html' => '<p>Тема</p><img src="/fake"><!--illustration-->'],
        'Нет иллюстрации' => ['html' => '<p>Тема</p>'],
        'Две иллюстрации' => ['html' => $result['html'] . '<!--illustration-->'],
        'Метка внутри параграфа' => ['html' => '<p>Тема<!--illustration--></p>'],
        'Размер обложки' => ['cover' => $result['inline']],
        'Ложный WebP' => ['cover' => base64_encode('not webp')],
        'Лишние байты' => ['inline' => base64_encode(base64_decode($result['inline']) . 'bad')],
        'Скрытые метаданные' => ['inline' => base64_encode(str_replace('VP8L', 'EXIF', base64_decode($result['inline'])))],
        'Битые данные WebP' => ['inline' => base64_encode(substr_replace(base64_decode($result['inline']), 'X', 20, 1))],
        'Неверный вердикт' => ['passed' => 'false'],
        'Отсутствует alt' => ['inline_alt' => ''],
    ] as $test => $change) {
        rejects(fn() => PublicationEditorialPackage::prepare($row, $change + $result), 'Отказ — ' . $test);
    }
    rejects(fn() => PublicationEditorialPackage::verify($package, 20), 'Запрет подмены номера публикации');
    rejects(fn() => PublicationEditorialPackage::verify(['review' => 'Новый отчёт'] + $package, 19), 'Проверка хеша версии');
    rejects(fn() => PublicationEditorialPackage::publish(['cover' => '/../cover.webp'] + $package), 'Запрет выхода из каталога');
    mkdir($root . '/assets/images/blog', 0755, true);
    $canvas = imagecreatetruecolor(1200, 675);
    foreach (['imagejpeg' => 'sample.jpg', 'imagepng' => 'sample.png'] as $encode => $example) {
        $path = '/assets/images/blog/' . $example;
        $encode($canvas, $root . $path);
        file_put_contents($root . $path, 'private', FILE_APPEND);
        $old = PublicationEditorialPackage::input(['cover_image_url' => $path] + $row);
        $bytes = base64_decode($old['cover'], true);
        check(getimagesizefromstring($bytes)[2] === IMAGETYPE_JPEG && !str_contains($bytes, 'private'),
            'Исходник без метаданных — ' . $example);
    }
    $legacy = '/uploads/publications/2026/12/example_img_12345678.jpeg';
    mkdir(dirname($root . $legacy), 0700, true);
    imagejpeg($canvas, $root . $legacy);
    $old = PublicationEditorialPackage::input(['cover_image_url' => $legacy] + $row);
    check(getimagesizefromstring(base64_decode($old['cover'], true))[2] === IMAGETYPE_JPEG,
        'Поддерживается путь обложки YandexART');
    symlink($root . '/config', $root . '/assets/images/blog/journal');
    rejects(fn() => PublicationEditorialPackage::publish($package), 'Запрет публикации по символической ссылке');
    unlink($root . '/assets/images/blog/journal');
    PublicationEditorialPackage::publish($package);
    PublicationEditorialPackage::publish($package);
    foreach (['cover', 'inline'] as $name) {
        $file = $root . $package[$name];
        check(hash_file('sha256', $file) === basename($file, '.webp'), 'Повторное размещение безопасно для ' . $name);
    }
    $stored = PublicationEditorialPackage::input(['cover_image_url' => $package['cover'], 'content' => $package['html']] + $row);
    check($stored['cover'] && $stored['inline'] && !str_contains($stored['html'], '<img'), 'Исходные изображения доступны для проверки качества');
    file_put_contents($root . $package['inline'], 'changed');
    rejects(fn() => PublicationEditorialPackage::publish($package), 'Не перезаписываем существующий чужой файл');
} finally {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $item) {
        if ($item->isLink() || $item->isFile()) { unlink($item->getPathname()); }
        else { rmdir($item->getPathname()); }
    }
    rmdir($root);
}
