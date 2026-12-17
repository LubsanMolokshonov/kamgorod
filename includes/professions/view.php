<?php
declare(strict_types=1);

$esc = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$profiles = array_column($guide['profiles'], null, 'id');
$labels = ['dou'=>'Детский сад','primary'=>'Начальная школа','subjects'=>'Школьные предметы',
    'education'=>'Воспитание и кружки','support'=>'Сопровождение','special'=>'Логопедия и дефектология','leadership'=>'Управление'];
$pick = static function(string $name, string $label, string $all, array $list) use ($esc) { ?>
    <label><?= $esc($label) ?><select name="<?= $esc($name) ?>">
        <?php if ($all !== ''): ?><option value=""><?= $esc($all) ?></option><?php endif; ?>
        <?php foreach ($list as $key=>$value): ?><option value="<?= $esc((string)$key) ?>"><?= $esc($value) ?></option><?php endforeach; ?>
    </select></label>
<?php };
$references = static function(array $keys) use ($guide, $esc) { ?>
    <details class="pn-sources"><summary>Документы и требования</summary>
        <?php foreach (array_unique($keys) as $key): $source=$guide['sources'][$key]; ?>
            <a href="<?= $esc($source['url']) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($source['label']) ?> ↗</a>
        <?php endforeach; ?>
    </details>
<?php };
$courseLink = static function(int $id) use ($offers, $esc) {
    if (!isset($offers[$id])) return;
    $offer = $offers[$id];
    $pp = $offer['program_type'] === 'pp';
    ?>
    <div class="pn-offer<?= $pp ? '' : ' pn-kpk' ?>">
        <a data-course="<?= $id ?>" data-kind="<?= $pp ? 'pp' : 'kpk' ?>" href="<?= $esc($offer['url']) ?>">
            <span><?= $pp ? 'Переподготовка · диплом' : 'Повышение квалификации · удостоверение' ?></span>
            <strong><?= $esc($offer['title']) ?></strong>
            <span class="pn-price"><?= (int)$offer['hours'] ?> ч · <?= $esc(formatRub($offer['amount'])) ?> <b>Открыть курс →</b></span>
        </a>
        <a class="pn-consult" data-consult="<?= $id ?>" href="<?= $esc($offer['url']) ?>#consultationInlineForm">Получить консультацию</a>
    </div>
<?php };
$question = static function(string $text) use ($esc) { ?>
    <aside class="pn-ask"><strong>Что спросить</strong><p><?= $esc($text) ?></p></aside>
<?php };
$caution = static function() use ($guide,$esc) { ?>
    <p class="pn-note">Для работы по основной общеобразовательной программе до оплаты проверьте, где можно пройти обучение по <a href="<?= $esc($guide['sources']['s36']['url']) ?>" target="_blank" rel="noopener noreferrer">ч. 5.2 ст. 47 закона об образовании</a>.</p>
<?php };
?>
<div class="pn rd-wrap" id="professions">
    <section class="pn-hero">
        <div>
            <h1>Навигатор педагогических профессий</h1>
            <p>Переходите из детского сада в школу или выбираете первую работу? Сравните обязанности, узнайте, что проверить в дипломе и чему можно научиться на курсах.</p>
            <nav aria-label="В навигаторе">
                <a class="pn-primary" href="/professii/#vybor">Подобрать профессию ↓</a>
                <a href="/professii/#marshruty">10 маршрутов</a><a href="/professii/#proverka">Чек-лист</a>
            </nav>
        </div>
        <img src="<?= $esc(assetUrl('/assets/images/professions-compass.svg')) ?>" alt="" width="540" height="330">
    </section>

    <section id="vybor">
        <div class="pn-heading">
            <h2>Профессии и профили <span id="pn-total" aria-live="polite"><?= count($profiles) ?></span></h2>
            <button type="button" class="pn-js pn-reset" data-reset>Сбросить фильтры</button>
        </div>
        <div class="pn-controls pn-js">
            <label class="pn-search">Поиск
                <input type="search" placeholder="Например, логопед" maxlength="90" autocomplete="off" name="profession">
            </label>
            <?php $pick('group','Направление','Любое',$guide['groups']);
                $pick('age','С кем работать','Любой возраст',$guide['ages']);
                $pick('path','Ваше образование','Любой профиль',$guide['paths']);
                $pick('goal','Ваша цель','Знакомство',['transition'=>'Сменить профессию','skill'=>'Освоить навык']); ?>
        </div>
        <p class="pn-note"><span class="pn-js pn-tip">Сравните до трёх профессий. </span>Подойдёт ли ваш диплом для конкретной вакансии, уточните у работодателя.</p>
        <noscript>Откройте «Требования и курсы» в интересующей карточке. Для сравнения и фильтров понадобится JavaScript.</noscript>
        <div id="pn-empty" hidden>По вашему запросу ничего не нашлось. <button type="button" data-reset>Сбросить фильтры</button></div>
        <div class="pn-grid">
        <?php foreach ($profiles as $p):
            $id = $p['id'];
            $related = array_filter($guide['routes'], static fn($r)=>in_array($id, $r['profiles'], true));
            ?>
            <article class="pn-card" id="<?= $esc($p['slug']) ?>" data-profile="<?= $id ?>" data-group="<?= $esc($p['group']) ?>"
                data-ages="<?= $esc(implode(' ', $p['ages'])) ?>" data-paths="<?= $esc(implode(' ', $p['paths'])) ?>">
                <div class="pn-tags">
                    <span class="pn-tag"><?= $esc($labels[$p['group']]) ?></span>
                    <button class="pn-js pn-add" type="button" aria-label="Сравнить — <?= $esc($p['name']) ?>" aria-pressed="false">+ Сравнить</button>
                </div>
                <h3><?= $esc($p['name']) ?></h3>
                <p class="pn-preview"><?= $esc($p['work']) ?></p>
                <details class="pn-detail">
                    <summary>Требования и курсы <span aria-hidden="true">→</span></summary>
                    <div class="pn-content">
                        <p data-part="work"><?= $esc($p['work']) ?></p>
                        <section><h4>Какое образование нужно</h4><p data-part="education"><?= $esc($p['education']) ?></p></section>
                        <section class="pn-change">
                            <h4>Если меняете профессию</h4>
                            <p data-part="transition"><?= $esc($p['transition']) ?></p>
                            <?php if (isset($offers[$id])): $courseLink($id); else: ?>
                                <a href="/kursy/perepodgotovka/">Проверить доступные программы переподготовки →</a>
                            <?php endif; ?>
                        </section>
                        <section class="pn-skill">
                            <h4>Если уже работаете по специальности</h4>
                            <p data-part="skill"><?= $esc($p['skill']) ?></p>
                            <?php if (array_intersect_key($offers, array_flip($p['kpk']))):
                                foreach ($p['kpk'] as $courseId) $courseLink($courseId);
                            else: ?>
                                <a href="/kursy/povyshenie-kvalifikatsii/">Проверить доступные курсы повышения квалификации →</a>
                            <?php endif; ?>
                        </section>
                        <?php $question($p['question']); $caution(); ?>
                        <?php if ($id === 64): ?><a href="/fgos/kak-stat-vospitatelem/">Как стать воспитателем детского сада →</a><?php endif; ?>
                        <?php foreach ($related as $r): ?><a href="#<?= $esc($r['slug']) ?>"><?= $esc($r['title']) ?> →</a><?php endforeach; ?>
                        <a href="#proverka">Что проверить перед записью →</a>
                        <?php $references($p['sources']); ?>
                    </div>
                </details>
            </article>
        <?php endforeach; ?>
        </div>
        <button class="pn-secondary pn-js" type="button" id="pn-more" hidden>Показать все</button>
    </section>

    <section id="marshruty">
        <h2>Как сменить работу в образовании</h2>
        <div class="pn-paths">
        <?php foreach ($guide['routes'] as $route): ?>
            <details class="pn-detail pn-route" id="<?= $esc($route['slug']) ?>">
                <summary><?= $esc($route['title']) ?><span aria-hidden="true">→</span></summary>
                <div class="pn-content">
                    <p><?= $esc($route['summary']) ?></p>
                    <ol>
                        <?php foreach ($route['steps'] as $step): ?>
                            <li><h4><?= $esc($step['title']) ?></h4><p><?= $esc($step['text']) ?></p></li>
                        <?php endforeach; ?>
                    </ol>
                    <?php $question($route['question']); ?>
                    <h4>Какое обучение рассмотреть</h4>
                    <?php foreach ($route['offers'] as $option): if (!isset($offers[$option['id']])) continue; ?>
                        <section><p><?= $esc($option['why']) ?></p><?php $courseLink($option['id']); ?></section>
                    <?php endforeach; ?>
                    <?php if (!array_intersect_key($offers, array_flip(array_column($route['offers'], 'id')))): ?>
                        <a href="/kursy/">Проверить доступные программы →</a>
                    <?php endif; ?>
                    <?php $caution(); ?>
                    <h4>Подробнее о работе</h4>
                    <?php foreach ($route['profiles'] as $id): ?>
                        <a href="#<?= $esc($profiles[$id]['slug']) ?>"><?= $esc($profiles[$id]['name']) ?> →</a>
                    <?php endforeach; ?>
                    <?php $references($route['sources']); ?>
                </div>
            </details>
        <?php endforeach; ?>
        </div>
    </section>

    <?php require __DIR__ . '/checklist.php'; ?>
    <aside class="pn-tray" hidden>
        <span role="status"></span>
        <button type="button" class="pn-primary" data-compare>Сравнить</button>
        <button type="button" data-clear>Очистить</button>
    </aside>
    <dialog aria-labelledby="pn-title" class="pn-dialog">
        <div class="pn-bar"><h2 id="pn-title"></h2><button type="button" aria-label="Закрыть" data-close>×</button></div>
        <p class="pn-swipe" hidden>Листайте в сторону, чтобы сравнить профессии →</p>
        <div class="pn-body"></div>
    </dialog>
</div>

<aside class="pn-chat rd-wrap" hidden>
    <div><strong>Остались вопросы?</strong> Обсудите выбор программы с ИИ-консультантом.</div>
</aside>
