<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

const SITE_URL = 'https://portal.example.test';
const PUBLIC_SITE_NAME = 'ФГОС-практикум';
require_once __DIR__ . '/../includes/webinar-schema-helper.php';
require_once __DIR__ . '/../includes/document-terms.php';

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) throw new RuntimeException($message);
    ++$checks;
};

$now = new DateTimeImmutable('2026-12-14T06:00:00Z');
$url = SITE_URL . '/vebinar/primer/';
$sample = [
    'title' => 'Пример', 'short_description' => 'Разбор заданий',
    'status' => Webinar::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-14 10:00:00',
    'duration_minutes' => 60, 'is_free' => 1, 'certificate_price' => 280,
    'broadcast_url' => 'https://private.example.test/meeting',
    'video_url' => 'https://private.example.test/video',
];
$schema = static fn(array $changes) => buildWebinarJsonLd(
    array_replace($sample, $changes), $url, SITE_URL . '/cover.jpg', $now
);
$event = $schema([]);
$check($event['@type'] === 'Event', 'Для будущего эфира нужна разметка события');
$check($event['startDate'] === '2026-12-14T10:00:00+03:00'
    && $event['endDate'] === '2026-12-14T11:00:00+03:00', 'Неверное время эфира');
$check($event['organizer']['name'] === PUBLIC_SITE_NAME, 'Название организатора');
$check($event['offers']['price'] === 0 && $event['offers']['url'] === $url . '#registration-form'
    && $event['location']['url'] === $event['offers']['url'], 'Цена участия и адрес регистрации');
$check(!isset($schema(['is_free' => 0])['offers']), 'Нельзя придумывать цену платного участия');
$check($schema(['status' => Webinar::STATUS_LIVE, 'scheduled_at' => '2026-12-14 08:15:00'])['@type'] === 'Event', 'Текущий эфир');
foreach ([
    ['scheduled_at' => '2026-11-31 16:00:00'],
    ['scheduled_at' => '2026-12-13 12:00:00'],
    ['scheduled_at' => null],
    ['status' => Webinar::STATUS_LIVE, 'scheduled_at' => '2026-12-14 08:00:00'],
    ['status' => Webinar::STATUS_COMPLETED, 'video_url' => ''],
] as $case) {
    $archive = $schema($case);
    $check($archive['@type'] === 'WebPage' && !isset($archive['startDate']) && !isset($archive['offers']),
        'В архиве нельзя анонсировать эфир');
}
foreach ([Webinar::STATUS_AUTOWEBINAR => 'Видеолекция', Webinar::STATUS_COMPLETED => 'Запись вебинара'] as $status => $label) {
    $lesson = $schema(['status' => $status, 'speaker_name' => 'Спикер']);
    $check($lesson['@type'] === 'LearningResource' && $lesson['learningResourceType'] === $label, 'Тип материала');
    $check($lesson['provider']['name'] === PUBLIC_SITE_NAME && $lesson['creator']['name'] === 'Спикер', 'Авторство');
    $check(!isset($lesson['startDate']) && !isset($lesson['offers']) && !isset($lesson['sku']), 'У записи нет анонса и товарной позиции');
    $check(!str_contains(json_encode([$event, $lesson], JSON_THROW_ON_ERROR), 'private.example.test'), 'В разметке закрытый адрес');
}
foreach (['', 'broken', 'https://clck.ru/3Tm8iG?ref=test'] as $address) {
    $row = ['status' => Webinar::STATUS_AUTOWEBINAR, 'video_url' => $address];
    $check(!lectureRecordingAvailable($row) && webinarFormat($row, $now)['type'] === 'lecture',
        'Сбой просмотра не должен закрыть регистрацию на видеолекцию');
}
$check(lectureRecordingAvailable($sample), 'Восстановленная ссылка');
$check(documentOfferLabel(280, false, false) === '280 ₽', 'Цена без подписки');
$check(documentOfferLabel(280, false, true) === 'по подписке', 'Разовая оплата отключена');
foreach ([true, false] as $subscriptionOnly) {
    $check(documentOfferLabel(280, true, $subscriptionOnly) === 'входит в вашу подписку', 'Повторный платёж подписчика');
}

// Исторический анонс в базе. Файл миграции читаем только как текст.
$source = file_get_contents(__DIR__ . '/../database/migrations/101_add_kriterialnoe_ocenivanie_webinar.sql');
$check(preg_match("~'(<h3>О чём вебинар.*?</ul>)',\s*'(Бесплатный вебинар.*?)',~su", $source, $matches) === 1, 'Текст эфира');
$old = ['status'=>'videolecture', 'slug'=>'kriterialnoe-ocenivanie-7-instrumentov',
    'description'=>$matches[1], 'short_description'=>$matches[2]];
$copy = lecturePublicCopy($old);
$check(!str_contains(implode(' ', $copy), '85%') && !str_contains($copy['description'], 'спикер разберёт'), 'Устаревший анонс');
$check(substr_count(explode('</ul>', $copy['description'])[0], '<li>') === 7, 'Семь пунктов программы');
$old['description'] = 'Новая программа';
$old['short_description'] = 'Новый анонс';
$check(lecturePublicCopy($old) === $old, 'Сохранение правок через админку');
$live = ['status'=>'scheduled', 'short_description'=>'Бесплатный вебинар для учителей'];
$check(lecturePublicCopy($live) === $live, 'Сохранение будущего эфира');
$live['status'] = 'videolecture';
$check(lecturePublicCopy($live)['short_description'] === 'Видеолекция для учителей', 'Смена формата');

echo "Пройдено проверок вебинаров — $checks.\n";
