<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

function renderTestCompanion(?array $companion): string
{
    ob_start();
    require __DIR__ . '/../includes/publication-companion.php';
    return ob_get_clean();
}

if (renderTestCompanion(null) !== '') throw new RuntimeException('Лишняя секция у обычной статьи');
$companion = [
    'heading' => 'Занятие «Радуга» <тест>',
    'annotation' => '<script>alert(1)</script> Игра & рисунок',
    'cover' => '/assets/images/blog/journal/1/cover.webp',
    'cover_alt' => 'Пейзаж" onload="alert(1)',
    'html' => '<p>Задание</p><figure class="pub-inline-img"><img src="/inline.webp" alt="Радуга"></figure>',
];
$html = renderTestCompanion($companion);
foreach (['Материал редакции', 'href="#teacher-publication"', $companion['html'],
    'Занятие «Радуга» &lt;тест&gt;', 'Игра &amp; рисунок', 'Пейзаж&quot; onload=&quot;alert(1)'] as $required) {
    if (!str_contains($html, $required)) throw new RuntimeException('Ошибка вывода редакционной статьи');
}
if (preg_match('~<(?:h1|script)\\b|onload="|author-name~i', $html)
    || substr_count($html, 'src="' . $companion['cover'] . '"') !== 1) {
    throw new RuntimeException('Лишняя разметка, неэкранированные данные или повтор обложки');
}
echo "OK: отдельная статья редакции, ссылка на оригинал, экранирование и обложка\n";
