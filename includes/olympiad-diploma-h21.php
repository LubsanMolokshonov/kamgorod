<?php
declare(strict_types=1);

if (!isset($h21View)) {
    http_response_code(403);
    exit;
}

$h21Reg = $h21View['registration'];
$h21Mode = $h21View['mode'];
$h21Escape = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$h21StatusUrl = '/pages/payment-success.php?order_number=' . rawurlencode((string)$h21Reg['order_number']);
$h21Title = match ($h21Mode) {
    'ready' => 'Диплом оформлен',
    'status' => 'Проверьте статус заказа',
    'review' => 'Проверьте открытые заказы',
    default => 'Заявка на диплом сохранена',
};
?>
<style>
.h21-diploma { max-width: 550px; margin: 18px auto; padding: clamp(16px, 5vw, 32px);
    background: white; border-radius: 20px; box-shadow: var(--shadow-card); color: #233554;
    line-height: 1.5; overflow-wrap: anywhere; }
.h21-diploma h1 { font-size: clamp(21px, 5vw, 26px); line-height: 1.2; margin: 0 0 10px; }
.h21-diploma p { margin: 10px 0; }
.h21-diploma details { background: #f0f5ff; padding: 12px 16px; border-radius: 12px; margin: 16px 0; }
.h21-diploma summary { cursor: pointer; font-weight: 600; }
.h21-diploma a, .h21-diploma button { display: block; width: 100%; box-sizing: border-box;
    color: #24559b; padding: 12px 8px; text-align: center; min-height: 46px; }
.h21-diploma .h21-primary { margin: 16px 0 4px; background: #2457bd; color: white; border: 0;
    font: inherit; font-weight: 600; text-decoration: none; border-radius: 12px; cursor: pointer; }
.h21-diploma [hidden] { display: none; }
.h21-diploma button:disabled { opacity: .7; cursor: wait; }
</style>
<div class="diploma-form-wrapper">
    <section class="h21-diploma" id="h21-diploma" data-csrf="<?= $h21Escape($csrfToken) ?>">
        <h1><?= $h21Title ?></h1>
        <p><?= $h21Escape($result['olympiad_title']) ?> · <?= $h21Escape($placementLabel) ?></p>
        <?php if ($h21Mode === 'review'): ?>
            <p>По этому результату есть несколько открытых заказов. Сверьте их в корзине. Если деньги уже списаны, не платите повторно.</p>
        <?php else: ?>
            <details>
                <summary>Данные диплома</summary>
                <p><?= $h21Escape($h21Reg['participant_name']) ?></p>
                <p><?= $h21Escape(implode(', ', array_filter([$h21Reg['organization'], $h21Reg['city']]))) ?></p>
                <p><?= $h21Escape($h21Reg['competition_type']) ?> олимпиада
                    <?php if ($h21Reg['participation_date']): ?>
                        · <?= $h21Escape(date('d.m.Y', strtotime($h21Reg['participation_date']))) ?>
                    <?php endif; ?>
                </p>
                <?php if ($h21Reg['has_supervisor']): ?>
                    <p>Руководитель — <?= $h21Escape($h21Reg['supervisor_name']) ?></p>
                <?php endif; ?>
                <p>Шаблон № <?= (int)$h21Reg['diploma_template_id'] ?></p>
            </details>
        <?php endif; ?>
        <?php if (in_array($h21Mode, ['status', 'resume', 'order'], true)): ?>
            <p><strong>Заказ <?= $h21Escape($h21Reg['order_number']) ?></strong>
                · <?= groupFormatMoney((float)$h21Reg['final_amount']) ?> ₽ за весь заказ</p>
        <?php endif; ?>
        <?php if ($h21Mode === 'ready'): ?>
            <a class="h21-primary" href="/ajax/download-olympiad-diploma.php?id=<?= (int)$h21Reg['id'] ?>&amp;type=participant">Скачать диплом</a>
            <?php if ($h21Reg['has_supervisor'] && $h21Reg['supervisor_name']): ?>
                <a href="/ajax/download-olympiad-diploma.php?id=<?= (int)$h21Reg['id'] ?>&amp;type=supervisor">Скачать диплом руководителя</a>
            <?php endif; ?>
        <?php elseif ($h21Mode === 'status'): ?>
            <p>Повторная оплата не нужна. На странице заказа появятся сведения о выдаче диплома.</p>
            <a class="h21-primary" href="<?= $h21Escape($h21StatusUrl) ?>">Проверить статус заказа</a>
        <?php elseif ($h21Mode === 'resume'): ?>
            <p>Если деньги уже списаны, проверьте статус заказа. Не платите повторно.</p>
            <button type="button" class="h21-primary" id="h21-resume" hidden>Продолжить оплату</button>
            <p role="alert" hidden>Не удалось открыть оплату. Проверьте статус заказа или вернитесь в корзину.</p>
            <a id="h21-status" href="<?= $h21Escape($h21StatusUrl) ?>">Проверить статус заказа</a>
            <a href="/korzina/">Открыть корзину</a>
        <?php else: ?>
            <?php if ($h21Mode === 'covered'): ?>
                <p>Диплом входит в вашу подписку. Не оплачивайте прежний заказ. Проверьте его статус в корзине.</p>
            <?php elseif ($h21Mode === 'order'): ?>
                <p>В корзине выберите заказ с этим номером. Проверьте его состав и статус перед продолжением.</p>
            <?php elseif ($h21Mode === 'cart'): ?>
                <p>Диплом уже в корзине. Проверьте состав и итоговую сумму перед оформлением.</p>
                <details>
                    <summary>Как изменить данные?</summary>
                    <p>Удалите этот диплом из корзины и вернитесь к форме через результат олимпиады.</p>
                </details>
            <?php endif; ?>
            <a class="h21-primary" href="<?= $h21Escape($h21View['cart_url']) ?>">Открыть корзину</a>
        <?php endif; ?>
        <a id="h21-result" href="/olimpiada-rezultat/<?= (int)$result['id'] ?>/"><?= $h21View['track']
            ? 'Вернуться к результату без покупки' : 'Вернуться к результату' ?></a>
    </section>
</div>
<script>
(() => {
    window.addEventListener('pageshow', event => {
        if (event.persisted) window.location.reload();
    });
    <?php if ($h21View['track']): ?>
    const card = document.getElementById('h21-diploma');
    const url = '/olimpiada-diplom/<?= (int)$result['id'] ?>/';
    const report = action => {
        const body = new URLSearchParams({
            h21_action: action, csrf_token: card.dataset.csrf,
            registration_id: '<?= (int)$h21Reg['id'] ?>', order_id: '<?= (int)$h21Reg['order_id'] ?>',
            <?php if ($h21Mode === 'resume'): ?>
            amount: <?= json_encode((string)$h21Reg['final_amount'], JSON_HEX_TAG) ?>,
            <?php endif; ?>
            mode: <?= json_encode($h21Mode) ?>
        });
        return fetch(url, {method: 'POST', body, keepalive: true, redirect: 'error'});
    };
    const primary = card.querySelector('.h21-primary');
    <?php if ($h21Mode === 'resume'): ?>
        const resume = document.getElementById('h21-resume');
        resume.hidden = false;
        // Мобильный банк может открыться в другом приложении без перехода в истории браузера.
        let openedBank = false;
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && openedBank) window.location.reload();
        });
        resume.addEventListener('click', async () => {
            if (resume.disabled) return;
            resume.disabled = true;
            resume.textContent = 'Проверяем заказ…';
            try {
                // Перед переходом проверяем, что карточка всё ещё относится к той же заявке и заказу.
                const check = await report('clicked');
                if (check.status === 409) return window.location.reload();
                if (check.status !== 204) throw new Error();
                const body = new URLSearchParams({
                    csrf_token: card.dataset.csrf, resume_order_id: '<?= (int)$h21Reg['order_id'] ?>'
                });
                const response = await fetch('/ajax/create-payment.php', {method: 'POST', body, redirect: 'error'});
                const data = await response.json();
                if (data.refresh_cart) return window.location.replace('/korzina/?updated=1');
                if (!response.ok || !data.success || !data.redirect_url) throw new Error();
                const target = new URL(data.redirect_url, window.location.origin);
                if (target.username || target.password || (target.href !== document.getElementById('h21-status').href
                    && !['https://yoomoney.ru', 'https://yookassa.ru'].includes(target.origin))) throw new Error();
                openedBank = target.origin !== window.location.origin;
                window.location.assign(target.href);
            } catch (e) {
                resume.hidden = true;
                card.querySelector('[role="alert"]').hidden = false;
            }
        });
    <?php else: ?>
        primary.addEventListener('click', () => report('clicked').catch(() => {}));
    <?php endif; ?>
    document.getElementById('h21-result').addEventListener('click', () => report('dismissed').catch(() => {}));
    if ('IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            if (entries[0].isIntersecting && !document.hidden) {
                observer.disconnect();
                report('shown').catch(() => {});
            }
        });
        observer.observe(primary);
    }
    <?php endif; ?>
})();
</script>
