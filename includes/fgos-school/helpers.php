<?php
declare(strict_types=1);

const SCHOOL_POINTS = [
    'noo'=>['structure'=>'29','working'=>'31.1','conditions'=>'33','results'=>'40','universal'=>'42',
        'outcomes'=>'18','assessment'=>'19','uud'=>'169','education'=>'170','plan'=>'171','calendar'=>'172','clubs'=>'173','events'=>'174'],
    'ooo'=>['structure'=>'30','working'=>'32.1','conditions'=>'34','results'=>'41','universal'=>'43',
        'outcomes'=>'17','assessment'=>'18','uud'=>'165','education'=>'166','plan'=>'167','calendar'=>'168','clubs'=>'169','events'=>'170'],
    'soo'=>['structure'=>'14','working'=>'18.2.2','conditions'=>'19','results'=>'6','universal'=>'8',
        'outcomes'=>'17','assessment'=>'18','uud'=>'129','education'=>'130','plan'=>'131','calendar'=>'132','clubs'=>'133','events'=>'134'],
];

function schoolRef(string $stage, string $key): string
{
    $type = in_array($key,['structure','working','conditions','results','universal'],true) ? 'fgos' : 'fop';
    $doc = "$type-$stage";
    $point = SCHOOL_POINTS[$stage][$key];
    $label = ($type === 'fgos' ? 'ФГОС ' : 'ФОП ') . SCHOOL_STAGES[$stage][2] . ', п. ' . $point;
    static $urls = [];
    if (!isset($urls[$doc])) {
        $urls[$doc] = [];
        foreach (schoolRecords($doc) as $row) {
            $urls[$doc][$row['point']] ??= $row['url'];
            $urls[$doc][explode('.', $row['point'])[0]] ??= $row['url'];
        }
    }
    $url = $urls[$doc][$point] ?? schoolStandards()[$doc]['url'];
    return '<a class="fg-ref" data-point="' . $point . '" data-doc="' . $doc . '" href="' . fgosEscape($url)
        . '" target="_blank" rel="noopener noreferrer">' . $label . '</a>';
}

function schoolNextLinks(string $stage, string $current, bool $tasks = false): void
{
    $links = $tasks ? ['rezultaty','uud','ocenivanie','rabochaya-programma','vospitanie','zavuch'] :
        ($current === SCHOOL_ROOT ? ['noo','ooo','soo','komplekty'] : ['','komplekty','ocenivanie','rabochaya-programma','izmeneniya','zavuch']);
    echo '<div class="fg-tiles school-links">';
    foreach ($links as $slug) {
        $path = SCHOOL_ROOT . ($slug ? $slug . '/' : '');
        if ($current === $path) continue;
        $entry = fgosGuidePages()[$path];
        $suffix = isset(SCHOOL_METHODS[$slug]) && $stage ? '?stage=' . $stage : '';
        $label = match ($slug) {
            'komplekty'=>'Все комплекты Word', ''=>'Выбрать другой предмет', default=>$entry['label'],
        };
        echo '<a href="' . $path . $suffix . '">' . fgosIcon('book') . '<div><h3>' . fgosEscape($label) . '</h3>';
        if ($tasks) echo '<span>' . fgosEscape($entry['lead']) . '</span>';
        echo '</div>' . fgosIcon('arrow') . '</a>';
    }
    echo '</div>';
}

function schoolDownloads(string $id): void
{
    echo '<div class="school-files">';
    foreach (SCHOOL_DOWNLOADS as $filename=>$title) {
        $file = "$id-$filename";
        $archive = str_ends_with($filename,'.zip');
        echo '<a class="' . ($archive ? 'fg-button' : 'fg-link') . '" href="' . SCHOOL_FILES . $file . '" download data-file="' . $filename . '">' .
            ($archive ? '↓ ' : '') . $title . ' <small>' . ($archive ? 'ZIP' : 'DOCX') . '</small></a>';
    }
    echo '</div>';
}

function schoolSourceLink(array $program, array $row): string
{
    $caption = (isset($program['section']) ? 'ФОП, с. ' : 'ФРП, с. ') . (int)$row['page'];
    return '<a href="' . fgosEscape($program['url']) . '#page=' . (int)$row['page'] . '" class="fg-link" target="_blank" rel="noopener noreferrer">' . $caption . ' ↗</a>';
}
