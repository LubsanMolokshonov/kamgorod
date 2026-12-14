<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

/** Доступность по данным карточки. Проверку самого видео выполняем до сохранения нового адреса. */
function lectureRecordingAvailable(array $webinar): bool
{
    $url = trim((string)($webinar['video_url'] ?? ''));
    if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url, PHP_URL_SCHEME) ?? ''), ['https', 'http'], true)) {
        return false;
    }

    // 14.12.2026 сокращатель заблокировал переход на запись о критериальном оценивании.
    // После замены ссылки в карточке доступ вернётся без изменения кода.
    return !(strtolower(parse_url($url, PHP_URL_HOST) ?? '') === 'clck.ru'
        && trim(parse_url($url, PHP_URL_PATH) ?? '', '/') === '3Tm8iG');
}
