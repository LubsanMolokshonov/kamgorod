<?php
$email_subject = 'Ваша работа опубликована в журнале';
$title = trim($publication_title);
$intro = "В журнале опубликована ваша работа «{$title}».";
$details = 'Если вам нужно именное свидетельство для портфолио, проверьте данные автора и выберите образец. Публикация остаётся доступной и без свидетельства.';
if (empty($subscription_only)) {
    require_once __DIR__ . '/../group-pricing.php';
    $details .= ' Стоимость свидетельства — ' . groupFormatMoney((float)$certificate_price) . ' ₽.';
}
$action = 'Оформить свидетельство';
$actionUrl = $certificate_url;
require __DIR__ . '/publication_message.php';
