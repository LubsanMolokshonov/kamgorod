// Выдачей PDF управляет штатная ссылка. Только сервер может подтвердить начало выдачи.
(() => {
    'use strict';
    const script = document.currentScript;
    const slot = script.previousElementSibling;
    const request = action => fetch('/ajax/email-growth-h07.php', {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: action !== 'check',
        body: new URLSearchParams({action, order: script.dataset.order, csrf_token: script.dataset.csrf})
    }).then(response => response.ok ? response.json() : null).catch(() => null);

    function observeCard() {
        const link = slot.querySelector('a');
        if (!link) return;
        const clicked = event => {
            if (event.isTrusted && (event.type === 'click' || event.button === 1)) request('clicked');
        };
        link.addEventListener('click', clicked);
        link.addEventListener('auxclick', clicked);
        if (!window.IntersectionObserver) return;
        const observer = new IntersectionObserver(entries => {
            if (!document.hidden && entries.some(entry => entry.intersectionRatio >= 0.5)) {
                observer.disconnect();
                document.removeEventListener('visibilitychange', watch);
                request('shown');
            }
        }, {threshold: 0.5});
        function watch() {
            observer.disconnect();
            if (!document.hidden) observer.observe(link);
        }
        document.addEventListener('visibilitychange', watch);
        watch();
    }

    if (!slot.hidden) {
        observeCard();
        return;
    }

    // У некоторых PDF генерация завершается дольше, чем у уже готовых файлов.
    let checking = false;
    async function afterClick(event) {
        if (checking || !event.isTrusted || (event.type === 'auxclick' && event.button !== 1)) return;
        const target = event.target.closest('a[href^="/ajax/download-"], button.group-download-all');
        if (!target || (target.href && !/^\/ajax\/download-(?:diploma|olympiad-diploma|certificate|webinar-certificate)\.php$/.test(target.pathname))) return;
        checking = true;
        for (const delay of [300, 800, 1800, 4000, 8000]) {
            await new Promise(resolve => setTimeout(resolve, delay));
            const result = await request('check');
            if (!result || !result.success) break;
            if (!result.started) continue;
            if (result.card) {
                const card = target.closest('.registration-card');
                if (card) card.appendChild(slot);
                slot.innerHTML = result.card;
                slot.hidden = false;
                observeCard();
                document.removeEventListener('click', afterClick);
                document.removeEventListener('auxclick', afterClick);
            }
            break;
        }
        checking = false;
    }
    document.addEventListener('click', afterClick, {passive: true});
    document.addEventListener('auxclick', afterClick, {passive: true});
})();
