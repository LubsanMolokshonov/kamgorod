<?php
$email_subject = 'Как повторно отправить работу в журнал';
$title = trim($publication_title);
$intro = "Работа «{$title}» не прошла проверку в журнале.";
$details = 'Вы можете доработать материал и повторно отправить его на проверку. Если остались вопросы, ответьте на это письмо.';
if (!empty($moderation_comment)) {
    $intro .= ' ' . trim($moderation_comment);
}
$action = 'Отправить работу на проверку';
$actionUrl = $submit_url;
require __DIR__ . '/publication_message.php';
