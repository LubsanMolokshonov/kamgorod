<?php
/** H08. Персональное письмо с выбором одного вопроса. */
$name = trim($user_name ?? '');
$sender_signature = !empty($_sender_name) ? $_sender_name . ', ФГОС-практикум' : 'Команда ФГОС-практикум';
ob_start();
?>
<p>Здравствуйте<?= $name !== '' ? ', ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') : '' ?>!</p>

<p>Вы оставили заявку на курс «<?= htmlspecialchars($course_title, ENT_QUOTES, 'UTF-8') ?>». Что вам сейчас важно уточнить?</p>

<p>Выберите тему, чтобы открыть черновик с вопросом, или ответьте на это письмо одним словом.</p>

<p><a href="<?= htmlspecialchars($dates_question, ENT_QUOTES, 'UTF-8') ?>">Сроки</a> — когда можно начать и сколько времени займёт обучение?</p>
<p><a href="<?= htmlspecialchars($payment_question, ENT_QUOTES, 'UTF-8') ?>">Оплата</a> — какие способы доступны по моей заявке?</p>

<p>Если вопросов нет, отвечать не нужно.</p>

<p><a href="<?= htmlspecialchars($application_url, ENT_QUOTES, 'UTF-8') ?>">Открыть раздел «Курсы» в личном кабинете</a></p>
<?php
$content = ob_get_clean();
include __DIR__ . '/_personal_layout.php';
