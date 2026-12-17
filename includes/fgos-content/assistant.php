<section class="fg-assistant fg-js ym-hide-content" data-nosnippet id="assistant" aria-labelledby="fg-assistant-title">
    <div class="fg-ai-intro">
        <h2 id="fg-assistant-title"><?= fgosIcon('ask') ?> <?= $school ? 'Помощник учителя' : ($home ? 'Помощник педагога' : 'Помощник воспитателя') ?></h2>
        <?php if ($school || $home): ?>
            <?php if ($school && $schoolProgram): ?>
                <p>Класс и предмет уже выбраны. Спросите о теме урока или найдите слова из программы через поиск по документам.</p>
            <?php elseif (!empty($schoolStage)): ?>
                <p>Для вопроса об уроке укажите класс и предмет. Если знаете номер пункта, его можно найти через поиск по документам.</p>
            <?php else: ?>
                <p>Напишите, для какого класса или возраста ищете ответ. Если знаете номер пункта, откройте поиск по документам.</p>
            <?php endif; ?>
            <?php if (empty($schoolStage)): ?>
                <label class="school-scope">Где искать
                    <select id="fg-stage"><option value="">Определить по вопросу</option>
                    <?php if ($home): ?><option value="do">Детский сад</option><?php endif; ?>
                    <?php foreach (SCHOOL_STAGES as $key=>[$name,$grades]): ?>
                        <option value="<?= $key ?>"><?= $name ?> · <?= $grades ?></option>
                    <?php endforeach; ?>
                    </select>
                </label>
            <?php else: ?>
                <p id="fg-scope"><?= SCHOOL_STAGES[$schoolStage][0] ?>
                    <?php if ($schoolProgram): ?> · <?= $schoolGrade ?> класс · <?= fgosEscape($schoolProgram['name']) ?> · <?= SCHOOL_LEVELS[$schoolLevel] ?><?php endif; ?>
                </p>
            <?php endif; ?>
        <?php elseif ($guide['file'] === 'career'): ?>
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
        <a class="fg-link" id="fg-login" href="/vhod/?return=<?= rawurlencode(($school && $schoolProgram ? schoolSubjectUrl($schoolProgram, $schoolGrade) : $guidePath) . '#assistant') ?>" hidden>Войти и продолжить</a>
        <form id="fg-question" method="post" autocomplete="off">
            <label for="fg-text" class="fg-hint">Ваш вопрос</label>
            <textarea class="ym-disable-keys" id="fg-text" rows="3" maxlength="500" required placeholder="<?= fgosEscape($guide['prompt']) ?>" aria-describedby="fg-privacy"></textarea>
            <p id="fg-privacy">Не указывайте имена, контакты и другие личные данные. В режиме «Спросить ИИ» вопрос получает внешняя модель. Ответ можно сверить с документом по ссылке.</p>
            <div class="fg-submit">
                <button class="fg-button" type="submit"><span>Задать вопрос</span> <?= fgosIcon('arrow') ?></button>
                <span id="fg-allowance"><?= $isLoggedIn ? 'До 15 вопросов за 24 часа' : '3 вопроса без входа, до 15 после входа за 24 часа' ?></span>
                <button type="button" id="fg-reset" class="fg-link" hidden>Очистить</button>
            </div>
        </form>
        <div class="fg-prompts">
            <span>Примеры вопросов</span>
            <button type="button"><?= fgosEscape($guide['prompt']) ?></button>
            <button type="button"><?= $school ? ('Как оценивают предметные результаты ' . (!empty($schoolStage) ? SCHOOL_STAGES[$schoolStage][2] : 'в 5 классе') . '?') : ($home ? 'Чему научится ученик в 5 классе по математике?' : 'Что записать после наблюдения за игрой?') ?></button>
        </div>
    </div>
</section>
<dialog id="fg-dialog" class="fg-dialog ym-hide-content" data-nosnippet aria-label="Пункт документа">
    <form method="dialog"><button class="fg-link" aria-label="Закрыть">Закрыть ×</button></form>
    <div aria-live="polite"></div>
</dialog>
