<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/seo-editorial.php';
$message = '';
$path = is_string($_REQUEST['path'] ?? null) ? $_REQUEST['path'] : '/';
$validPath = static fn($p) => preg_match('~^/(?:[a-z0-9-]+/)*$~D', $p) && strlen($p) <= 500 && !preg_match('~^/(admin|api|ajax|opublikovat|sertifikat-publikacii)/~', $p);
if (!$validPath($path)) { http_response_code(400); die('Некорректный публичный путь'); }
// Версия текста для подтверждения сверки. Открытая форма не может подписать новую редакцию по старому хешу.
$document = seoReviewDocument($db, $path);
$isUserArticle = str_starts_with($path, '/publikaciya/');
$published = seoPublicationTime($document['published_at'] ?? null);
$firstUpdateDay = $published ? (new DateTimeImmutable($published))->modify('+1 day')->format('Y-m-d') : null;
$today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('Y-m-d');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken($_POST['csrf_token'] ?? '')) { http_response_code(403); die('Ошибка CSRF'); }
    try {
        $values = [];
        foreach (['meta_title','seo_h1','meta_description','intro_text'] as $field) {
            if (!is_string($_POST[$field] ?? null)) throw new InvalidArgumentException('Некорректное поле');
            $values[$field] = trim($_POST[$field]);
            if (mb_strlen($values[$field]) > ($field === 'intro_text' ? 10000 : 500)) throw new InvalidArgumentException('Слишком длинное поле');
        }
        // Поддерживаем отправку старой формы до обновления открытых в браузере вкладок.
        $editorial = isset($_POST['editorial_json'])
            ? json_decode($_POST['editorial_json'], true, 16, JSON_THROW_ON_ERROR)
            : seoEditorialForm($_POST['editorial'] ?? []);

        if (!is_array($editorial)) throw new InvalidArgumentException('Нужен объект JSON');
        $allowed = ['author_name','author_url','author_role','author_type','editor_name','editor_url','editor_role','editor_type','content_updated_at','reviewed_at','review_scope','review_sha256','sources'];
        if (array_diff(array_keys($editorial), $allowed)) throw new InvalidArgumentException('Неизвестное редакционное поле');
        foreach ($editorial as $key => $value) {
            if ($key === 'sources') {
                if (!is_array($value) || count($value)>30) throw new InvalidArgumentException('Некорректные источники');
                foreach ($value as $url) if (!is_string($url) || !seoPublicSource($url)) throw new InvalidArgumentException('Некорректный URL источника');
            } elseif (!is_string($value) || mb_strlen($value)>1000) throw new InvalidArgumentException('Некорректное редакционное поле');
            elseif (str_ends_with($key,'_url') && !preg_match('~^/(?:avtor/[1-9][0-9]*|team|redakciya)/$~D',$value)) throw new InvalidArgumentException('Ссылка должна вести на профиль автора, команду или редакцию');
            elseif (str_ends_with($key,'_type') && !in_array($value,['Person','Organization'],true)) throw new InvalidArgumentException('Тип должен быть Person или Organization');
            elseif (str_ends_with($key,'_at') && !seoEditorialDate($value)) throw new InvalidArgumentException('Некорректная дата');
        }
        foreach (['author','editor'] as $role) if (!empty($editorial[$role.'_name']) !== !empty($editorial[$role.'_url'])) throw new InvalidArgumentException('Укажите имя и ссылку вместе');
        if ($isUserArticle && array_intersect(array_keys($editorial),['author_name','author_url','author_role','author_type'])) throw new InvalidArgumentException('Укажите только редактора. Автор пользовательской статьи берётся из исходной публикации.');
        foreach (['author_url','editor_url'] as $field) {
            if (!empty($editorial[$field]) && preg_match('~^/avtor/([1-9][0-9]*)/?$~D',$editorial[$field],$match)) {
                $q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([(int)$match[1]]);
                if(!$q->fetchColumn())throw new InvalidArgumentException('Профиль автора не найден');
            } elseif (in_array($editorial[$field] ?? '', ['/team/', '/redakciya/'], true)) {
                $editorial[str_replace('_url', '_type', $field)] = 'Organization';
            }
        }
        seoValidateReview($editorial, $document);
        $values['editorial_json'] = json_encode($editorial, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $values['index_catalog'] = isset($_POST['index_catalog']) && $values['intro_text'] !== '' ? 1 : 0;
        $db->beginTransaction();
        $q=$db->prepare('SELECT * FROM seo_page_overrides WHERE path = ? FOR UPDATE');$q->execute([$path]);$old=$q->fetch(PDO::FETCH_ASSOC) ?: null;
        $q=$db->prepare('INSERT INTO seo_page_history (path,old_values,new_values) VALUES (?,?,?)');$q->execute([$path,$old ? json_encode($old,JSON_UNESCAPED_UNICODE) : null,json_encode($values,JSON_UNESCAPED_UNICODE)]);
        $q=$db->prepare('INSERT INTO seo_page_overrides (path,meta_title,seo_h1,meta_description,intro_text,editorial_json,index_catalog) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE meta_title=VALUES(meta_title),seo_h1=VALUES(seo_h1),meta_description=VALUES(meta_description),intro_text=VALUES(intro_text),editorial_json=VALUES(editorial_json),index_catalog=VALUES(index_catalog)');
        $q->execute([$path,...array_values($values)]);$db->commit();
        header('Location: /admin/seo.php?path='.rawurlencode($path).'&saved=1');exit;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($e instanceof InvalidArgumentException || $e instanceof JsonException) {
            $message = 'Не сохранено. ' . $e->getMessage();
        } else {
            error_log('Ошибка сохранения SEO-полей: ' . $e->getCode());
            $message = 'Не удалось сохранить изменения. Повторите попытку позже.';
        }
    }
}
$data=seoPageData($db,$path);$pageTitle='SEO и редакционные сведения';
$additionalCSS = ['/assets/css/admin-seo.css?v=' . filemtime(__DIR__ . '/../assets/css/admin-seo.css')];
// Показываем редактору и устаревшие поля. Снять старую отметку или подтвердить новую версию нужно явно.
$fields = json_decode($data['editorial_json'] ?? '{}', true);
if (!is_array($fields)) $fields = [];
$fields['sources'] = implode("\n", array_filter((array)($fields['sources'] ?? []), 'is_string'));
if ($message) {
    foreach (['meta_title','seo_h1','meta_description','intro_text'] as $name) {
        if (is_string($_POST[$name] ?? null)) $data[$name] = $_POST[$name];
    }
    $data['index_catalog'] = isset($_POST['index_catalog']);
    if (is_array($_POST['editorial'] ?? null)) $fields = array_filter($_POST['editorial'], 'is_string');
}
$esc=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
include __DIR__.'/includes/header.php';
?>
<div class="seo-edit">
<h1>SEO и редакционные сведения</h1>
<p>Изменения не затрагивают названия в дипломах и свидетельствах. Указывайте только подтверждённые сведения. Очистите поле для возврата к заголовку шаблона.</p>
<?php if($message): ?><p role="alert"><?= $esc($message) ?></p><?php endif; ?>
<?php if(isset($_GET['saved'])): ?><p role="status">Сохранено. Предыдущие значения записаны в историю.</p><?php endif; ?>
<form method="get" class="form-group seo-path"><label>Путь страницы <input class="form-control" name="path" value="<?= $esc($path) ?>"></label><button class="btn btn-primary">Открыть</button></form>
<form method="post" class="admin-form content-card">
<input type="hidden" name="csrf_token" value="<?= $esc(generateCSRFToken()) ?>"><input type="hidden" name="path" value="<?= $esc($path) ?>">
<?php foreach(['meta_title'=>'Title','seo_h1'=>'H1','meta_description'=>'Description','intro_text'=>'Вступление по теме страницы'] as $key=>$label): ?>
<div class="form-group"><label><?= $label ?><textarea class="form-control" name="<?= $key ?>" rows="3"><?= $esc($data[$key]??'') ?></textarea></label></div>
<?php endforeach; ?>
<label><input type="checkbox" name="index_catalog" <?= !empty($data['index_catalog'])?'checked':'' ?>> Самостоятельная посадочная каталога (только с релевантной выдачей и вступлением)</label>
<h2>Редакционные сведения</h2>
<p>В блоге без персональной подписи отображается редакция ФГОС-практикума. Допустимые ссылки на профиль — /avtor/123/, /team/ или /redakciya/.</p>
<?php foreach (['author' => 'Автор или составитель', 'editor' => 'Редактор'] as $key => $role):
    if (($isUserArticle && $key === 'author') || (!$document && $key === 'editor')) continue; ?>
