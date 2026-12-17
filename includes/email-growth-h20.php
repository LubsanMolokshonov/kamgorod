<?php
if (!isset($h20, $db)) return;
?>
<h1>Групповая заявка №<?= htmlspecialchars(substr($h20['batch'], 0, 8), ENT_QUOTES, 'UTF-8') ?></h1>
<p><?= htmlspecialchars($h20['title'], ENT_QUOTES, 'UTF-8') ?></p>
<section class="price-summary" aria-label="Состояние группы">
    <div class="summary-row"><span>Участников</span><strong><?= (int)$h20['size'] ?></strong></div>
    <div class="summary-row"><span>Оплачено или выдано</span><strong><?= (int)$h20['paid'] ?> из <?= (int)$h20['size'] ?></strong></div>
    <?php if ($h20['paid'] === $h20['size']): ?>
        <p>Повторно платить не нужно. <a href="/kabinet/">Проверить готовность дипломов</a></p>
    <?php elseif ($h20['missing']): ?>
        <p>Перед оплатой нужно заполнить пропуски в заявке.</p>
        <ul>
            <?php foreach ($h20['missing'] as $label => $numbers): ?>
                <li><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?> — строки <?= implode(', ', array_map('intval', $numbers)) ?></li>
            <?php endforeach; ?>
        </ul>
        <p>Сообщите поддержке номер заявки и номера строк.</p>
    <?php elseif ($openOrders): ?>
        <p>По этой группе уже есть заказ. Проверьте его ниже.</p>
    <?php elseif ($h20['restore']): ?>
        <p>В корзине не хватает дипломов этой группы (<?= count($h20['restore']) ?> шт.). Верните их, чтобы проверить общую сумму.</p>
        <form method="post" action="/korzina/?h20_group=<?= htmlspecialchars($h20['batch'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
            <button type="submit" class="btn btn-primary" name="h20_restore" value="1">Вернуть дипломы в корзину</button>
        </form>
    <?php elseif ($isEmpty): ?>
        <p>Состав корзины изменился или часть группы уже входит в другой заказ. Проверьте позиции в общей корзине.</p>
    <?php else: ?>
        <p>Обязательные поля заполнены. В заказ войдут только дипломы этой группы
            (<?= (int)($h20['size'] - $h20['paid']) ?> шт.).</p>
    <?php endif; ?>
</section>
<p>Ссылка откроется в этом браузере или после входа в кабинет организатора.</p>
<p><a id="h20-link" href="/korzina/?h20_group=<?= htmlspecialchars($h20['batch'], ENT_QUOTES, 'UTF-8') ?>">Ссылка на заявку</a>
    · <a href="/korzina/">Вся корзина</a></p>
<script>
(() => {
    const link = document.getElementById('h20-link');
    if (!navigator.clipboard?.writeText) return;
    link.textContent = 'Скопировать ссылку на заявку';
    link.addEventListener('click', async event => {
        event.preventDefault();
        try {
            await navigator.clipboard.writeText(link.href);
            link.textContent = 'Ссылка скопирована';
        } catch {
            link.textContent = 'Скопируйте ссылку из адресной строки';
        }
    });
})();
</script>
<?php
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    EmailGrowthExperiment::event($db, 20, $h20['owner'], 'shown', $h20['entity']);
}
