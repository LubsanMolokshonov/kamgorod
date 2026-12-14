<?php

require_once __DIR__ . '/url-helper.php';
require_once __DIR__ . '/../classes/CoursePriceAB.php';
require_once __DIR__ . '/installment-helper.php';

function catalogChoiceContent(string $path): ?array
{
    static $pages = null;
    $pages ??= json_decode(file_get_contents(__DIR__ . '/catalog-choice-content.json'), true, 512, JSON_THROW_ON_ERROR);
    return $pages['/' . trim($path, '/') . '/'] ?? null;
}

function catalogChoiceEscape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

/** Разметка внутри блоков ограничена проверенным редакционным файлом из Git. */
function renderCatalogChoiceContent(array $content, array $visibleCourses = [], ?string $heading = null): void
{
    $coursesBySlug = array_column($visibleCourses, null, 'slug');
    $render = $heading === null;
    foreach ($content['blocks'] as $block) {
        $tag = $block['tag'] ?? null;
        if ($tag === 'h2' && $heading !== null) {
            if ($render) {
                break;
            }
            $render = $block['html'] === $heading;
        }
        if (!$render) {
            continue;
        }
        if (isset($block['courses']) && $coursesBySlug) {
            $priceVariant = CoursePriceAB::getVariant();
            $rows = [];
            foreach ($block['courses'] as $example) {
                $course = $coursesBySlug[$example['slug']] ?? null;
                if (!$course || !($url = getCourseUrl($course['slug'], $course['id']))) {
                    continue;
                }
                $rows[] = [
                    '<a href="' . catalogChoiceEscape($url) . '">' . catalogChoiceEscape($course['title']) . '</a>',
                    catalogChoiceEscape($example['purpose']),
                    (string)(int)$course['hours'],
                    $course['program_type'] === 'pp' ? 'Диплом о профессиональной переподготовке' : 'Удостоверение о повышении квалификации',
                    catalogChoiceEscape(formatRub(CoursePriceAB::getAdjustedPrice((float)$course['price'], $priceVariant, $course['program_type']))),
                ];
            }
            if ($rows) {
                renderCatalogChoiceTable(['Программа', 'Задача', 'Часы', 'Документ', 'Стоимость'], $rows);
            }
        } elseif (isset($block['columns'])) {
            renderCatalogChoiceTable($block['columns'], $block['rows']);
        } elseif (in_array($tag, ['ul', 'ol'], true)) {
            echo '<' . $tag . '><li>' . implode('</li><li>', $block['items']) . '</li></' . $tag . '>';
        } elseif (in_array($tag, ['h2', 'p'], true)) {
            echo '<' . $tag . '>' . $block['html'] . '</' . $tag . '>';
        }
    }
}

function renderCatalogChoiceTable(array $columns, array $rows): void
{
    ?>
    <div class="catalog-choice-table" role="region" aria-label="Таблица выбора" tabindex="0">
        <table>
            <thead><tr>
                <?php foreach ($columns as $column): ?><th scope="col"><?= catalogChoiceEscape($column) ?></th><?php endforeach; ?>
            </tr></thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr><?php foreach ($row as $cell): ?><td><?= $cell ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}
