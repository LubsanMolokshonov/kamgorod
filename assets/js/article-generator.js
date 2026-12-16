// Генератор статей. Текст, почта и данные автора остаются на сервере.
$(function() {
    const wizard = $('#generatorWizard');
    const storageKey = 'fgos_article_draft';
    let token = '';
    let revision = '';
    let generation = 0;
    let busy = false;
    let csrf = $('#step2Form [name=csrf_token]').val();

    function track(goal) {
        try {
            if (typeof window.ym === 'function') window.ym(106465857, 'reachGoal', goal);
        } catch (_) { /* Счётчик не должен мешать оформлению. */ }
    }

    function savedToken() {
        try { return sessionStorage.getItem(storageKey) || ''; } catch (_) { return ''; }
    }
    function remember(value) {
        token = value;
        try { sessionStorage.setItem(storageKey, token); } catch (_) { /* Хранилище отключено. */ }
    }

    function goToStep(step) {
        $('.generator-hero, .generator-steps-section, .generator-benefits').hide();
        wizard.show();
        $('#generatorMessage').prop('hidden', true);
        wizard.find('.wizard-step').removeClass('active').filter('[data-step="' + step + '"]').addClass('active');
        wizard.find('.progress-step').each(function() {
            const n = Number(this.dataset.step);
            $(this).toggleClass('active', n <= step).toggleClass('completed', n < step);
        });
        wizard[0].scrollIntoView({block: 'start'});
    }

    function errorMessage(message) {
        const node = $('#generatorMessage').text(message).prop('hidden', false)[0];
        node.focus({preventScroll: true});
        node.scrollIntoView({block: 'start'});
    }

    async function run(task) {
        if (busy) return;
        busy = true;
        const buttons = wizard.find('button:enabled').prop('disabled', true);
        $('#generatorMessage').prop('hidden', true);
        try {
            await task();
        } catch (e) {
            errorMessage(e.message);
        } finally {
            busy = false;
            buttons.prop('disabled', false);
            $('#publishBtn').prop('disabled', !$('#agreePublish').is(':checked'));
        }
    }

    async function request(name, fields, retry = true) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), name === 'generate-article' ? 120000 :
            (name === 'edit-article-section' ? 90000 : 30000));
        let response, body;
        try {
            response = await fetch('/ajax/' + name + '.php', {
                method: 'POST', signal: controller.signal,
                body: new URLSearchParams({...fields, csrf_token: csrf, session_token: token})
            });
            body = await response.json();
            if (retry && response.status === 403 && body.code === 'csrf') {
                const fresh = await fetch('/ajax/save-generator-step.php?csrf=1', {
                    cache: 'no-store', signal: controller.signal
                });
                csrf = (await fresh.json()).csrf_token;
                if (!csrf) throw new Error();
                return request(name, fields, false);
            }
        } catch (_) {
            throw new Error('Не удалось получить ответ сайта. Проверьте соединение и повторите попытку.');
        } finally {
            clearTimeout(timer);
        }
        if (!response.ok || !body.success) throw new Error(body.message || 'Повторите попытку.');
        return body;
    }

    function showResult(data) {
        $('#viewPublicationLink').attr('href', data.publication_url);
        $('#getCertificateLink').attr('href', data.certificate_url);
        goToStep(6);
    }

    function showDraft(data) {
        generation = Number(data.generation_count || 1);
        revision = data.revision;
        $('#regenerateBtn').prop('hidden', generation >= 5);
        $('#genLimitNotice').prop('hidden', generation < 5);
        $('#articleTitle').text(data.title);
        const container = $('#articleSections').empty();
        data.sections.forEach(section => {
            const card = $('<div class="article-section-card">' +
                '<div class="section-header"><h3></h3>' +
                '<button type="button" class="btn-edit-section">Изменить</button></div>' +
                '<div class="section-content"></div>' +
                '<div class="section-edit-form" style="display:none;">' +
                '<textarea class="form-control edit-instructions" rows="3" maxlength="4000" aria-label="Что изменить в разделе" placeholder="Например, добавь задание для работы в паре"></textarea>' +
                '<div class="edit-actions">' +
                '<button type="button" class="btn btn-sm btn-outline cancel-edit-btn">Отмена</button>' +
                '<button type="button" class="btn btn-sm btn-primary apply-edit-btn">Обновить раздел</button>' +
                '</div></div></div>');
            card.attr('data-section-id', section.id);
            card.find('h3').text(section.heading);
            card.find('.section-content').html(section.html);
            container.append(card);
        });
        goToStep(4);
    }

    function restoreFields(fields) {
        for (const [name, value] of Object.entries(fields || {})) {
            const field = document.getElementById('gen_' + (name === 'audience_category_id' ? 'audience' : name));
            if (field && !field.readOnly) field.value = value || '';
        }
    }

    // Повторная проверка не тратит попытку генерации и не публикует статью.
    async function recover() {
        const data = await request('save-generator-step', {step: 'restore'});
        if (data.publication_id) {
            showResult(data);
            return 'published';
        }
        restoreFields(data.fields);
        if (data.sections) {
            const changed = revision !== data.revision;
            showDraft(data);
            return changed ? 'changed' : 'unchanged';
        }
        goToStep(2);
        return 'empty';
    }

    $('#startGeneratorBtn').on('click', () => {
        if (busy) return;
        track('pub_generator_open');
        goToStep(1);
    });
    $('#resumeGeneratorBtn').prop('hidden', !savedToken()).on('click', () => run(async () => {
        token = savedToken();
        try { await recover(); } catch (e) {
            token = '';
            goToStep(1);
            throw e;
        }
    }));
    wizard.on('click', '.wizard-back-btn', function() {
        if (!busy) goToStep(Number(this.dataset.target));
    });

    $('#step1Form').on('submit', function(e) {
        e.preventDefault();
        if (busy || !this.closest('.wizard-step').classList.contains('active')) return;
        if (!$('#gen_topic').val().trim()) return errorMessage('Укажите тему статьи.');
        track('pub_topic_submitted');
        goToStep(2);
    });

    const authorName = document.getElementById('gen_author_name');
    authorName.addEventListener('input', () => authorName.setCustomValidity(''));
    $('#step2Form').on('submit', function(e) {
        e.preventDefault();
        if (!this.closest('.wizard-step').classList.contains('active')) return;
        if (Array.from(authorName.value.trim()).length > 55) {
            authorName.setCustomValidity('Укажите ФИО в пределах 55 символов.');
            authorName.reportValidity();
            return;
        }
        run(async () => {
            const fields = Object.fromEntries([...new FormData(document.getElementById('step1Form')), ...new FormData(this)]);
            const result = await request('save-generator-step', {...fields, step: 'draft'});
            remember(result.session_token);
            await generate();
        });
    });

    async function generate() {
        goToStep(3);
        try {
            const article = await request('generate-article', {generation_count: generation});
            showDraft(article);
            track('pub_generator_generated');
        } catch (e) {
            // До успешной замены прежний текст остаётся в DOM и в базе.
            goToStep(generation ? 4 : 2);
            const state = await recover().catch(() => null);
            if (state === 'changed') track('pub_generator_generated');
            if (state === 'changed' || state === 'published') return;
            throw e;
        }
    }

    wizard.on('click', '.btn-edit-section', function() {
        $(this).closest('.article-section-card').find('.section-edit-form').show().find('textarea').trigger('focus');
    });
    wizard.on('click', '.cancel-edit-btn', function() {
        $(this).closest('.section-edit-form').hide().find('textarea').val('');
    });
    wizard.on('click', '.apply-edit-btn', function() {
        const card = $(this).closest('.article-section-card');
        const instructions = card.find('textarea').val().trim();
        if (!instructions) return card.find('textarea').trigger('focus');
        run(async () => {
            card.addClass('section-loading');
            try {
                const result = await request('edit-article-section', {
                    section_id: card.attr('data-section-id'), instructions, revision
                });
                card.find('.section-content').html(result.updated_html);
                card.find('.section-edit-form').hide().find('textarea').val('');
                revision = result.revision;
            } catch (e) {
                const data = await request('save-generator-step', {step: 'restore'}).catch(() => null);
                if (data && data.publication_id) return showResult(data);
                if (data && data.sections && data.revision !== revision) return showDraft(data);
                throw e;
            } finally {
                card.removeClass('section-loading');
            }
        });
    });

    $('#regenerateBtn').on('click', () => {
        if (!busy && confirm('Заменить статью новым вариантом? Если подготовить его не получится, текущий текст сохранится.')) {
            run(generate);
        }
    });

    $('#confirmArticleBtn').on('click', () => {
        if (busy) return;
        $('#confirmAuthor').text($('#gen_author_name').val());
        $('#confirmOrg').text($('#gen_organization').val());
        $('#confirmTitle').text($('#articleTitle').text());
        $('#agreePublish').prop('checked', false);
        $('#publishBtn').prop('disabled', true);
        goToStep(5);
    });
    $('#agreePublish').on('change', function() {
        $('#publishBtn').prop('disabled', !this.checked || busy);
    });
    $('#publishBtn').on('click', () => run(async () => {
        if (!$('#agreePublish').is(':checked')) return;
        $('#publishConfirm').hide();
        $('#publishLoader').show();
        try {
            const result = await request('publish-generated-article', {
                agreement: $('#editionNotice').attr('data-version'), revision
            });
            showResult(result);
            track('pub_generator_published');
        } catch (e) {
            const state = await recover().catch(() => null);
            if (state !== 'published') throw e;
            track('pub_generator_published');
        } finally {
            $('#publishLoader').hide();
            $('#publishConfirm').show();
        }
    }));
});
