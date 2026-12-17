<aside class="fg-course" id="course" data-course="<?= (int)$offer['id'] ?>" aria-label="Обучение">
    <div>
        <?php if ($offer['program_type'] === 'pp'): ?>
            <span class="fg-kicker">Дистанционно · Диплом о переподготовке</span>
            <h3><?= fgosEscape($offer['title']) ?></h3>
            <p>В программе — дошкольная педагогика, возрастная психология и планирование занятий по ФГОС ДО и ФОП ДО.</p>
        <?php else: ?>
            <span class="fg-kicker">Повышение квалификации</span>
            <h2><?= fgosEscape($offer['title']) ?></h2>
        <?php endif; ?>
        <p><?= fgosEscape(Course::formatHours((int)$offer['hours'])) ?> · <?= number_format($offer['amount'], 0, ',', ' ') ?> ₽</p>
    </div>
    <a class="fg-button" href="<?= fgosEscape($offer['url']) ?>">Посмотреть программу <?= fgosIcon('arrow') ?></a>
</aside>
