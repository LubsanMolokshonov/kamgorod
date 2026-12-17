<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

define('SITE_URL','https://example.test');
require_once __DIR__ . '/../includes/fgos-guide.php';
require_once __DIR__ . '/../includes/breadcrumb-jsonld-helper.php';
require_once __DIR__ . '/../classes/FgosAssistant.php';

function checkSchool(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function schoolBody(string $guidePath, array $query = []): string
{
    $_GET = $query;
    $guide = fgosGuidePages()[$guidePath];
    require __DIR__ . '/../includes/fgos-school/context.php';
    ob_start();
    require __DIR__ . '/../includes/fgos-school/view.php';
    return ob_get_clean();
}

$pages = fgosGuidePages();
$schoolPages = schoolGuidePages();
$subjectPages = array_filter($schoolPages,static fn($p)=>$p['view']==='subject');
$notes = array_column($subjectPages,'note');
foreach (['lead','task','check'] as $field) {
    checkSchool(count(array_unique(array_filter(array_column($notes,$field))))===count($subjectPages), "Нужны разные примеры для всех предметов — $field");
}
$db = new PDO('sqlite::memory:');
foreach (['title','h1','description'] as $field) {
    checkSchool(count(array_unique(array_filter(array_column($pages,$field))))===count($pages), $field);
}
$refs = [];
$links = [];
$anchors = [];
foreach ($schoolPages as $path=>$entry) {
    $url = SITE_URL . $path;
    checkSchool(!str_contains($path,'?') && $entry['updated']===SCHOOL_UPDATED && $pages[$path] === $entry, "Адрес $path");
    $items = buildBreadcrumbJsonLd(pageBreadcrumbs($db, $path, $url, ''), $url)['itemListElement'];
    checkSchool(count($items)===substr_count($path,'/') && end($items)['item']===$url && end($items)['name']===$entry['label'], "Навигация $path");
    $stages = $entry['view']==='method' ? array_keys(SCHOOL_STAGES) : [$entry['stage'] ?? ''];
    foreach ($stages as $stage) {
        $body = schoolBody($path, ['stage'=>$stage]);
        checkSchool(!str_contains($body,'role="alert"'), "Не открывается $path");
        preg_match_all('~\bid="([^"]+)"~',$body,$matches);
        checkSchool(count($matches[1])===count(array_unique($matches[1])), "Повтор якоря $path");
        $anchors[$path] = $matches[1];
        preg_match_all('~href="(/fgos/[^"]*)"~',$body,$matches);
        foreach ($matches[1] as $link) $links[html_entity_decode($link)] = true;
        preg_match_all('~data-point="([\d.]+)" data-doc="([a-z-]+)"[^>]*>([^<]+)<~u',$body,$matches,PREG_SET_ORDER);
        foreach ($matches as [, $point, $doc, $question]) {
            checkSchool(str_ends_with($doc, "-$stage"), "Чужая ступень $doc на $path");
            $refs[$question] = [$doc,$point,$path,$stage];
        }
        if ($entry['view']==='program') {
            checkSchool(str_contains($body,'id="languages"') && str_contains($body,'(русский)') && str_contains($body,'(абазинский)'), "Языки $path");
        }
        if (($entry['method'] ?? '')==='zavuch') checkSchool(str_contains($body,'id="print"'), "Лист $stage");
        if ($entry['view']==='library') checkSchool(substr_count($body,'class="school-kit"')===49, 'Список комплектов');
    }
}
foreach (array_keys($links) as $href) {
    $path = parse_url($href,PHP_URL_PATH);
    $fragment = parse_url($href,PHP_URL_FRAGMENT);
    checkSchool(isset($pages[$path]), "Неизвестный адрес $href");
    if (!$fragment || !isset($schoolPages[$path])) continue;
    if ($fragment==='lesson') {
        parse_str(parse_url($href,PHP_URL_QUERY), $params);
        checkSchool(str_contains(schoolBody($path,$params),'id="lesson"'), "Нет урока $href");
    } else {
        checkSchool(in_array($fragment,$anchors[$path],true), "Нет якоря $href");
    }
}
$assistant = new FgosAssistant();
foreach ($refs as $question=>[$doc,$point,$path,$stage]) {
    $result = $assistant->respond(['mode'=>'search','question'=>$question,'page'=>$path,'stage'=>$stage],array_keys($pages));
    $row = $result['sources'][0] ?? [];
    checkSchool(($row['doc'] ?? '')===$doc && ($row['point']===$point || str_starts_with($row['point'],$point.'.')), "Не найден $question");
}

$combinations = $sets = 0;
foreach (schoolPrograms() as $program) {
    foreach ($program['grades'] as $g) {
        $id = schoolLessonKey($g,$program['subject'],$program['level']);
        $body = schoolBody(schoolSubjectPath($program),['level'=>$program['level'],'grade'=>(string)$g]);
        checkSchool(substr_count($body,'<blockquote>')===2 && str_contains($body,fgosEscape($program['url']).'#page=')
            && substr_count($body,'aria-current="true"')===1, "Результаты или источник $id");
        $note = $pages[schoolSubjectPath($program)]['note'];
        foreach (['lead','task','check'] as $field) checkSchool(str_contains($body,fgosEscape($note[$field])), "Пример $id, $field");
        $withFiles = isset(schoolLessons()[$id]);
        checkSchool(substr_count($body,' download data-file=')===($withFiles ? 4 : 0), "Ссылки на файлы $id");
        if ($withFiles) {
            checkSchool(str_contains($body,'id="lesson"') && str_contains($body,fgosEscape(schoolLessons()[$id]['title'])), "Урок $id");
            $sets++;
        }
        $combinations++;
    }
}
checkSchool($sets===49 && $combinations===243,'Покрытие каталога');
foreach ([['grade'=>'5','level'=>'advanced'], ['grade'=>'11'], ['grade'=>'7xx'], ['grade'=>['7']],['level'=>['base']]] as $query) {
    $body = schoolBody(SCHOOL_ROOT.'ooo/fop/matematika/', $query);
    checkSchool(str_contains($body,'role="alert"') && !str_contains($body,'id="lesson"'), 'Несуществующая комбинация');
}
checkSchool(substr_count(schoolBody(SCHOOL_ROOT.'komplekty/', ['level'=>'advanced']),'class="school-kit"')===5,'Фильтр углублённого уровня');
echo 'Школа — ' . count($schoolPages) . ' страниц, ' . count($refs) . " ссылок на пункты, $combinations сочетания, $sets комплектов.\n";
