(() => {
    'use strict';
    const root = document.querySelector('#professions');
    if (!root || !root.querySelector('dialog')?.showModal) return;
    const find = (selector, node = root) => node.querySelector(selector);
    const all = (selector, node = root) => [...node.querySelectorAll(selector)];
    const cards = all('.pn-card');
    const entries = new Map([...cards, ...all('.pn-route')].map(entry => [entry.id, entry]));
    const search = find('[name=profession]');
    const filters = all('.pn-controls select');
    const goal = find('[name=goal]');
    const more = find('#pn-more');
    const dialog = find('.pn-dialog');
    const body = find('.pn-body');
    const tray = find('.pn-tray');
    const example = find('[name=example]');
    const clean = text => text.toLowerCase().replace(/ё/g, 'е').replace(/[^а-яa-z0-9]+/g, ' ').trim();
    const synonyms = {
        64:'доу доо детский сад', 65:'управление менеджмент директор', 66:'кружок секция', 69:'начальная школа',
        70:'история обществознание', 72:'технология', 73:'иностранный язык английский немецкий', 76:'математика',
        77:'география', 78:'музыка', 82:'музрук музыка', 84:'физкультура спорт', 85:'няня помощник',
        86:'доу сад методист', 103:'словесник русский язык литература', 118:'обж безопасность',
        119:'физика', 120:'логопед доу', 123:'библиотека', 126:'химия', 127:'информатика',
        129:'биология', 130:'физкультура физрук спорт', 131:'гпд продленка', 160:'изо рисование'
    };
    const texts = cards.map(c => clean([find('h3',c).textContent, find('.pn-tag',c).textContent,
        synonyms[c.dataset.profile] || '', find('[data-part=work]',c).textContent].join(' ')));
    const track = (event, info) => {
        if (typeof window.ym === 'function') window.ym(106465857,'reachGoal','professions_' + event,info);
    };
    function filter(expanded = false) {
        const [group, age, path] = filters.map(el => el.value);
        const terms = clean(search.value).split(' ').filter(Boolean);
        let count = 0;
        cards.forEach((card, i) => {
            const data = card.dataset;
            const match = (!group || data.group === group) && (!age || data.ages.split(' ').includes(age))
                && (!path || data.paths.split(' ').includes(path)) && terms.every(term => texts[i].includes(term));
            if (match) count++;
            card.hidden = !match || (!expanded && count > 9);
            if (!card.hidden) {
                find('.pn-preview',card).textContent = find('[data-part="' + (goal.value || 'work') + '"]',card).textContent;
            }
        });
        find('#pn-total').textContent = count;
        find('#pn-empty').hidden = count !== 0;
        more.hidden = expanded || count <= 9;
        more.textContent = 'Показать все (' + count + ')';
    }
    search.addEventListener('input', () => filter());
    filters.forEach(el => el.addEventListener('change', () => {
        filter();
        track('filter', {filter:el.name, value:el.value || 'all'});
    }));
    all('[data-reset]').forEach(button => button.onclick = () => {
        search.value = '';
        filters.forEach(el => el.selectedIndex = 0);
        filter();
        search.focus();
    });
    more.onclick = () => {
        const hidden = new Set(cards.filter(c => c.hidden));
        filter(true);
        const first = cards.find(c => hidden.has(c) && !c.hidden);
        if (first) find('summary',first).focus();
    };

    function samples() {
        const profile = entries.get(example.value);
        const links = ['pp','kpk'].map(key => find('[data-kind="' + key + '"]',profile)?.closest('.pn-offer')).filter(Boolean);
        const box = find('.pn-samples');
        box.replaceChildren(...links.map(a => a.cloneNode(true)));
        if (!links.length) box.textContent = 'Подходящих программ сейчас нет в каталоге.';
    }
    example.onchange = samples;
    const chosen = new Set();
    function refresh() {
        cards.forEach(card => {
            const active = chosen.has(card);
            const add = find('.pn-add',card);
            add.setAttribute('aria-pressed',String(active));
            add.textContent = active ? '✓ Выбрано' : '+ Сравнить';
        });
        tray.hidden = !chosen.size;
        find('[role=status]',tray).textContent = 'Выбрано ' + chosen.size + ' из 3';
    }
    for (const card of cards) {
        find('.pn-add',card).onclick = () => {
            if (chosen.has(card)) chosen.delete(card);
            else if (chosen.size < 3) chosen.add(card);
            else {
                find('[role=status]',tray).textContent = 'Снимите отметку с одной из трёх карточек';
                return;
            }
            refresh();
        };
    }
    find('[data-clear]').onclick = () => { chosen.clear(); refresh(); };

    function resizeTip() {
        find('.pn-swipe').hidden = dialog.dataset.entry !== 'comparison' || body.scrollWidth <= body.clientWidth;
    }
    window.addEventListener('resize',resizeTip);
    function open(title, key) {
        find('#pn-title').textContent = title;
        dialog.dataset.entry = key;
        if (!dialog.open) dialog.showModal();
        dialog.scrollTop = 0;
        body.scrollLeft = 0;
        resizeTip();
        find('[data-close]').focus({preventScroll:true});
    }
    function compare() {
        const grid = document.createElement('div');
        grid.className = 'pn-matrix';
        grid.style.setProperty('--count',chosen.size);
        for (const card of chosen) {
            const col = document.createElement('section');
            col.dataset.source = card.id;
            const name = find('h3',card).cloneNode(true);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.textContent = 'Убрать';
            remove.setAttribute('aria-label','Убрать из сравнения — ' + name.textContent);
            remove.onclick = () => {
                chosen.delete(card);
                refresh();
                if (chosen.size) compare(); else dialog.close();
            };
            col.append(name,remove);
            for (const [part, title] of [['work','Чем занимается'],['education','Образование']]) {
                const label = document.createElement('h4');
                label.textContent = title;
                col.append(label,find('[data-part=' + part + ']',card).cloneNode(true));
            }
            for (const offer of all('.pn-offer',card)) col.append(offer.cloneNode(true));
            grid.append(col);
        }
        body.replaceChildren(grid);
        open('Сравнение профессий','comparison');
    }
    find('[data-compare]').onclick = () => {
        compare();
        track('compare',{count:chosen.size});
    };

    function showEntry(entry) {
        const profile = entry.classList.contains('pn-card');
        const content = find('.pn-content',entry).cloneNode(true);
        if (profile) {
            example.value = entry.id;
            samples();
            if (goal.value === 'skill') find('.pn-change',content).before(find('.pn-skill',content));
        }
        body.replaceChildren(content);
        const title = profile ? find('h3',entry).textContent : find('summary',entry).firstChild.textContent;
        open(title,entry.id);
        track(profile ? 'profile' : 'route',{slug:entry.id});
    }
    function go(entry) {
        // Один шаг «Назад» возвращает к подбору даже после нескольких переходов в диалоге.
        const method = dialog.open ? 'replaceState' : 'pushState';
        history[method]({pn:true},'', '#' + entry.id);
        showEntry(entry);
    }
    entries.forEach(entry => {
        find('summary',entry).onclick = e => { e.preventDefault(); go(entry); };
    });
    root.addEventListener('click',event => {
        const link = event.target.closest('a');
        if (!link) return;
        if (link.dataset.course || link.dataset.consult) {
            const origin = link.closest('[data-source]')?.dataset.source || (dialog.open ? dialog.dataset.entry : example.value);
            const course = find('[data-course]',link.closest('.pn-offer'));
            track(link.dataset.consult ? 'consult' : 'course',{id:Number(course.dataset.course), type:course.dataset.kind, source:origin,
                place:dialog.open ? dialog.dataset.entry === 'comparison' ? 'comparison' : 'detail' : 'checklist'});
        }
        if (!link.hash || !link.getAttribute('href').startsWith('#') || event.metaKey || event.ctrlKey) return;
        if (entries.has(link.hash.slice(1))) {
            event.preventDefault();
            go(entries.get(link.hash.slice(1)));
        } else if (dialog.open) {
            event.preventDefault();
            dialog.close();
            history.replaceState(null,'',link.hash);
            document.getElementById(link.hash.slice(1))?.scrollIntoView();
        }
    });
    const close = () => {
        dialog.close();
        if (!entries.has(location.hash.slice(1))) return;
        if (history.state?.pn) history.back();
        else history.replaceState(null,'',location.pathname + location.search);
    };
    find('[data-close]').onclick = close;
    dialog.oncancel = event => { event.preventDefault(); close(); };
    dialog.onclick = event => {
        const rect = dialog.getBoundingClientRect();
        if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right
            || event.clientY < rect.top || event.clientY > rect.bottom)) close();
    };
    const sync = () => {
        const entry = entries.get(location.hash.slice(1));
        if (entry) showEntry(entry);
        else if (dialog.open) dialog.close();
    };
    window.addEventListener('hashchange',sync);
    find('[data-print]').onclick = () => window.print();
    find('[data-copy]').onclick = async e => {
        const text = find('#pn-letter');
        const status = e.currentTarget.nextElementSibling;
        try {
            await navigator.clipboard.writeText(text.textContent);
            status.textContent = 'Письмо скопировано';
        } catch {
            window.getSelection()?.selectAllChildren(text);
            status.textContent = 'Скопируйте выделенный текст';
        }
    };
    // На телефоне плавающая кнопка чата закрывала нижний фильтр и кнопки сравнения.
    const chat = document.getElementById('ai-consultant-root');
    const slot = document.querySelector('.pn-chat');
    if (chat && slot) {
        slot.append(chat);
        slot.hidden = false;
    }
    root.classList.add('pn-ready');
    filter();
    samples();
    sync();
})();
