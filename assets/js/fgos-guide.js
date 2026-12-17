(() => {
    'use strict';
    const root = document.querySelector('[data-guide]');
    if (!root) return;
    const find = (selector) => root.querySelector(selector);
    const all = (selector) => root.querySelectorAll(selector);
    const page = root.dataset.guide;
    const school = root.dataset.school ? JSON.parse(root.dataset.school) : null;
    const stage = find('#fg-stage');
    let selection = null;
    const scope = () => ({ ...school, ...selection, stage: stage?.value || school?.stage || '' });
    const contents = find('.fg-toc details');
    if (contents && matchMedia('(max-width: 960px)').matches) contents.open = false;
    const form = find('#fg-question');
    const text = find('#fg-text');
    const log = find('#fg-conversation');
    const status = find('#fg-message');
    const balance = find('#fg-allowance');
    const allowance = balance.textContent;
    const submit = form.querySelector('[type=submit]');
    const reset = find('#fg-reset');
    const age = find('#fg-age');
    const area = find('#fg-area');
    const context = find('#fg-context');
    const dialog = find('#fg-dialog');
    const askPrompt = text.placeholder;
    const prompts = find('.fg-prompts');
    const secondPrompt = prompts.lastElementChild.textContent;
    let mode = 'ask', previous = '', sourceIds = '', remaining = null;
    let pending = false;
    const track = (event, data = {}) => {
        if (typeof window.ym === 'function') {
            const params = { fgos_guide: { [page]: { [event]: Object.keys(data).length ? data : 1 } } };
            window.ym(106465857, 'params', params);
            window.ym(106465857, 'reachGoal', 'fgos_' + event);
        }
    };
    const picker = find('.school-picker');
    if (picker) {
        const choices = JSON.parse(picker.dataset.choices);
        const {grade, subject, level, kits} = picker.elements;
        const names = [...subject.options];
        const levels = [...level.options];
        function syncSubjects() {
            const gradeMap = choices[grade.value];
            const selected = subject.value;
            const valid = entry => !kits.checked || Boolean(entry);
            const possible = names.filter(option => Object.values(gradeMap[option.value] || {}).some(valid));
            subject.replaceChildren(...possible);
            if (possible.some(o => o.value === selected)) subject.value = selected;
            else subject.value = possible.some(o => o.value === 'matematika') ? 'matematika' : possible[0].value;
            const byLevel = gradeMap[subject.value];
            const oldLevel = level.value;
            const allowed = levels.filter(o => Object.hasOwn(byLevel, o.value) && valid(byLevel[o.value]));
            level.replaceChildren(...allowed);
            level.value = allowed.some(o => o.value === oldLevel) ? oldLevel : allowed[0].value;
            level.closest('label').hidden = allowed.length < 2;
            const lesson = byLevel[level.value];
            const shortcut = find('.school-availability a');
            shortcut.hidden = !lesson;
            if (lesson) shortcut.href = lesson;
            else shortcut.removeAttribute('href');
            find('.school-availability span').hidden = Boolean(lesson);
        }
        picker.addEventListener('change', () => {
            syncSubjects();
            selection = {grade:grade.value, subject:subject.value, level:level.value};
            if (stage) stage.value = grade.value <= 4 ? 'noo' : grade.value <= 9 ? 'ooo' : 'soo';
            context.hidden = false;
            context.textContent = grade.value + ' класс · ' + subject.selectedOptions[0].text + ' · ' + level.selectedOptions[0].text;
            clearHistory();
            setMode(mode);
            track('subject', selection);
        });
        const trackSelection = () => track('program', {grade:grade.value, subject:subject.value, level:level.value});
        picker.addEventListener('submit', trackSelection);
        find('.school-availability a').addEventListener('click', trackSelection);
        syncSubjects();
    }
    all('[data-file]').forEach(link => link.addEventListener('click', () =>
        track('download', {file:link.dataset.file, kit:link.closest('[id^="kit-"]')?.id || school?.grade || 'all'})));
    all('[data-grade]').forEach(link => link.addEventListener('click', () =>
        track('subject', {grade:link.dataset.grade, level:link.dataset.level, subject:school.subject})));
    const node = (tag, content) => {
        const el = document.createElement(tag);
        el.textContent = content;
        return el;
    };
    function clearHistory() {
        log.replaceChildren();
        status.textContent = previous = sourceIds = '';
        reset.hidden = true;
        find('#fg-login').hidden = true;
        prompts.hidden = false;
    }
    stage?.addEventListener('change', () => {
        selection = null;
        context.hidden = true;
        clearHistory();
        setMode(mode);
    });
    function setMode(next) {
        if (pending) return;
        if (mode !== next) clearHistory();
        mode = next;
        const ask = mode === 'ask';
        all('.fg-modes button').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.mode === mode)));
        submit.querySelector('span').textContent = ask ? 'Задать вопрос' : 'Найти';
        find('.fg-hint').textContent = ask ? 'Ваш вопрос' : 'Документ, пункт или тема';
        const schoolStage = scope().stage;
        const isSchool = school || (schoolStage && schoolStage !== 'do');
        const abbr = {noo:'НОО',ooo:'ООО',soo:'СОО'}[schoolStage] || 'ООО';
        const sample = isSchool ? 'ФГОС ' + abbr + ', п. ' + ({noo:'40',soo:'6'}[schoolStage] || '41') : 'ФГОС ДО 3.2.3';
        const localPrompt = selection ? 'Какие предметные результаты предусмотрены к концу ' + selection.grade + ' класса?' :
            stage?.value && isSchool ? 'Что входит в программу ' + abbr + '?' : askPrompt;
        text.placeholder = ask ? localPrompt : 'Например, ' + sample;
        balance.textContent = ask ? (remaining === null ? allowance : 'Осталось вопросов — ' + remaining) : 'Без ограничений по числу вопросов';
        prompts.querySelector('button').textContent = ask ? localPrompt : sample;
        prompts.lastElementChild.textContent = isSchool && schoolStage ? 'Как оценивают предметные результаты ' + abbr + '?' :
            stage?.value === 'do' ? 'Что записать после наблюдения за игрой?' : secondPrompt;
    }
    function syncExample(fromHash) {
        if (!age) return;
        const match = location.hash.match(/^#fop-(1[89]|2[0-2])-([1-7])$/);
        if (fromHash && !match) return;
        if (fromHash !== false && match) {
            area.value = match[1];
            age.value = match[2];
        }
        const id = 'fop-' + area.value + '-' + age.value;
        all('.fg-example').forEach(ex => { ex.hidden = ex.id !== id; });
        if (fromHash === false) {
            history.replaceState(null, '', '#' + id);
            track('age', { age: age.value, area: area.value });
        }
        if (!pending) clearHistory();
        context.hidden = false;
        context.textContent = age.selectedOptions[0].text + ' · ' + area.selectedOptions[0].text;
    }
    if (age) {
        find('.fg-picker').hidden = false;
        syncExample(null);
        [age, area].forEach(select => select.addEventListener('change', () => syncExample(false)));
        window.addEventListener('hashchange', () => syncExample(true));
    }
    all('[data-mode]').forEach(control => control.addEventListener('click', () => {
        setMode(control.dataset.mode);
        text.focus({ preventScroll: true });
    }));
    prompts.querySelectorAll('button').forEach(button => button.addEventListener('click', () => {
        text.value = button.textContent;
        text.focus();
    }));
    reset.addEventListener('click', () => {
        clearHistory();
        text.value = '';
        text.focus();
    });
    text.addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
            e.preventDefault();
            form.requestSubmit();
        }
    });
    async function request(values) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 28000);
        try {
            const response = await fetch('/ajax/fgos-ask.php', {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                body: new URLSearchParams({ page, csrf_token: document.querySelector('meta[name=csrf-token]').content, ...values })
            });
            return await response.json();
        } finally {
            clearTimeout(timer);
        }
    }
    function showSources(parent, sources, open = 'first') {
        sources.forEach((source, i) => {
            const details = document.createElement('details');
            const name = source.name || (source.doc === 'fgos' ? 'ФГОС ДО' : 'ФОП ДО');
            details.open = open === 'all' || (open === 'first' && i === 0);
            details.append(node('summary', '[' + (i + 1) + '] ' + name + (name.startsWith('ФРП') ? ', ' : ', п. ') + source.point + ' · ' + source.edition));
            details.append(node('p', source.text));
            if (/^https:\/\//.test(source.url)) {
                const link = node('a', 'Открыть документ ↗');
                link.href = source.url;
                link.rel = 'noopener noreferrer';
                link.target = '_blank';
                details.append(link);
            }
            parent.append(details);
        });
    }
    let referenceNumber = 0;
    all('.fg-ref').forEach(ref => ref.addEventListener('click', async event => {
        if (!dialog.showModal || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        const key = ++referenceNumber;
        const panel = dialog.querySelector('div');
        const original = node('a', 'Перейти к первоисточнику ↗');
        original.href = ref.href;
        original.rel = 'noopener noreferrer';
        original.target = '_blank';
        panel.replaceChildren(node('h3', ref.textContent), node('p', 'Ищем пункт…'), original);
        dialog.showModal();
        track('reference', { doc: ref.dataset.doc, point: ref.dataset.point });
        try {
            const data = await request({ ...scope(), mode: 'search', question: ref.textContent });
            if (key !== referenceNumber) return;
            const exact = data.sources.filter(s => s.doc === ref.dataset.doc &&
                (s.point === ref.dataset.point || s.point.startsWith(ref.dataset.point + '.')));
            panel.replaceChildren(node('h3', ref.textContent));
            if (exact.length) showSources(panel, exact, 'all');
            else panel.append(node('p', 'Посмотрите этот пункт в полном тексте документа.'));
            panel.append(original);
        } catch {
            if (key === referenceNumber) panel.replaceChildren(node('p', 'Выдержка недоступна.'), original);
        }
    }));
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const question = text.value.trim();
        if (pending || !question) return;
        pending = true;
        status.textContent = mode === 'ask' ? 'Сверяем вопрос с документами…' : 'Ищем пункты…';
        find('#fg-login').hidden = true;
        const controls = all('.fg-workspace button, .fg-picker select, #fg-text, #fg-stage, .school-picker input, .school-picker select, .school-picker button');
        controls.forEach(c => { c.disabled = true; });
        try {
            const data = await request({
                ...scope(), mode, question, previous, source_ids: sourceIds,
                age: age?.value || '', area: area?.value || ''
            });
            status.textContent = data.message || '';
            if (!data.success) return;
            const turn = document.createElement('div');
            turn.className = 'fg-turn';
            turn.append(node('h3', question));
            if (data.message) {
                turn.append(node('p', data.message));
                status.textContent = '';
            }
            if (data.answer) turn.append(node('p', data.answer));
            if (data.example) turn.append(node('strong', school || data.sources[0]?.name ? 'Пример для урока' : 'Пример для группы'), node('p', data.example));
            if (data.link?.startsWith('/fgos/shkola/')) {
                const link = node('a',data.linkLabel);
                link.className = 'fg-link';
                link.href = data.link;
                turn.append(link);
            }
            showSources(turn, data.sources, data.mode === 'limit' ? 'none' : 'first');
            if (mode === 'search') log.replaceChildren();
            log.append(turn);
            while (log.childElementCount > 4) log.firstElementChild.remove();
            if (mode === 'ask' && data.sources.length) {
                previous = question;
                sourceIds = data.sources.slice(0, 6).map(s => s.id).join(',');
            }
            if (Number.isInteger(data.remaining)) remaining = data.remaining;
            setBalance();
            text.value = '';
            find('#fg-login').hidden = !data.login;
            reset.hidden = false;
            prompts.hidden = true;
            track(mode, { result: data.mode });
            if (data.mode === 'limit') track('limit');
            turn.scrollIntoView({ block: 'start' });
        } catch {
            status.textContent = 'Ответ получить не удалось. Попробуйте поиск по документам или откройте первоисточник ниже.';
        } finally {
            pending = false;
            controls.forEach(c => { c.disabled = false; });
        }
    });
    function setBalance() {
        if (mode === 'ask' && remaining !== null) balance.textContent = 'Осталось вопросов — ' + remaining;
    }
    all('.fg-print').forEach(button => button.addEventListener('click', () => {
        track('print');
        window.print();
    }));
    const course = find('[data-course]');
    if (course) {
        const detail = { course: course.dataset.course };
        course.querySelector('a').addEventListener('click', () => track('course_click', detail));
        if ('IntersectionObserver' in window) {
            const observer = new IntersectionObserver(entries => {
                if (entries.some(entry => entry.intersectionRatio >= 0.5)) {
                    track('course_view', detail);
                    observer.disconnect();
                }
            }, { threshold: 0.5 });
            observer.observe(course);
        }
    }
    root.classList.add('fg-ready');
    track('view');
})();
