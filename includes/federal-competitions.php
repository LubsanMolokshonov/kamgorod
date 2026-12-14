<?php
if (php_sapi_name() !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); die('CLI only'); }

/** Редакционный справочник в порядке показа. Ключ — постоянный slug карточки. */
function federalCompetitions(): array {
    static $competitions = null;
    if ($competitions === null) {
        $json = file_get_contents(__DIR__ . '/federal-competitions.json');
        if ($json === false) {
            throw new RuntimeException('Не удалось прочитать справочник федеральных конкурсов');
        }
        $competitions = array_column(json_decode($json, true, 512, JSON_THROW_ON_ERROR), null, 'slug');
    }
    return $competitions;
}

function federalCompetitionUrl(string $slug): string {
    return '/konkursy/federalnye/' . rawurlencode($slug) . '/';
}

function federalCompetitionNormalizeSearch(string $value): string {
    $value = str_replace('ё', 'е', mb_strtolower($value, 'UTF-8'));
    return trim(preg_replace('/[\s\p{Pd}"«»]+/u', ' ', $value) ?? '');
}

function federalCompetitionMatches(array $row, array $options, string $q = ''): bool {
    if (!in_array($options['ac'] ?? '', ['', 'pedagogi'], true)) return false;
    if (!in_array($options['category'] ?? '', ['', 'all', 'professional_mastery'], true)) return false;
    if (!empty($options['at']) && !in_array($options['at'], $row['stages'], true)) return false;
    if (!empty($options['as']) && !in_array($options['as'], $row['specializations'], true)) return false;

    $q = trim($q);
    if ($q === '') return true;
    $query = federalCompetitionNormalizeSearch(mb_substr($q, 0, 200, 'UTF-8'));
    if ($query === '') return false;
    $searchText = federalCompetitionNormalizeSearch(implode(' ', [
        $row['title'], $row['official_title'], $row['description'], $row['organizer'], $row['season'], ...$row['aliases'],
    ]));
    foreach (array_slice(explode(' ', $query), 0, 12) as $token) {
        if (!str_contains($searchText, $token)) return false;
    }
    return true;
}
