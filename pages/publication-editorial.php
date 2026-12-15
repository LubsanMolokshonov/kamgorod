<?php
declare(strict_types=1);

// Старые ссылки из кабинета закрыты для всех версий и изображений.
http_response_code(404);
header('Cache-Control: private, no-store');
header('Content-Type: text/plain; charset=UTF-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');
exit('Страница не найдена.');
