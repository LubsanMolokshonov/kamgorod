<?php
if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/catalog-seo.php';
require_once __DIR__ . '/competition-presentation.php';
require_once __DIR__ . '/../classes/AudienceCategory.php';

function renderCompetitionCatalogFilters(PDO $pdo, array $options, string $search): string {
    $escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $labels = COMPETITION_CATEGORIES + ['professional_mastery' => 'Профессиональное мастерство'];
    $audience = new AudienceCategory($pdo);
    $role = !empty($options['ac']) ? $audience->getBySlug($options['ac']) : null;
    $roles = array_column(array_map('competitionAudienceCategory', $audience->getAll()), 'name', 'slug');
    $specializations = $levels = [];
    if ($role) {
        $specializations = array_column($audience->getSpecializations($role['id']), 'name', 'slug');
        $levels = array_column($audience->getAudienceTypes($role['id']), 'name', 'slug');
    }

    $groups = [
        'organizer' => ['Организатор', ['' => 'Все', 'portal' => 'ФГОС-практикум', 'minpros' => 'Минпросвещения России']],
        'category' => ['Категория', ['' => 'Все конкурсы'] + $labels],
        'ac' => ['Аудитория', ['' => 'Все аудитории'] + $roles],
        'as' => ['Предмет / специализация', ['' => 'Все специализации'] + $specializations],
        'at' => ['Уровень', ['' => 'Все уровни'] + $levels],
    ];

    ob_start();
    foreach ($groups as $key => [$heading, $choices]) {
        $links = [];
        $selected = $options[$key] ?? '';
        foreach ($choices as $value => $label) {
            $target = array_replace($options, [$key => (string)$value]);
            if ($key === 'ac') $target = array_diff_key($target, ['at' => true, 'as' => true]);
            $active = (string)$value === $selected;
            if (!$active && !empty($target['as']) && !empty($target['at']) && !catalogOptionsExist($pdo, $target, true)) {
                if ($key !== 'organizer') continue;
                unset($target['as']);
            }
            if (!$active && $key !== 'organizer' && $value !== '') {
                if (!CatalogListing::competitionCatalog($pdo, $target, $search)->hasResults()) continue;
            }
            $url = buildSeoUrl('konkursy', $target);
            if ($search !== '') $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query(['q' => $search]);
            $links[] = [$url, $label, $active];
        }
        if (count($links) < 2 && $selected === '') continue;
        ?>
        <h4><?= $escape($heading) ?></h4>
        <div class="rd-chip-list">
          <?php foreach ($links as [$url, $label, $active]): ?>
            <div class="rd-chip-row<?= $active ? ' active' : '' ?>">
              <label><a href="<?= $escape($url) ?>"<?= $active ? ' aria-current="true"' : '' ?> style="text-decoration:none;color:inherit;"><?= $escape($label) ?></a></label>
            </div>
          <?php endforeach; ?>
        </div>
        <?php
    }
    ?>
    <a href="/konkursy/" class="rd-reset-btn">Сбросить фильтры</a>
    <?php
    return ob_get_clean();
}
