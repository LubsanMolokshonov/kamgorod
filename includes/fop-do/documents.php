<?php
declare(strict_types=1);

use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

require_once __DIR__ . '/../../vendor/autoload.php';

function fopDocument(string $title, string $subtitle): array
{
    Settings::setOutputEscapingEnabled(true);
    $word = new PhpWord();
    $word->setDefaultFontName('Calibri');
    $word->setDefaultFontSize(11);
    $word->getDocInfo()->setCreator('ФГОС-практикум')->setTitle($title);
    $section = $word->addSection([
        'marginLeft' => 1000, 'marginRight' => 1000, 'marginTop' => 900, 'marginBottom' => 900,
    ]);
    $section->addText($title, ['bold' => true, 'size' => 18, 'color' => '172C71'], ['spaceAfter' => 70]);
    $section->addText($subtitle, ['bold' => true, 'size' => 12], ['spaceAfter' => 140]);
    $section->addFooter()->addPreserveText('ФГОС-практикум     /     {PAGE}', ['size' => 9, 'color' => '525D78']);
    return [$word, $section];
}

function fopDocumentTable(Section $section, array $head, array $rows, array $widths): void
{
    $table = $section->addTable(['borderSize' => 5, 'borderColor' => 'BDCADB', 'cellMargin' => 80]);
    foreach (array_merge([$head], array_values($rows)) as $i => $row) {
        $table->addRow(null, ['tblHeader' => $i === 0, 'cantSplit' => true]);
        foreach ($row as $col => $text) {
            $cell = $table->addCell($widths[$col], ['bgColor' => $i === 0 ? 'E6EEF9' : 'FFFFFF']);
            $cell->addText($text, ['size' => 11, 'bold' => $i === 0 || $col === 0], ['spaceAfter' => 20]);
        }
    }
}

function fopSendDocument(PhpWord $word, string $file): void
{
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $file . '.docx"');
    header('X-Robots-Tag: noindex');
    IOFactory::createWriter($word, 'Word2007')->save('php://output');
}

function fopDownloadSchedule(string $caption, array $schedule, string $note): void
{
    [$word, $section] = fopDocument('Пример режима дня в детском саду', $caption);
    fopDocumentTable($section, ['Время', 'Распорядок группы'], $schedule, [2000, 7800]);
    $section->addText($note . ' Основа — п. 35 ФОП ДО.', ['size' => 10], ['spaceBefore' => 150]);
    fopSendDocument($word, 'rezhim-dnya');
}

function fopDownloadProgram(string $group, string $period, array $sections, array $plan, bool $blank): void
{
    $kind = $blank ? 'Шаблон' : 'Образец';
    [$word, $page] = fopDocument('Рабочая программа воспитателя', "$kind · $group · $period учебный год");
    $page->addText(FOP_PROGRAM_NOTE);
    if ($blank) {
        $page->addText('Детский сад ___________________     Воспитатель ___________________');
        $page->addText('Замените подсказки в скобках своим текстом.');
    }
    $style = ['bold' => true, 'size' => 14, 'color' => '172C71'];
    foreach ($sections as $name => $items) {
        $page->addText($name, $style, ['keepNext' => true, 'spaceBefore' => 160]);
        $rows = [];
        foreach ($items as [$label, $example, $prompt]) {
            $rows[] = [$label, $blank ? "[$prompt]" : $example];
        }
        fopDocumentTable($page, ['Направление', 'Содержание'], $rows, [2850, 6950]);
    }
    $page->addPageBreak();
    $page->addText('Приложение. Тематический план на год', $style);
    $rows = [];
    foreach ($plan as [$name, $theme, $activity]) {
        $rows[] = [$name, $blank ? '[Тема]' : $theme, $blank ? '[Игра, материалы, действия детей и взрослого]' : $activity];
    }
    fopDocumentTable($page, ['Месяц', 'Тема', 'Пример совместного дела'], $rows, [1500, 2150, 6150]);
    $page->addText('Основа — ФОП ДО, приказ Минпросвещения России от 25.11.2022 № 1028. Темы и игры предложены редакцией.', ['size' => 10], ['spaceBefore' => 140]);
    fopSendDocument($word, $blank ? 'programma-shablon' : 'programma-obrazec');
}
