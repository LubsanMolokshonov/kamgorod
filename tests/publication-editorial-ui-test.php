<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/publication-editorial-preview.php';
require_once __DIR__ . '/../includes/publication-editorial-consent.php';

function checkEditorialUI(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$job = [
    'id' => 42, 'publication_id' => 501, 'user_id' => 89, 'status' => 'waiting_consent',
    'package_hash' => hash('sha256', 'версия'), 'title' => 'Игровой урок <тест>',
];
checkEditorialUI(editorialCanPreview($job, 89, false), 'Владелец видит статью для согласования');
checkEditorialUI(!editorialCanPreview($job, 90, false), 'Другой пользователь не видит статью');
checkEditorialUI(!editorialCanPreview($job, null, false), 'Гость не видит статью');
checkEditorialUI(!editorialCanPreview(['package_hash' => ''] + $job, 89, false), 'Без пакета нет согласия');
foreach (PublicationEditorial::STATUSES as $status) {
    $old = ['status' => $status] + $job;
    checkEditorialUI(editorialCanPreview($old, null, true), 'Редактор видит статус задания');
    checkEditorialUI(editorialCanPreview($old, 89, false) === ($status === 'waiting_consent'),
        'Автор согласует только ожидающую версию');
}
$preview = [
    'original' => '<p>Задание</p><p>&lt;макет&gt;</p><img src="https://example.test/x">',
    'html' => '<h2>Учимся объяснять</h2><p onclick="test()">Обозначьте <u>правила</u>.</p>'
        . '<figure class="pub-inline-img"><img src="/private/inline.webp"></figure>'
        . '<img src="https://example.test/x"><script>danger()</script>'
        . '<a href="javascript:run()">Далее</a><a href="/news/">Новости</a>'
        . '<table><tr><th colspan="2">За урок</th></tr></table>',
    'cover' => '/private/cover.webp', 'inline' => '/private/inline.webp',
    'annotation' => 'Памятка педагогу.', 'review' => 'Служебное заключение',
    'cover_alt' => 'Учитель у доски', 'inline_alt' => 'Рисунок «Мой дом»',
];
ob_start();
editorialRenderPreview($job, $preview, false);
$page = ob_get_clean();
checkEditorialUI(str_contains($page, "Задание\n&lt;макет&gt;"), 'Исходник выводится как текст');
checkEditorialUI(str_contains($page, 'Игровой урок &lt;тест&gt;'), 'Заголовок экранирован');
checkEditorialUI(str_contains($page, 'colspan="2"') && str_contains($page, '<u>правила</u>')
    && str_contains($page, 'href="/news/"'), 'Сохранена семантика содержимого');
checkEditorialUI(!preg_match('~example\.test|/private/|javascript:|<script|onclick|Служебное~', $page),
    'Владелец не получает активный HTML, служебные поля и открытые пути изображений');
foreach (['cover', 'inline'] as $image) {
    checkEditorialUI(substr_count($page, '?id=42&amp;v=' . $job['package_hash'] . '&amp;image=' . $image) === 1,
        'Путь к каждому изображению привязан к версии и проверяемой сессии');
}
ob_start();
editorialRenderPreview($job, $preview, true);
checkEditorialUI(str_contains(ob_get_clean(), 'Служебное заключение'), 'Редактор видит отчёт');

$db = new PDO('sqlite::memory:');
$consentForm = static function (PDO $db): string {
    ob_start();
    renderPublicationEditorialConsent($db);
    return trim(ob_get_clean());
};
checkEditorialUI($consentForm($db) === '', 'До миграции форма не собирает согласие');
foreach (['settings','jobs','consents','revisions','excluded'] as $table) {
    $db->exec("CREATE TABLE publication_editorial_{$table} (id INTEGER)");
}
$db->exec('INSERT INTO publication_editorial_settings VALUES (1)');
session_start();
$_SESSION = ['user_id' => 89, 'user_email' => 'fake@example.test'];
$guest = $consentForm($db);
checkEditorialUI(!str_contains($guest, 'name="editorial_consent"') && str_contains($guest, 'личном кабинете'),
    'Для неподтверждённого автора доступно согласование в кабинете');
// Эти вызовы не должны даже обращаться к таблице publications, которой пока нет.
recordPublicationEditorialConsent($db, 501, 89, PublicationEditorial::CONSENT_VERSION);
restoreVerifiedAccount(['id' => 87, 'email' => 'other@example.test']);
recordPublicationEditorialConsent($db, 501, 89, PublicationEditorial::CONSENT_VERSION);
restoreVerifiedAccount(['id' => 89, 'email' => 'owner@example.test']);
recordPublicationEditorialConsent($db, 501, 89, 'устаревшая версия');
$form = $consentForm($db);
checkEditorialUI(str_contains($form, 'value="' . PublicationEditorial::CONSENT_VERSION . '"')
    && str_contains($form, 'name="editorial_consent"') && !preg_match('/\b(?:required|checked)\b/', $form),
    'Согласие необязательно и привязано к версии условий');

$db->exec("CREATE TABLE publication_types (id INTEGER, slug TEXT);
    INSERT INTO publication_types VALUES (1,'article');
    CREATE TABLE publications (id INTEGER, user_id INTEGER, source TEXT, status TEXT, publication_type_id INTEGER,
        slug TEXT, redirect_to_slug TEXT);
    INSERT INTO publications VALUES (501,89,'generator','published',1,'one',''),(502,89,'upload','pending',1,'two','');
    DROP TABLE publication_editorial_consents;
    CREATE TABLE publication_editorial_consents (publication_id INTEGER, user_id INTEGER, terms_version TEXT,
        generation INTEGER, input_hash TEXT, package_hash TEXT, accepted_at TEXT)");
foreach ([501, 502] as $id) recordPublicationEditorialConsent($db, $id, 89, PublicationEditorial::CONSENT_VERSION);
checkEditorialUI((int)$db->query('SELECT COUNT(*) FROM publication_editorial_consents WHERE user_id=89')->fetchColumn() === 2,
    'Согласие проверенного владельца сохраняется для обеих форм');
session_destroy();
echo "OK: права предпросмотра, разметка, изображения, согласие\n";
