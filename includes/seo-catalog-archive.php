<?php
declare(strict_types=1);

function seoCatalogArchive(): array
{
    static $registry;
    return $registry ??= json_decode(file_get_contents(__DIR__ . '/seo-catalog-archive.json'), true, 512, JSON_THROW_ON_ERROR);
}

function seoCatalogArchiveLanding(string $path): array
{
    return seoCatalogArchive()['landings'][$path] ?? [];
}

function olympiadVisibleAudience(array $olympiad): string
{
    $path = '/olimpiady/' . rawurlencode($olympiad['slug']) . '/';
    return seoCatalogArchive()['olympiad_labels'][$path] ?? Olympiad::getAudienceLabel($olympiad['target_audience'] ?? '');
}

function renderArchiveCatalogInfo(array $copy): void
{
    if (!$copy) return;
    ?>
    <section class="rd-section"><div class="rd-wrap">
      <h2 class="rd-section-title"><?= htmlspecialchars($copy['info_h2'], ENT_QUOTES, 'UTF-8') ?></h2>
      <?php foreach ($copy['info_paragraphs'] as $paragraph): ?>
        <p><?= htmlspecialchars($paragraph, ENT_QUOTES, 'UTF-8') ?></p>
      <?php endforeach; ?>
    </div></section>
    <?php
}

function renderArchiveCatalogLinks(array $copy): void
{
    if (empty($copy['links'])) return;
    ?>
    <div class="rd-wrap">
      <nav class="seo-actions" aria-label="Ссылки по теме">
        <?php foreach ($copy['links'] as $link): ?>
          <a href="<?= htmlspecialchars($link['href'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($link['text'], ENT_QUOTES, 'UTF-8') ?></a>
        <?php endforeach; ?>
      </nav>
    </div>
    <?php
}

/** Практические примеры и таблица выбора для тематических страниц конкурсов. */
function renderCompetitionGuide(array $guide): void
{
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    ?>
    <section class="rd-section" id="competition-guide" aria-labelledby="competition-guide-title">
      <div class="rd-wrap">
        <h2 class="rd-section-title" id="competition-guide-title"><?= $escape($guide['heading']) ?></h2>
        <table aria-labelledby="competition-guide-title">
          <thead><tr>
            <?php foreach ($guide['columns'] as $label): ?>
              <th scope="col"><?= $escape($label) ?></th>
            <?php endforeach; ?>
          </tr></thead>
          <tbody>
            <?php foreach ($guide['rows'] as [$work, $tip]): ?>
              <tr><th scope="row"><?= $escape($work) ?></th><td><?= $escape($tip) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
        <p><?= $escape($guide['advice']) ?></p>
        <h3>Примеры номинаций</h3>
        <ul>
          <?php foreach ($guide['examples'] as $example): ?>
            <li><a href="/konkursy/<?= rawurlencode($example['slug']) ?>/"><?= $escape($example['name']) ?></a>.
              <?= $escape($example['details']) ?></li>
          <?php endforeach; ?>
        </ul>
        <p><?= $escape(competitionProcessText()) ?></p>
        <a href="/konkursy/">Другие направления конкурсов</a>
      </div>
    </section>
    <?php
}
