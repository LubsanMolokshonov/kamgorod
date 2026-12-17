<?php
/** Страница проверки из первого напоминания. Не подключаем аналитику к адресу с токеном. */
if (!isset($review['state'])) {
    http_response_code(404);
    exit;
}
[$heading, $message] = match ($review['state']) {
    'ready' => ['Оплата не завершена', 'Мы сохранили данные заказа. Если банк не списал деньги, можно вернуться в корзину и сверить итоговую сумму.'],
    'paid' => ['Заказ оплачен', 'Повторно платить не нужно. Проверьте документы в личном кабинете.'],
    'paid_elsewhere' => ['Нашли оплату в другом заказе', 'По крайней мере один документ уже оплачен. Не оплачивайте весь заказ повторно. Проверьте документы в личном кабинете.'],
    'refunded' => ['Платёж возвращён', 'По этому заказу оформлен возврат. Повторно платить по ссылке из письма не нужно.'],
    'processing' => ['Проверяем статус оплаты', 'Не платите повторно. Откройте ссылку из письма позже или ответьте на письмо и укажите номер заказа.'],
    'other_cart' => ['Оплата не завершена', 'В корзине есть другие документы. Мы оставили их на месте. Проверьте корзину и снова откройте ссылку из письма, когда в ней не будет других документов.'],
    'denied' => ['Нет доступа к заказу', 'Откройте ссылку из письма заново в аккаунте владельца заказа.'],
    default => ['Не удалось подтвердить состав заказа', 'Не оплачивайте заказ повторно. Ответьте на письмо с номером заказа, чтобы мы проверили его статус.'],
};
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Статус заказа | ФГОС-практикум</title>
    <style>
        .h10 { margin: 0; background: #f3f5fc; color: #202946; font: 16px/1.55 system-ui, sans-serif; }
        .h10 main { max-width: 34rem; margin: clamp(16px, 8vh, 90px) auto; padding: clamp(22px, 5vw, 44px);
            background: white; border-radius: 20px; overflow-wrap: anywhere; }
        .h10 strong { color: #233eaf; }
        .h10 h1 { font-size: clamp(24px, 5vw, 32px); line-height: 1.2; margin: 1em 0 .5em; }
        .h10 ul { padding-left: 1.25em; }
        .h10 li { margin-bottom: .5em; }
        .h10 aside { padding: 14px; border-radius: 12px; background: #fff5de; margin-bottom: 22px; }
        .h10 button, .h10 a { display: inline-block; font: inherit; font-weight: 600; padding: 12px 20px;
            border: 0; border-radius: 10px; background: #233eaf; color: white; cursor: pointer; text-decoration: none; }
        .h10 button:hover, .h10 a:hover { background: #182e89; }
    </style>
</head>
<body class="h10">
<main>
    <strong>ФГОС-практикум</strong>
    <h1><?= $heading ?></h1>
    <p><?= $message ?></p>
    <?php if ($review['state'] === 'ready'): ?>
        <strong>Заказ № <?= htmlspecialchars($review['number'], ENT_QUOTES, 'UTF-8') ?></strong>
        <ul>
            <?php foreach ($review['lines'] as $line): ?>
                <li><?= htmlspecialchars($line, ENT_QUOTES, 'UTF-8') ?></li>
            <?php endforeach; ?>
        </ul>
        <aside>Если деньги списаны или банк ещё обрабатывает платёж, не платите повторно. Ответьте на письмо с номером заказа, и мы проверим оплату.</aside>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit">Вернуться в корзину</button>
        </form>
    <?php elseif ($review['state'] === 'other_cart'): ?>
        <a href="/korzina/">Проверить корзину</a>
    <?php elseif (in_array($review['state'], ['paid', 'paid_elsewhere'], true)): ?>
        <a href="/pages/cabinet.php?tab=events">Открыть личный кабинет</a>
    <?php endif; ?>
</main>
</body>
</html>
