(() => {
    'use strict';
    const root = document.querySelector('.fop');
    if (!root) return;

    const filters = root.querySelector('.fop-filters');
    if (!filters.querySelector('input[type="search"]') && typeof filters.requestSubmit === 'function') {
        filters.querySelector('.fop-apply').hidden = true;
        filters.addEventListener('change', () => filters.requestSubmit());
        // Месяц или возраст могли поменять до загрузки отложенного скрипта.
        if (Array.from(filters.querySelectorAll('option[selected]')).some(option => !option.selected)) {
            filters.requestSubmit();
        }
    } else {
        // Пока фильтры не применены, на экране остаётся предыдущая подборка.
        filters.addEventListener('input', () => {
            filters.querySelector('[data-print]').disabled = true;
        });
    }

    function showEvent() {
        const id = location.hash.slice(1);
        if (!/^event-\d+$/.test(id)) return;
        const event = document.getElementById(id);
        if (!event) return;
        event.open = true;
        event.scrollIntoView({ block: 'start' });
        event.querySelector('summary').focus({ preventScroll: true });
    }
    window.addEventListener('hashchange', showEvent);
    root.querySelectorAll('.fop-grid a').forEach(link => {
        link.addEventListener('click', event => {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (link.hash === location.hash) showEvent();
            else location.hash = link.hash;
        });
    });
    showEvent();

    const more = root.querySelector('.fop-more');
    if (more) {
        const rows = [...root.querySelectorAll('.fop-books tbody tr')];
        let count = 0;
        function expand() {
            const previous = count;
            count = Math.min(count + 30, rows.length);
            rows.forEach((row, i) => { row.hidden = i >= count; });
            more.hidden = count === rows.length;
            more.textContent = 'Показать ещё · ' + count + ' из ' + rows.length;
            if (previous > 0) {
                rows[previous].tabIndex = -1;
                rows[previous].focus({ preventScroll: true });
            }
        }
        expand();
        more.addEventListener('click', expand);
    }

    // На печать выводим все сценарии месяца или один выбранный, затем возвращаем состояние.
    let collapsed = [];
    window.addEventListener('beforeprint', () => {
        collapsed = [...root.querySelectorAll('details:not([open])')];
        collapsed.forEach(item => { item.open = true; });
    });
    window.addEventListener('afterprint', () => {
        collapsed.forEach(item => { item.open = false; });
        root.classList.remove('fop-print-one');
        root.querySelector('.fop-selected')?.classList.remove('fop-selected');
    });
    root.querySelectorAll('[data-print]').forEach(button => {
        button.hidden = Boolean(filters.querySelector('input[type="search"]') && !more);
        button.addEventListener('click', () => {
            if (button.dataset.print === 'event') {
                root.classList.add('fop-print-one');
                button.closest('.fop-event').classList.add('fop-selected');
            }
            window.print();
        });
    });
})();
