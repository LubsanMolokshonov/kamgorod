<?php
if (($h09['variant'] ?? null) !== 'B') return;
?>
<section class="autowebinar-section" id="h09-result" aria-labelledby="h09-title" tabindex="-1">
    <p class="h09-score">Правильных ответов — <?= (int)$quizResult['score'] ?> из <?= (int)$quizResult['total_questions'] ?></p>
    <h2 id="h09-title">Тест пройден. Проверьте имя и откройте сертификат</h2>
    <div class="h09-details">
        <span>ФИО на сертификате</span>
        <strong><?= htmlspecialchars($h09['full_name'] ?: 'Укажите ФИО при оформлении', ENT_QUOTES, 'UTF-8') ?></strong>
        <span><?= htmlspecialchars($webinar['title'], ENT_QUOTES, 'UTF-8') ?> · <?= $h09['hours'] ?> ч.</span>
    </div>
    <p class="h09-offer"><?= htmlspecialchars($h09['offer'], ENT_QUOTES, 'UTF-8') ?></p>
    <p class="h09-hint">На следующем шаге можно исправить ФИО и выбрать оформление.</p>
    <a class="btn-certificate-order" href="/pages/webinar-certificate.php?registration_id=<?= (int)$registrationId ?>"
       data-h09-token="<?= htmlspecialchars(generateCSRFToken(), ENT_QUOTES, 'UTF-8') ?>">Открыть сертификат</a>
</section>
<style>
#h09-result { scroll-margin-top: 96px; overflow-wrap: anywhere; color: #1f2937; gap: 0; }
#h09-result .h09-score { color: #047857; font-size: 15px; font-weight: 600; margin: 0 0 8px; }
#h09-result h2 { font-size: clamp(20px, 4vw, 24px); line-height: 1.3; margin: 0 0 20px; }
#h09-result .h09-details { display: grid; gap: 6px; background: #f5f3ff; border-radius: 10px; padding: 16px; }
#h09-result .h09-details span, #h09-result .h09-hint { font-size: 15px; color: #4b5563; }
#h09-result .h09-details strong, #h09-result .h09-offer { font-weight: 600; font-size: 18px; }
#h09-result .h09-offer { margin: 20px 0 6px; }
#h09-result .h09-hint { margin: 0 0 16px; }
#h09-result .btn-certificate-order { text-align: center; box-sizing: border-box; max-width: 100%; }
@media (max-width: 480px) {
    #h09-result .btn-certificate-order { width: 100%; padding-inline: 8px; }
}
</style>
