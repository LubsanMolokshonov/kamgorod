<?php
/** Статус принадлежащего пользователю заказа после возврата из ЮKassa. */
if (empty($cabOrder)) return;
$cabNumber = htmlspecialchars($cabOrder['order_number'], ENT_QUOTES, 'UTF-8');
?>
<div class="rd-wrap" role="status" style="padding-block:16px;">
    <?php if ($cabWaiting): ?>
        <p id="subscription-wait" data-order="<?= $cabNumber ?>">
            Проверяем оплату подписки по заказу <?= $cabNumber ?>. Повторно платить не нужно.
        </p>
        <script>
        (function () {
            const notice = document.getElementById('subscription-wait');
            let checks = 0;
            async function check() {
                try {
                    const response = await fetch('/api/check-payment.php?order_number=' + encodeURIComponent(notice.dataset.order),
                        { cache: 'no-store', credentials: 'same-origin' });
                    const result = await response.json();
                    if (result.success && ['succeeded', 'failed', 'refunded'].includes(result.status)) {
                        location.reload();
                        return;
                    }
                } catch (e) { /* Сбой сети не означает отказ банка. */ }
                if (++checks < 12) {
                    setTimeout(check, 3000);
                } else {
                    notice.append(' Подтверждение задерживается. Обновите страницу через несколько минут или сообщите номер заказа поддержке.');
                }
            }
            setTimeout(check, 3000);
        })();
        </script>
    <?php elseif ($cabOrder['payment_status'] === 'succeeded'): ?>
        Оплата подписки по заказу <?= $cabNumber ?> подтверждена.
        <?php if ($cabSub && $cartItemsCount): ?>
            <a href="/korzina/">Оформить документы в корзине за 0 ₽</a>
        <?php endif; ?>
    <?php elseif ($cabOrder['payment_status'] === 'refunded'): ?>
        Деньги за заказ <?= $cabNumber ?> возвращены.
    <?php elseif ($cabOrder['payment_status'] === 'failed'): ?>
        Платёж по заказу <?= $cabNumber ?> отменён. <a href="/podpiska/">Вернуться к тарифам</a>
    <?php endif; ?>
</div>
