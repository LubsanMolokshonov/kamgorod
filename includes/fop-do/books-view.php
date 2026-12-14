<?php
$sources = ['Пункт 33.1. Художественная литература' => 'https://www.consultant.ru/document/cons_doc_LAW_435832/17a3247e077f46e017222a507678a37be9c5858a/'];
$normalize = static fn(string $text) => str_replace('ё', 'е', mb_strtolower($text));
$search = $normalize($query);
$matches = array_filter($books, static fn($book) =>
    (!$age || $book[0] === $age) && (!$author || $book[1] === $author)
    && (!$genre || $book[3] === $genre) && ($search === '' || str_contains($normalize($book[2] . ' ' . $book[1]), $search))
);
?>
<section>
  <div class="fop-bar">
    <h2>Подборка для чтения <small>Найдено записей — <?= count($matches) ?></small></h2>
    <a class="fop-link" href="<?= fopPath($slug) ?>#selection">Сбросить фильтры</a>
  </div>
  <?php if (!$matches): ?>
    <p class="fop-note">Для этого сочетания ничего не нашлось. Выберите «Все авторы» или уберите один из фильтров.</p>
  <?php else: ?>
    <p class="fop-hint">Одно произведение может встречаться в нескольких группах. Иногда в программе указаны отдельные главы, переводы или обработки. Уточните их по пункту 33.1. Жанры подобраны для удобства поиска.</p>
    <table class="fop-table fop-books">
      <thead><tr><th>Название</th><th>Автор или традиция</th><th>Жанр</th><th>Возраст</th></tr></thead>
      <tbody>
        <?php foreach ($matches as [$group, $writer, $name, $kind]): ?>
          <tr><th scope="row"><?= fopEscape($name) ?></th><td><?= fopEscape($writer) ?></td><td><?= fopEscape($kind) ?></td><td><?= FOP_AGES[$group] ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <button class="fop-btn fop-light fop-more" type="button" hidden>Показать ещё</button>
  <?php endif; ?>
</section>
