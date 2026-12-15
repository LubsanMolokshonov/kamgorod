<?php
// HTML редакции прошёл проверку PublicationEditorialPackage и привязан к этой публикации.
if (empty($companion)) return;
?>
<article class="pub-article pub-companion" aria-labelledby="companion-title">
  <div class="pub-companion-head">
    <span class="pub-type">Материал редакции</span>
    <a href="#teacher-publication">К статье педагога <span aria-hidden="true">↓</span></a>
  </div>
  <img class="pub-cover" src="<?= htmlspecialchars($companion['cover'], ENT_QUOTES, 'UTF-8') ?>"
       alt="<?= htmlspecialchars($companion['cover_alt'], ENT_QUOTES, 'UTF-8') ?>"
       width="1200" height="675" loading="eager">
  <h2 id="companion-title"><?= htmlspecialchars($companion['heading'], ENT_QUOTES, 'UTF-8') ?></h2>
  <p class="pub-companion-lead"><?= htmlspecialchars($companion['annotation'], ENT_QUOTES, 'UTF-8') ?></p>
  <div class="pub-body"><?= $companion['html'] ?></div>
</article>
