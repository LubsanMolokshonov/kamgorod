<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Settings;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/fgos-school/catalog.php';

Settings::setOutputEscapingEnabled(true);

function lessonHeading(Section $page, array $lesson, array $program, string $kind): void
{
    $caption = $program['name'] . ', ' . $lesson['grade'] . ' класс';
    if ($lesson['level'] === 'advanced') $caption .= ', углублённый уровень';
    $page->addText($caption, ['bold'=>true,'color'=>'136753','size'=>11], ['spaceAfter'=>70]);
    $page->addTitle($lesson['title'], 0);
    $page->addText($kind, ['color'=>'264399','bold'=>true,'size'=>13], ['spaceAfter'=>190]);
}

function lessonDocument(array $lesson, array $program, string $file): PhpWord
{
    $doc = new PhpWord();
    $doc->setDefaultFontName('Calibri');
    $doc->setDefaultFontSize(12);
    $doc->setDefaultParagraphStyle(['spaceAfter'=>90,'lineHeight'=>1.12]);
    $doc->getDocInfo()->setCreator('ФГОС-практикум')->setTitle($lesson['title'])->setSubject(SCHOOL_DOWNLOADS[$file]);
    $doc->addTitleStyle(0,['bold'=>true,'size'=>19,'color'=>'162D52'],['spaceAfter'=>90,'keepNext'=>true]);
    $doc->addTitleStyle(1,['bold'=>true,'size'=>14,'color'=>'162D52'],['spaceBefore'=>160,'spaceAfter'=>90,'keepNext'=>true]);
    $page = $doc->addSection(['paperSize'=>'A4','marginLeft'=>1100,'marginRight'=>1050,'marginTop'=>1000,'marginBottom'=>1100]);
    $page->addFooter()->addPreserveText('ФГОС-практикум     /     fgos.pro     /     {PAGE}', ['color'=>'51657B','size'=>9]);
    $first = $lesson['grade'] === 1;
    if ($file === 'plan.docx') {
        lessonHeading($page,$lesson,$program,'План урока для учителя');
        $page->addTitle('Что проверим в конце урока',1);
        $page->addText($lesson['goal']);
        $page->addText('Универсальное учебное действие. ' . $lesson['uud']);
        $page->addTitle('Что понадобится',1);
        $page->addText($lesson['materials']);
        $page->addTitle('Ход урока · ' . ($first ? 35 : 40) . ' минут',1);
        [$practice, $discussion] = match ($lesson['subject']) {
            'matematika' => [
                'После первого задания сравните две записи на доске. Попросите класс объяснить, что означает каждое число или знак. Дальше ребята решают самостоятельно.',
                'Вернитесь к первому вопросу. Как убедиться, что ответ верный? Попросите показать проверку на одном примере.',
            ],
            'russkiy-yazyk' => [
                'Первое задание разберите в паре. Один ученик предлагает ответ, второй находит в слове или фразе подсказку. Остальные задания каждый выполняет сам.',
                'Выберите два ответа, в которых класс разошёлся. Какой пример поможет разрешить спор?',
            ],
            'literatura','literaturnoe-chtenie' => [
                'Прочитайте первое задание вместе. Дайте время найти в тексте слова, на которые можно опереться в ответе. Остальные задания предложите выполнить самостоятельно.',
                'Попросите прочитать вслух одну фразу, которую в первый раз легко было пропустить. Что она помогла понять?',
            ],
            'istoriya' => [
                'В первом задании обсудите, какие сведения даны и что предстоит выяснить. Остальные задания ученики выполняют самостоятельно. Попросите отметить, на какой факт опирается ответ.',
                'Снова задайте первый вопрос. Какая подробность теперь помогает точнее на него ответить?',
            ],
            'okruzhayushchiy-mir' => [
                'После первого задания попросите соседей по парте сравнить, что они заметили. Дайте время дополнить ответ. Остальные задания ребята выполняют сами.',
                'Попросите привести свой пример и объяснить, по какому признаку он подходит к теме урока.',
            ],
        };
        $steps = [
            ['Вопрос классу',4,$lesson['start']],
            ['Общий разбор',$first ? 7 : 9,$lesson['demo']],
            ['Рабочий лист',$first ? 10 : 12,$first ? 'Читайте задания по одному. Оставляйте время на рисунок или устный ответ. Прежде чем перейти к следующему заданию, попросите ребёнка объяснить свой выбор.' : $practice],
            ['Проверочная',$first ? 10 : 11,'Ученикам раздайте только первую страницу. На второй есть ответы для учителя.' . ($first ? ' Прочитайте задания вслух.' : ' Попросите отметить вопрос, над которым пришлось подумать дольше всего.')],
            ['Обсуждение',4,$discussion],
        ];
        foreach ($steps as [$label,$minutes,$text]) {
            $line = $page->addTextRun(['spaceBefore'=>75,'spaceAfter'=>100]);
            $line->addText("$label, $minutes мин. ", ['bold'=>true]);
            $line->addText($text);
        }
        $page->addPageBreak();
        $page->addTitle('Разбор рабочего листа',1);
        $table = $page->addTable(['borderSize'=>5,'borderColor'=>'C1CCD9','cellMargin'=>110]);
        foreach (array_merge([['Задание','Возможный ответ']],$lesson['practice']) as $n=>$pair) {
            $table->addRow(null,['tblHeader'=>$n===0,'cantSplit'=>true]);
            foreach ($pair as $i=>$text) {
                $cell = $table->addCell($i===0 ? 4950 : 4700,['bgColor'=>$n ? 'FFFFFF':'E6EEF9']);
                $cell->addText($text,['bold'=>$n===0,'size'=>11.5],['spaceAfter'=>30]);
            }
        }
        $page->addTitle('Если возникла ошибка',1);
        $page->addText($lesson['support']);
        $page->addTitle('Для тех, кто справился раньше',1);
        $page->addText($lesson['extra']);
        $page->addTitle('Тема в программе',1);
        $rows = array_filter(schoolRecords($program['id']), static fn($r)=>$r['kind']==='content' && $r['grade']===$lesson['grade']);
        $row = schoolExcerpt($rows,$lesson['keywords']);
        $page->addLink($program['url'] . ($row ? '#page='.$row['page'] : ''),
            'Федеральная рабочая программа. ' . $program['name'] . ($row ? ', с. '.$row['page'] : ''),
            ['color'=>'203FAF','underline'=>'single','size'=>11]);
        $page->addText('Это пример урока. Время на обсуждение и самостоятельную работу можно менять.', ['size'=>10.5]);
        return $doc;
    }
    $test = $file === 'proverka.docx';
    $tasks = $lesson[$test ? 'check' : 'practice'];
    lessonHeading($page,$lesson,$program,$test ? 'Проверочная работа' : 'Рабочий лист');
    $page->addText('Имя и фамилия __________________________________    Дата __________');
    $page->addText($first ? 'Послушай учителя. Выполни задания по порядку.' :
        ($lesson['grade'] <= 4 ? 'Запиши ответы. Если места мало, продолжи на обороте листа.' :
        'Запишите ответы. Если места мало, продолжите на обороте листа.'));
    foreach ($tasks as $i=>[$task]) {
        $page->addText(($i+1) . '. ' . $task,['bold'=>true,'size'=>$first ? 14 : 12.5],['spaceBefore'=>180,'spaceAfter'=>80,'keepNext'=>true]);
        for ($j=0; $j<4; $j++) {
            $page->addText(' ',[],['borderBottomSize'=>5,'borderBottomColor'=>'A5B6C7','spaceBefore'=>145,'spaceAfter'=>45]);
        }
    }
    $page->addText('Самопроверка', ['size'=>13,'bold'=>true,'color'=>'162D52'], ['spaceBefore'=>220,'spaceAfter'=>65]);
    $page->addText('□ Все ответы проверены.     □ Хочу ещё раз разобрать задание № _____.');
    if ($test) {
        $page->addPageBreak();
        lessonHeading($page,$lesson,$program,'Для учителя. Ответы и критерии');
        $page->addText($lesson['goal']);
        foreach ($tasks as $i=>[$task,$answer]) {
            $page->addTitle('Задание ' . ($i+1),1);
            $page->addText($task,['italic'=>true,'color'=>'344863']);
            $page->addText($answer);
        }
        $page->addTitle('Что обсудить с учеником',1);
        $page->addText('Засчитывайте и другие верные ответы. Если в задании требуется объяснение, а ученик дал только ответ, спросите, как он к нему пришёл.');
        $page->addText($lesson['support']);
    }
    return $doc;
}

