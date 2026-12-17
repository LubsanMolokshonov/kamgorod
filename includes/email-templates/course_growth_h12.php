<?php
/** H12. Ответ идёт на штатный Reply-To цепочки курсов. */
$name = trim($user_name ?? '');
$sender_signature = !empty($_sender_name) ? $_sender_name . ', ФГОС-практикум' : 'Команда ФГОС-практикум';
ob_start();
?>
<p>Здравствуйте<?= $name !== '' ? ', ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') : '' ?>!</p>

<p>Вы оставили заявку на курс «<?= htmlspecialchars($course_title, ENT_QUOTES, 'UTF-8') ?>».</p>

<p>Что вам важно уточнить перед оплатой — график обучения или список документов для зачисления?</p>

<p>Если важны сроки, ответьте на это письмо и укажите, к какой дате хотите закончить курс.</p>

<p>Или просто напишите в ответ «Пришлите список документов для зачисления». Сами документы отправлять не нужно.</p>

<p><a href="<?= htmlspecialchars($application_url, ENT_QUOTES, 'UTF-8') ?>">Открыть заявку в разделе «Курсы»</a></p>
<?php
$content = ob_get_clean();
include __DIR__ . '/_personal_layout.php';
