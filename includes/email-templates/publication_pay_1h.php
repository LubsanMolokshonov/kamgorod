<?php
require_once __DIR__ . '/../group-pricing.php';
$title = trim($publication_title);
$price = groupFormatMoney((float)$certificate_price) . ' ₽';
if (!empty($h06Preview)) {
    $email_subject = 'Проверьте свидетельство о публикации';
    $intro = 'Работа опубликована бесплатно. Проверьте свидетельство перед оплатой.';
    $details = "Откройте образец к работе «{$title}». Если нужно, исправьте ФИО и место работы. Просмотр бесплатный. Само свидетельство стоит {$price}. Итоговую сумму заказа вы увидите в корзине.";
    $action = "Посмотреть за {$price}";
    $actionUrl = $certificate_url;
} else {
    $email_subject = 'Заказ на свидетельство о публикации';
    $intro = "Работа «{$title}» опубликована бесплатно. В корзине остался заказ на свидетельство.";
    $details = "Стоимость свидетельства — {$price}. Проверьте состав и итоговую сумму заказа с учётом скидок в корзине.";
    $action = 'Проверить заказ в корзине';
    $actionUrl = $cabinet_url;
}
$details .= ' Если деньги уже списаны, не платите повторно. Ответьте на это письмо, и мы проверим статус.';
require __DIR__ . '/publication_message.php';