function packLessons(string $destination, array $files): void
{
    $zip = new ZipArchive();
    if ($zip->open($destination,ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException($destination);
    foreach ($files as $name=>$path) {
        if (!$zip->addFile($path,$name)) throw new RuntimeException($name);
    }
    if (!$zip->close()) throw new RuntimeException($destination);
}

$folder = dirname(__DIR__) . SCHOOL_FILES;
if (!is_dir($folder)) mkdir($folder,0755,true);
$all = [];
$lessons = schoolLessons();
if (count($lessons)!==49) throw new RuntimeException('Нужны все 49 комплектов');
foreach ($lessons as $id=>$lesson) {
    $program = schoolProgram($lesson['grade'],$lesson['subject'],$lesson['level']);
    if (!$program || !preg_match('/^[a-z0-9-]+$/D',$id)) throw new RuntimeException($id);
    $files = [];
    foreach (['plan.docx','list.docx','proverka.docx'] as $file) {
        $name = "$id-$file";
        $doc = lessonDocument($lesson,$program,$file);
        IOFactory::createWriter($doc,'Word2007')->save($folder . $name);
        $files[$name] = $all["$id/$name"] = $folder . $name;
    }
    packLessons($folder . "$id-komplekt.zip",$files);
}
packLessons($folder . 'vse-49-komplektov.zip',$all);
echo count($all) . " DOCX, 49 комплектов и общий архив.\n";
