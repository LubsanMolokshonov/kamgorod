<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../includes/fgos-school/catalog.php';

function schoolArchive(string $path, int $size = 0): ZipArchive
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY)!==true || ($size && $zip->numFiles !== $size)) {
        throw new RuntimeException("Неверный архив $path");
    }
    return $zip;
}

$base = dirname(__DIR__) . SCHOOL_FILES;
$all = schoolArchive($base . 'vse-49-komplektov.zip',147);
$count = 0;
foreach (schoolLessons() as $id=>$lesson) {
    $bundle = schoolArchive($base . "$id-komplekt.zip",3);
    foreach (['plan','list','proverka'] as $type) {
        $name = "$id-$type.docx";
        $file = $base . $name;
        $data = file_get_contents($file);
        if (!$data || $bundle->getFromName($name)!==$data || $all->getFromName("$id/$name")!==$data) throw new RuntimeException("Состав архива $name");
        $doc = schoolArchive($file);
        $xml = new DOMDocument();
        if (!$xml->loadXML($doc->getFromName('word/document.xml'),LIBXML_NONET)) throw new RuntimeException("Содержимое $name");
        $xpath = new DOMXPath($xml);
        $breaks = $xpath->query('//w:br[@w:type="page"]');
        if ($breaks->length!==($type==='list' ? 0 : 1)) throw new RuntimeException("Разрыв страниц $name");
        $text = $xml->textContent;
        $expected = [$lesson['title'],$lesson['grade'].' класс'];
        if ($type!=='list') $expected[] = $lesson['goal'];
        if ($type==='plan') {
            $expected[] = $lesson['demo'];
            $expected[] = $lesson['uud'];
        }
        if ($type==='proverka') {
            $key = $xpath->query('//w:br[@w:type="page"]/following::w:t');
            $solutions = implode('', array_map(static fn($n)=>$n->textContent, iterator_to_array($key)));
            if (!str_contains($solutions,'Ответы и критерии')) throw new RuntimeException("Ключ $name");
        }
        foreach ($lesson[$type==='proverka' ? 'check' : 'practice'] as [$task,$answer]) {
            $expected[] = $task;
            if ($type==='plan') $expected[] = $answer;
            if ($type==='proverka' && !str_contains($solutions,$answer)) throw new RuntimeException("Ответ после разрыва $name");
        }
        foreach ($expected as $string) if (!str_contains($text,$string)) throw new RuntimeException("Не найдено в $name — $string");
        if ($type==='list' && str_contains($text,'Ответы и критерии')) throw new RuntimeException("Ответы ученику $name");
        $doc->close();
        $count++;
    }
    $bundle->close();
}
$all->close();
if ($count!==147 || count(glob($base.'*.docx'))!==147 || count(glob($base.'*.zip'))!==50) throw new RuntimeException('Число файлов');
echo "Проверено $count файлов Word, 49 комплектов и общий ZIP.\n";
