<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/lecture-recording.php';
require_once __DIR__ . '/../classes/Webinar.php';

/** Единая проверка дат для карточек, формы регистрации и разметки. */
function webinarFormat(array $webinar, DateTimeImmutable $now): array
{
    if ($webinar['status'] === Webinar::STATUS_AUTOWEBINAR) {
        return ['type' => 'lecture', 'label' => 'Видеолекция'];
    }
    if ($webinar['status'] === Webinar::STATUS_COMPLETED && lectureRecordingAvailable($webinar)) {
        return ['type' => 'recording', 'label' => 'Запись вебинара'];
    }
    $status = $webinar['status'];
    $scheduledAt = $webinar['scheduled_at'] ?? '';
    $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $scheduledAt, new DateTimeZone('Europe/Moscow'));
    $duration = (int)($webinar['duration_minutes'] ?? 0);
    $end = $start && $duration > 0 ? $start->add(new DateInterval('PT' . $duration . 'M')) : null;
    $isUpcoming = $start && $start->format('Y-m-d H:i:s') === $scheduledAt
        && (($status === Webinar::STATUS_SCHEDULED && $start > $now)
            || ($status === Webinar::STATUS_LIVE && $start <= $now && ($end !== null && $end > $now)));
    if ($isUpcoming) {
        return ['type' => 'event', 'label' => 'Вебинар', 'start' => $start, 'end' => $end];
    }
    return ['type' => 'archive', 'label' => 'Архив вебинаров'];
}


function buildWebinarJsonLd(array $webinar, string $url, string $image, DateTimeImmutable $now): array {
    $provider = ['@type' => 'Organization', 'name' => PUBLIC_SITE_NAME, 'url' => SITE_URL];
    $speaker = trim($webinar['speaker_name'] ?? '');
    $schema = [
        '@context' => 'https://schema.org',
        'inLanguage' => 'ru-RU',
        'name' => $webinar['title'],
        'description' => ($webinar['short_description'] ?? '') ?: mb_substr(strip_tags($webinar['description'] ?? ''), 0, 300),
        'url' => $url,
        'image' => $image,
        'isAccessibleForFree' => !empty($webinar['is_free']),
    ];
    $format = webinarFormat($webinar, $now);
    if ($format['type'] === 'event') {
        $start = $format['start'];
        $end = $format['end'];
        $registrationUrl = $url . '#registration-form';
        $schema += [
            '@type' => 'Event',
            'startDate' => $start->format(DATE_ATOM),
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OnlineEventAttendanceMode',
            'location' => ['@type' => 'VirtualLocation', 'url' => $registrationUrl],
            'organizer' => $provider,
        ];
        if ($end !== null) $schema['endDate'] = $end->format(DATE_ATOM);
        if ($speaker !== '') $schema['performer'] = ['@type' => 'Person', 'name' => $speaker];
        if ($schema['isAccessibleForFree']) {
            $schema['offers'] = ['@type' => 'Offer', 'price' => 0, 'priceCurrency' => 'RUB',
                'availability' => 'https://schema.org/InStock', 'url' => $registrationUrl];
        }
        return $schema;
    }

    if ($format['type'] !== 'archive') {
        $schema['@type'] = 'LearningResource';
        $schema['learningResourceType'] = $format['label'];
        $schema['provider'] = $provider;
        if ($speaker !== '') $schema['creator'] = ['@type' => 'Person', 'name' => $speaker];
    } else {
        $schema['@type'] = 'WebPage';
    }
    return $schema;
}
