<?php
/** Общий текст и одно действие для HTML и обычной текстовой версии. */
$footer_reason = 'Вы получили это письмо, потому что отправили материал в журнал «ФГОС-практикум»';
$sender_signature ??= 'Команда ФГОС-практикума';
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$content = '<p>Здравствуйте!</p><p>' . $escape($intro) . '</p><p>' . $escape($details) . '</p>'
    . '<p><a href="' . $escape($actionUrl) . '">' . $escape($action) . '</a></p>';
$plain_text = implode("\n\n", [
    'Здравствуйте!', $intro, $details, $action . "\n" . $actionUrl, $sender_signature,
    $footer_reason . '.', 'Отписаться от писем ' . $unsubscribe_url,
]);
require __DIR__ . '/_personal_layout.php';