<fieldset class="form-group">
  <legend><?= $role ?></legend>
  <?php foreach (['name' => 'Имя или организация', 'role' => 'Должность или специализация', 'url' => 'Ссылка на профиль'] as $part => $label):
      $name = $key . '_' . $part; ?>
    <label><?= $label ?><input class="form-control" name="editorial[<?= $name ?>]" value="<?= $esc($fields[$name] ?? '') ?>" maxlength="1000"></label>
  <?php endforeach; ?>
  <label>Тип профиля
    <select class="form-control" name="editorial[<?= $key ?>_type]">
      <option value="Person">Человек</option>
      <option value="Organization" <?= ($fields[$key.'_type'] ?? '') === 'Organization' ? 'selected' : '' ?>>Организация</option>
    </select>
  </label>
</fieldset>
<?php endforeach; ?>
<?php foreach (['content_updated_at'=>'Дата содержательного обновления', 'reviewed_at'=>'Дата проверки редактором'] as $key=>$label):
    if (!$document && $key === 'reviewed_at') continue; ?>
  <div class="form-group"><label><?= $label ?>
    <input type="date" class="form-control" name="editorial[<?= $key ?>]" value="<?= $esc($fields[$key] ?? '') ?>"
           max="<?= $today ?>" <?php if ($firstUpdateDay && $key==='content_updated_at'): ?>min="<?= $firstUpdateDay ?>"<?php endif; ?>>
  </label></div>
