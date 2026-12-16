<?php
$email_subject = 'Где найти свидетельство о публикации';
$title = trim($publication_title);
$intro = "Напоминаю, где найти форму свидетельства для работы «{$title}».";
$details = 'Если документ понадобится позже, откройте свою публикацию в личном кабинете и выберите «Оформить свидетельство». Сама публикация останется доступной.';
if (empty($subscription_only)) {
    require_once __DIR__ . '/../group-pricing.php';
    $details .= ' Стоимость свидетельства — ' . groupFormatMoney((float)$certificate_price) . ' ₽.';
}
$action = 'Открыть форму свидетельства';
$actionUrl = $certificate_url;
require __DIR__ . '/publication_message.php';
