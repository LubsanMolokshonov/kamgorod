// Подключается только для назначенной группы на результате видеолекции и форме сертификата.
(() => {
    const link = document.querySelector('a[data-h09-token]');
    const form = document.getElementById('webinarCertificateForm');
    if (!link && !form) return;

    const registration = link ? new URL(link.href).searchParams.get('registration_id') : form.elements.registration_id.value;
    const token = link ? link.dataset.h09Token : form.elements.csrf_token.value;
    const sent = new Set();
    function report(event) {
        if (sent.has(event)) return;
        sent.add(event);
        fetch('/ajax/email-growth-h09.php', {
            method: 'POST',
            keepalive: true,
            body: new URLSearchParams({ registration_id: registration, csrf_token: token, event })
        }).catch(() => {});
    }

    if (form) {
        form.addEventListener('invalid', () => report('failed'), true);
        form.addEventListener('h09-failed', () => report('failed'));
        form.addEventListener('h09-submitted', () => report('submitted'));
        return;
    }

    const result = document.getElementById('h09-result');
    if (result) {
        result.focus({ preventScroll: true });
        result.scrollIntoView({ block: 'start' });
    }
    link.addEventListener('click', () => report('clicked'));
    link.addEventListener('auxclick', e => { if (e.button === 1) report('clicked'); });

    // Такой же критерий для A и B. Загрузка страницы в фоновой вкладке не является показом.
    if (!('IntersectionObserver' in window)) return;
    const observer = new IntersectionObserver(([entry]) => {
        if (!document.hidden && entry.isIntersecting) {
            report('shown');
            observer.disconnect();
            document.removeEventListener('visibilitychange', observe);
        }
    });
    function observe() {
        observer.disconnect();
        if (!document.hidden) observer.observe(link);
    }
    document.addEventListener('visibilitychange', observe);
    observe();
})();
