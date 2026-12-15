<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/publication-editorial-preview.php';

function checkEditorialUI(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$job = [
    'id' => 42, 'publication_id' => 501, 'status' => 'review',
    'package_hash' => hash('sha256', 'версия'), 'title' => 'Игровой урок <тест>',
];
$preview = [
    'original' => '<p>Задание</p><p>&lt;макет&gt;</p><img src="https://example.test/x">',
    'html' => '<h2>Учимся объяснять</h2><p onclick="test()">Обозначьте <u>правила</u>.</p>'
        . '<figure class="pub-inline-img"><img src="/private/inline.webp"></figure>'
        . '<img src="https://example.test/x"><script>danger()</script>'
        . '<a href="javascript:run()">Далее</a><a href="/news/">Новости</a>'
        . '<table><tr><th colspan="2">За урок</th></tr></table>',
    'cover' => '/private/cover.webp', 'inline' => '/private/inline.webp',
    'annotation' => 'Памятка педагогу.', 'review' => 'Служебное заключение <script>run()</script>',
    'cover_alt' => 'Учитель у доски', 'inline_alt' => 'Рисунок «Мой дом»',
];
ob_start();
editorialRenderPreview($job, $preview);
$page = ob_get_clean();
checkEditorialUI(str_contains($page, "Задание\n&lt;макет&gt;"), 'Исходник выводится как текст');
checkEditorialUI(str_contains($page, 'Игровой урок &lt;тест&gt;'), 'Заголовок экранирован');
checkEditorialUI(str_contains($page, 'colspan="2"') && str_contains($page, '<u>правила</u>')
    && str_contains($page, 'href="/news/"'), 'Сохранена семантика содержимого');
checkEditorialUI(!preg_match('~example\.test|/private/|javascript:|<script|onclick~', $page),
    'В предпросмотре нет активного HTML и открытых путей изображений');
foreach (['cover', 'inline'] as $image) {
    checkEditorialUI(substr_count($page, '?id=42&amp;v=' . $job['package_hash'] . '&amp;image=' . $image) === 1,
        'Путь к каждому изображению привязан к версии и проверяемой сессии');
}
checkEditorialUI(str_contains($page, 'Служебное заключение &lt;script&gt;'), 'Редактор видит экранированный отчёт');

ob_start();
require __DIR__ . '/../includes/publication-editorial-notice.php';
$notice = ob_get_clean();
checkEditorialUI(str_contains($notice, 'ИИ') && str_contains($notice, 'автоматически')
    && str_contains($notice, 'текст и аннотацию') && str_contains($notice, 'обложку и иллюстрацию'),
    'В форме есть предупреждение об автоматическом обновлении с помощью ИИ');
checkEditorialUI(!preg_match('/<(?:form|input|label|button)\b/i', $notice), 'Уведомление не запрашивает согласие');
echo "OK: разметка предпросмотра, изображения, уведомление об обновлении статьи\n";
