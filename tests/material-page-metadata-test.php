<?php

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

require_once __DIR__ . '/../classes/Material.php';

function assertMaterialMetadata(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "OK: {$message}\n";
}

$material = [
    'type_name' => 'Презентация',
    'type_format' => 'pptx',
    'file_format' => 'pdf',
    'title' => 'А. С. Пушкин: цикл «Повести покойного Ивана Петровича Белкина» и образ маленького человека',
    'description' => 'Слайды и вопросы для обсуждения повести.',
    'ai_params_json' => '{"class":"7 класс","subject":"Литература"}',
];
$structuredContent = ['slides' => [['title' => 'Тема']]];
$actualFormat = Material::downloadFormat($material, $structuredContent);
$metadata = Material::buildMetadata($material, [], $actualFormat, 'ФГОС-практикум');
assertMaterialMetadata($actualFormat === 'pptx' && str_contains($metadata['description'], 'PPTX'), 'презентация со структурированными данными скачивается в PPTX');
assertMaterialMetadata(
    str_starts_with($metadata['title'], 'Презентация, 7 класс — ')
        && str_ends_with($metadata['title'], '… | ФГОС-практикум')
        && mb_strlen($metadata['title']) <= 100,
    'длинная тема сокращается с сохранением типа, класса и бренда'
);
assertMaterialMetadata(str_contains($metadata['description'], 'Литература'), 'предмет берётся из настроек материала');

$legacyFormat = Material::downloadFormat($material, null);
$legacy = array_replace($material, ['ai_params_json' => '{"class":"7 лет"}']);
$legacyMetadata = Material::buildMetadata($legacy, [['tag_type' => 'subject', 'name' => 'Литература']], $legacyFormat, 'ФГОС-практикум');
assertMaterialMetadata($legacyFormat === 'pdf' && str_contains($legacyMetadata['description'], 'PDF'), 'старая презентация без структуры скачивается в PDF');
assertMaterialMetadata($legacyMetadata['grade'] === null && str_contains($legacyMetadata['description'], 'Литература'), 'возраст не подменяет класс, предмет можно взять из предметного тега');
assertMaterialMetadata(
    Material::downloadFormat(['type_format' => 'docx'], ['stages' => [['name' => 'Начало']]]) === 'docx',
    'конспект со структурированными данными скачивается в DOCX'
);