<?php endforeach; ?>
<?php if ($document): ?>
<div class="form-group"><label>Что проверил редактор
  <textarea class="form-control" name="editorial[review_scope]" rows="3" maxlength="1000"><?= $esc($fields['review_scope'] ?? '') ?></textarea>
</label></div>
<p>Для проверки от имени редакции укажите «Редакция ФГОС-практикума» и /redakciya/. После сверки текста скопируйте его текущий хеш в поле ниже.</p>
<p><code><?= seoReviewHash($document) ?></code></p>
<div class="form-group"><label>Хеш проверенной версии
  <input class="form-control" name="editorial[review_sha256]" value="<?= $esc($fields['review_sha256'] ?? '') ?>" maxlength="64" pattern="[a-f0-9]{64}">
</label></div>
<p>При изменении текста отметка исчезнет с сайта. Чтобы снять её вручную, очистите данные редактора, дату и описание проверки, а также хеш.</p>
<?php endif; ?>
<div class="form-group"><label>Открытые первоисточники, по одному адресу в строке
  <textarea class="form-control" name="editorial[sources]" rows="5"><?= $esc($fields['sources'] ?? '') ?></textarea>
</label>
<p>До 30 ссылок. Список заменит источники из проверенного комплекта статьи. Оставьте поле пустым, чтобы использовать комплект.</p></div>
<button class="btn btn-primary">Сохранить</button></form>
</div>
<?php include __DIR__.'/includes/footer.php'; ?>
