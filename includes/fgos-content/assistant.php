<section class="fg-assistant fg-js ym-hide-content" data-nosnippet id="assistant" aria-labelledby="fg-assistant-title">
    <div class="fg-ai-intro">
        <h2 id="fg-assistant-title"><?= fgosIcon('ask') ?> Помощник воспитателя</h2>
        <?php if ($guide['file'] === 'career'): ?>
            <p>Помощник ищет только по ФГОС ДО и ФОП ДО. Требования к вашему диплому уточните в отделе кадров детского сада.</p>
        <?php else: ?>
            <p>Спросите о ситуации в группе или найдите фрагмент документа по номеру и ключевым словам.</p>
        <?php endif; ?>
    </div>
    <div class="fg-workspace">
        <div class="fg-modes" role="group" aria-label="Режим работы">
            <button type="button" aria-pressed="true" data-mode="ask">Спросить ИИ</button>
            <button type="button" aria-pressed="false" data-mode="search">Поиск по документам</button>
        </div>
        <p id="fg-context" hidden></p>
        <div id="fg-conversation"></div>
        <p id="fg-message" role="status"></p>
        <a class="fg-link" id="fg-login" href="/vhod/?return=<?= rawurlencode($guidePath . '#assistant') ?>" hidden>Войти и продолжить</a>
        <form id="fg-question" method="post" autocomplete="off">
            <label for="fg-text" class="fg-hint">Ваш вопрос</label>
            <textarea class="ym-disable-keys" id="fg-text" rows="3" maxlength="500" required placeholder="<?= fgosEscape($guide['prompt']) ?>" aria-describedby="fg-privacy"></textarea>
            <p id="fg-privacy">Не указывайте имена, контакты и другие личные данные. Для ответа ИИ вопрос передаётся внешней модели. Проверьте выводы по ссылкам на пункты.</p>
            <div class="fg-submit">
                <button class="fg-button" type="submit"><span>Задать вопрос</span> <?= fgosIcon('arrow') ?></button>
                <span id="fg-allowance"><?= $isLoggedIn ? 'До 15 вопросов за 24 часа' : '3 вопроса без входа, до 15 после входа за 24 часа' ?></span>
                <button type="button" id="fg-reset" class="fg-link" hidden>Очистить</button>
            </div>
        </form>
        <div class="fg-prompts">
            <span>Попробуйте</span>
            <button type="button"><?= fgosEscape($guide['prompt']) ?></button>
            <button type="button">Что записать после наблюдения за игрой?</button>
        </div>
    </div>
</section>
<dialog id="fg-dialog" class="fg-dialog ym-hide-content" data-nosnippet aria-label="Пункт документа">
    <form method="dialog"><button class="fg-link" aria-label="Закрыть">Закрыть ×</button></form>
    <div aria-live="polite"></div>
</dialog>
