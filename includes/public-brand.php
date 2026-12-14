<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

/** Меняем только подпись сайта в SEO-полях. Оригинальные названия работ, организаций и документов сохраняются. */
function portalTitle(string $title): string
{
    $title = str_replace('ФГОС-Практикум', PUBLIC_SITE_NAME, $title);
    $brand = '(?:ФГОС[.-]Практикум|ФГОС[.]ПРО|Педагогический портал|Каменный город)';
    return preg_replace('~(?:\s+[|—–-]\s+' . $brand . ')+\s*$~iu', ' | ' . PUBLIC_SITE_NAME, $title);
}

function portalPublicationByline(array $publication): string
{
    $name = (string)($publication['author_name'] ?? '');
    if (($publication['source'] ?? '') === 'blog' && preg_match('~^Редакция(?:\s|$)~iu', $name)) {
        return 'Редакция ФГОС-практикума';
    }
    return $name;
}

function portalSchemaBrand(array $schema): array
{
    foreach ($schema as $key => $value) {
        if (is_array($value)) {
            $schema[$key] = portalSchemaBrand($value);
        }
    }
    $type = $schema['@type'] ?? '';
    if (isset($schema['name']) && is_string($schema['name'])) {
        if (in_array($type, ['WebSite', 'Organization', 'EducationalOrganization', 'Brand'], true)
            && in_array($schema['name'], [SITE_NAME, 'Педагогический портал', 'ФГОС.ПРО', 'ФГОС.про', 'ФГОС-Практикум'], true)) {
            $schema['name'] = PUBLIC_SITE_NAME;
        } elseif (in_array($type, ['WebPage', 'CollectionPage', 'ProfilePage'], true)) {
            $schema['name'] = portalTitle($schema['name']);
        }
    }
    return $schema;
}
