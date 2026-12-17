<section id="navigator">
    <h2>Задачи по возрасту и области</h2>
    <div class="fg-picker" hidden>
        <label>Возраст детей
            <select id="fg-age">
            <?php foreach (FGOS_GUIDE_AGES as $number => $title): ?>
                <option value="<?= $number ?>" <?= $number === 6 ? 'selected' : '' ?>><?= fgosEscape($title) ?></option>
            <?php endforeach; ?>
            </select>
        </label>
        <label>Образовательная область
            <select id="fg-area">
            <?php foreach (FGOS_GUIDE_AREAS as $number => $title): ?>
                <option value="<?= $number ?>" <?= $number === 20 ? 'selected' : '' ?>><?= fgosEscape($title) ?></option>
            <?php endforeach; ?>
            </select>
        </label>
    </div>
    <?php $matrix = require __DIR__ . '/matrix.php'; ?>
    <div id="fg-examples" aria-live="polite">
        <?php foreach (FGOS_GUIDE_AREAS as $area => $areaLabel): ?>
        <?php foreach (FGOS_GUIDE_AGES as $age => $ageLabel):
            $row = $matrix[$area][$age];
            $point = $area . '.' . $age; ?>
            <div class="fg-example" id="fop-<?= $area ?>-<?= $age ?>">
                <h3><?= fgosEscape($areaLabel . ' · ' . $ageLabel) ?></h3>
                <p><strong>Задача.</strong> <?= fgosEscape($row['task']) ?> <?= fgosRef('fop', $point . '.1') ?></p>
                <p><strong>Содержание работы.</strong> <?= fgosEscape($row['content']) ?> <?= fgosRef('fop', $point . '.2') ?></p>
                <aside><strong>Попробуйте в группе</strong><p><?= fgosEscape($row['example']) ?></p></aside>
                <a class="fg-link" href="#fop-<?= $area ?>-<?= $age ?>">Ссылка на пример</a>
            </div>
        <?php endforeach; ?>
        <?php endforeach; ?>
    </div>
    <a href="#assistant" data-mode="ask" class="fg-link fg-js">Уточнить у помощника <?= fgosIcon('arrow') ?></a>
</section>
