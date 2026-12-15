<?php
require_once __DIR__ . '/../classes/PublicationEditorial.php';
require_once __DIR__ . '/account-auth.php';

/** Указанный при отправке email сам по себе не подтверждает согласие владельца. */
function recordPublicationEditorialConsent(PDO $db, int $publicationId, int $userId, mixed $version): void
{
    if ($version === PublicationEditorial::CONSENT_VERSION && verifiedAccountId($db) === $userId) {
        (new PublicationEditorial($db))->recordConsent($publicationId, $userId);
    }
}

function renderPublicationEditorialConsent(PDO $db): void
{
    if (!(new PublicationEditorial($db))->enabled()) return;
    $verified = verifiedAccountId($db) !== null;
    ?>
<?php if ($verified): ?>
<label class="rd-form-agreement">
  <input type="checkbox" name="editorial_consent" id="editorialConsent" autocomplete="off"
         value="<?= htmlspecialchars(PublicationEditorial::CONSENT_VERSION, ENT_QUOTES, 'UTF-8') ?>">
  <span>Разрешаю редакции с помощью ИИ отредактировать текст и аннотацию без изменения смысла,
    добавить обложку и иллюстрацию и автоматически обновить эту статью в журнале.
    <br>Без этой отметки вы сможете сначала посмотреть и одобрить новую версию в личном кабинете.</span>
</label>
<?php endif; ?>
<p id="editorialCabinetNote" <?= $verified ? 'hidden' : '' ?>>
  После публикации редакция может подготовить новую версию с помощью ИИ.
  Чтобы разрешить обновление текста и добавление иллюстраций, подтвердите версию в личном кабинете автора.
</p>
    <?php
}
