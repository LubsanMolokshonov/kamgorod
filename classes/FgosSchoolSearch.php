<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/fgos-guide.php';
require_once __DIR__ . '/../includes/fgos-school/helpers.php';

/** Выбираем редакцию и класс до поиска. Ссылки и выдержки берутся только с диска. */
final class FgosSchoolSearch
{
    private const ORDINAL = '(?:[-‐‑–— ]?(?:й|м|ом|го|ого|х|ых))?';
    private const LANGUAGES = ['английск'=>'en','немецк'=>'de','французск'=>'fr','китайск'=>'zh','испанск'=>'es'];
    private const TOPICS = [
        'assessment'=>'оцени|оценк|отметк|аттест|контрол|проверк',
        'uud'=>'\bууд\b|универсальн|регулятивн|коммуникативн|познавательн',
        'results'=>'результат|предметны|метапредметн|личностн',
        'structure'=>'структур|раздел\w* программ|из каких раздел|из чего состои',
        'working'=>'рабоч\w* программ|тематическ\w* план|ктп',
        'plan'=>'учебн\w* план|профил|нагрузк|часов',
        'clubs'=>'внеурочн',
        'conditions'=>'услови|оснащен|кадров|материально',
        'education'=>'программ\w* воспитан',
        'calendar'=>'календарн\w* (?:учебн\w* )?график|каникул',
        'events'=>'календарн\w* план воспит',
    ];

    private static function clean(string $value): string
    {
        return str_replace('ё','е',mb_strtolower($value));
    }

    /** Два предмета нельзя молча свести к первому. На странице второго иностранного
     * упоминание одного языка без указания порядкового номера сохраняет выбор. */
    private static function detectSubject(string $q, string $selected): ?string
    {
        $aliases = [
            'математик|алгебр|геометри[ияюе]|вероятност|статистик'=>'matematika',
            'русск\w* язык'=>'russkiy-yazyk','литературн\w* чтени'=>'literaturnoe-chtenie',
            'литератур(?:[аеуы]|ой)\b'=>'literatura','окружающ\w* мир'=>'okruzhayushchiy-mir',
            'истори(?:[июя]|ей)\b'=>'istoriya','обществознан'=>'obshchestvoznanie','физик'=>'fizika',
            'информатик'=>'informatika','хими(?:[июя]|ей)\b'=>'himiya','биологи[июяе]'=>'biologiya','географи[июяе]'=>'geografiya',
            'физкультур|физическ\w* культур'=>'fizkultura','музык[аеуи]\b'=>'muzyka',
            'изо\b|изобразительн\w* искусств'=>'izo','обзр\b|основ\w* безопасности и защиты'=>'obzr',
            'орксе\b|основ\w* религиозных культур'=>'orkse','днкр\b|духовно-нравственн\w* культур'=>'dnkr',
            'труд\w* \(технологи|по труду\b|по технологии\b'=>'trud',
        ];
        $found = [];
        foreach ($aliases as $pattern=>$key) {
            if (preg_match('~\b(?:' . $pattern . ')~u',$q)) $found[$key] = true;
        }
        $language = '(?:иностранн|' . implode('|',array_keys(self::LANGUAGES)) . ')';
        $first = preg_match('~\b(?:перв\w*|1-?[а-я]*) (?:и втор\w* )?' . $language . '|\bкак перв\w*\b~u',$q);
        $second = preg_match('~\b(?:втор\w*|2-?[а-я]*) (?:и перв\w* )?' . $language . '|\bкак втор\w*\b~u',$q);
        if (!preg_match('~\b' . $language . '~u',$q)) $first = $second = false;
        if ($first && $second) return null;
        foreach (self::LANGUAGES as $pattern=>$key) {
            if (preg_match('~\b' . $pattern . '~u',$q)) {
                $found[$second || (!$first && $selected === $key.'2') ? $key.'2' : $key] = true;
            }
        }
        if (!$found && ($first || $second)) {
            if (!in_array(rtrim($selected,'2'),self::LANGUAGES,true)) return null;
            return rtrim($selected,'2') . ($second ? '2' : '');
        }
        if (!$found && !$selected && preg_match('~\b(?:дроб[ьи]|уравнени)~u',$q)) return 'matematika';
        if (!$found && !$selected && str_contains($q,'орфограф')) return 'russkiy-yazyk';
        return count($found)>1 ? null : (array_key_first($found) ?? '');
    }

    private static function otherYear(string $text): bool
    {
        if (preg_match('~\b414\b~u',$text)) return true;
        preg_match_all('~\b(20\d{2})\s*[/‐‑–—-]\s*((?:20)?\d{2})\b~u',$text,$years,PREG_SET_ORDER);
        foreach ($years as [, $from, $to]) {
            if ($from . '/' . substr($to,-2) !== SCHOOL_YEAR) return true;
        }
        return false;
    }

    /** null означает, что запрос относится к прежнему дошкольному поиску. */
    public static function find(array $input): ?array
    {
        $path = $input['page'];
        $page = fgosGuidePages()[$path] ?? [];
        $school = str_starts_with($path,SCHOOL_ROOT);
        $q = self::clean($input['question']);
        $follow = $input['previous'] !== '' && preg_match('~^(?:а |и )?(?:как это|продолж|уточни|подробнее|почему[? ]*$|объясни (?:проще|это)|привед\w* пример|покажи пример|можно пример|если |для |по нему)~u',$q);
        $context = $follow ? $input['previous'] : '';
        $text = trim($q . ' ' . self::clean($context));
        $ambiguous = ['sources'=>[], 'message'=>'Уточните один класс или ступень образования. Проверьте, совпадает ли вопрос с открытой программой.'];
        $grades = [];
        // «5 и 10 классы», «4–5-х кл.» и «во 2 кл.» должны обрабатываться до резервирования квоты.
        $range = '(?:(?<![./])\b(\d{1,2})' . self::ORDINAL . '\s*(?:[-‐‑–—,/]|по|до|и|или)\s*)?';
        $withoutPoints = preg_replace('~(?:п\.|пункт\w*)\s*\d+(?:\.\d+)*~u','',$text);
        preg_match_all('~' . $range . '\b(\d+)' . self::ORDINAL . '\s*кл(?:асс\w*)?\b~u',$withoutPoints,$matches,PREG_SET_ORDER);
        foreach ($matches as [, $from, $value]) {
            if ($from !== '' || !schoolStage((int)$value)) return $ambiguous;
            $grades[(int)$value] = true;
        }
        if ($input['grade'] !== '') $grades[(int)$input['grade']] = true;
        if (count($grades)>1) return $ambiguous;
        $grade = (int)array_key_first($grades);
        $stages = [$input['stage'],$page['stage'] ?? '',schoolStage($grade)];
        foreach (['noo'=>'\bноо\b|начальн\w* школ|№\s*(286|372)\b',
                  'ooo'=>'\bооо\b|основн\w* школ|№\s*(287|370)\b',
                  'soo'=>'\bсоо\b|старш\w* школ|№\s*(413|414|371)\b',
                  'do'=>'(?:фгос|фоп)\s+до\b|дошкольн|детск\w* сад'] as $s=>$pattern) {
            if (preg_match("~$pattern~u",$text)) $stages[] = $s;
        }
        $stages = array_values(array_unique(array_filter($stages)));
        $stage = $stages[0] ?? '';
        if (count($stages)>1 || ($school && $stage==='do')) return $ambiguous;
        $subject = $input['subject'] ?: ($page['subject'] ?? '');
        $detected = self::detectSubject($text,$subject);
        if (!$school && (!$stage || $stage==='do')) {
            if ($path==='/fgos/' && !$stage && !$input['age'] && !$input['area']
                && (preg_match('~учител|ученик|школьн|урок|\bкласс|учебн\w* план|учебн\w* предмет|завуч|\bфрп\b~u',$text)
                    || ($detected !== '' && !preg_match('~\bгрупп|дет[ье]|ребен|\bлет\b|\bгод[иа]?\b~u',$text)))) return $ambiguous;
            if ($subject || $input['level']) return $ambiguous;
            return null;
        }
        if (!$stage || ($path!=='/fgos/' && !$school) || $input['age'] || $input['area']) return $ambiguous;
        if (self::otherYear($text)) {
            return ['sources'=>[],'message'=>'Поиск работает для ' . SCHOOL_YEAR . ' учебного года. Порядок перехода на новый стандарт приведён отдельно.',
                'link'=>SCHOOL_ROOT . 'izmeneniya/?stage=soo#now','linkLabel'=>'Открыть сроки перехода'];
        }
        if (preg_match('~\bродн\w* (?:\(?[а-я-]+\)? )?(?:язык|литератур)|чтени\w* на родн~u',$text)) {
            return ['sources'=>[], 'message'=>'Выберите язык и вариант программы в перечне для своей ступени.',
                'link'=>SCHOOL_ROOT . $stage . '/fop/#languages', 'linkLabel'=>'Родные языки и литература'];
        }
        if (isset($page['subject']) && $subject!==$page['subject']) return $ambiguous;
        if ($detected === null || ($subject && $detected && $subject!==$detected)) {
            return ['sources'=>[], 'message'=>'Уточните один предмет. Проверьте, совпадает ли он с открытой программой.'];
        }
        $subject = $subject ?: $detected;
        $level = $input['level'];
        if (str_contains($text,'углубл') && str_contains($text,'базов')) {
            return ['sources'=>[], 'message'=>'Выберите один уровень изучения предмета — базовый или углублённый.'];
        }
        $explicit = str_contains($text,'углубл') ? 'advanced' : (str_contains($text,'базов') ? 'base' : '');
        if ($explicit && $level && $level!==$explicit) {
            return ['sources'=>[], 'message'=>'Уровень в вопросе отличается от выбранного. Проверьте уровень изучения предмета.'];
        }
        $level = $level ?: ($explicit ?: 'base');
        $program = null;
        if ($subject) {
            if (!$grade) return ['sources'=>[],'message'=>'Укажите класс, чтобы найти содержание и результаты по предмету.'];
            $program = schoolProgram($grade,$subject,$level);
            if (!$program) return ['sources'=>[],'message'=>'Для этого класса, предмета и уровня в подборке нет программы. Проверьте выбор.'];
        }

        $course = '';
        if ($subject === 'matematika' && $grade >= 7) {
            foreach (['алгебр'=>'Алгебра', 'геометри[ияюе]'=>'Геометрия', 'вероятност|статистик'=>'Вероятность и статистика'] as $pattern=>$name) {
                if (!preg_match('~\b(?:' . $pattern . ')~u',$text)) continue;
                if ($course) return ['sources'=>[], 'message'=>'Уточните один курс математики.'];
                $course = $name;
            }
            if ($course === 'Алгебра' && $grade >= 10) $course = 'Алгебра и начала анализа';
        } elseif ($subject === 'istoriya') {
            foreach (['истори\w* древнего мира'=>'История Древнего мира','истори\w* (?:нашего |родного )?края'=>'История нашего края',
                'всеобщ\w* истори'=>'Всеобщая история','истори\w* россии'=>'История России'] as $pattern=>$name) {
                if (!preg_match('~\b(?:' . $pattern . ')~u',$text)) continue;
                if ($course) return ['sources'=>[], 'message'=>'Уточните один курс истории.'];
                $course = $name;
            }
        }
        $docType = str_contains($text,'фгос') ? 'fgos' : '';
        if (str_contains($text,'фоп')) $docType = $docType ? '' : 'fop';
        $point = null;
        foreach ([$q,self::clean($context)] as $turn) {
            if (preg_match('~(?:^|п\. *|пункт\w*\s+|(?:фгос|фоп)(?:\s+(?:ноо|ооо|соо))?\s+)(\d+(?:\.\d+)*(?:\(\d+\))?)(?=\s*$|[?,]|$)~u',$turn,$m)
                || preg_match('~(?:п\.|пункт\w*)\s*(\d+(?:\.\d+)*(?:\(\d+\))?)~u',$turn,$m)) {
                $point = $m[1];
                break;
            }
        }
        $anchors = [];
        foreach (self::TOPICS as $key=>$pattern) {
            if (preg_match("~$pattern~u",$text)) {
                $type = in_array($key,['results','conditions','working','structure'],true) ? 'fgos' : 'fop';
                $anchors[$type][] = SCHOOL_POINTS[$stage][$key];
                if ($key==='results') $anchors['fop'][] = SCHOOL_POINTS[$stage]['outcomes'];
                if ($key==='uud') $anchors['fgos'][] = SCHOOL_POINTS[$stage]['universal'];
            }
        }
        $words = FgosSearch::words($text);
        $words = array_filter($words,static fn($word)=>!preg_match('~^(?:класс|урок|ученик|согл|учител|предмет|учебн|конц|нужно|текст|документ|предусмотр)~u',$word));
        $scored = [];
        $documents = [];
        foreach (['fgos','fop'] as $type) {
            if ($docType && $type!==$docType) continue;
            $documents[$type] = schoolStandards()["$type-$stage"];
        }
        if ($program && !$point && $docType!=='fgos') $documents['frp'] = $program;
        $courseRows = [];
        if ($program && isset($documents['frp'])) {
            $courseRows = array_filter(schoolRecords($program['id']), static fn($r)=>in_array($r['grade'],[0,$grade],true));
            if ($course && !array_filter($courseRows, static fn($r)=>str_starts_with($r['point'],$course . ' · '))) {
                return ['sources'=>[], 'message'=>'В подборке для этого класса нет отдельного курса «' . $course . '». Проверьте класс или откройте программу.',
                    'link'=>schoolSubjectUrl($program,$grade),'linkLabel'=>'Программа предмета'];
            }
        }
        foreach ($documents as $type=>$doc) {
            foreach (($type==='frp' ? $courseRows : schoolRecords($doc['id'])) as $n=>$row) {
                $frp = $type==='frp';
                $number = (string)$row['point'];
                // По истории содержание разделено на курсы, результаты в ФРП общие для года.
                if ($frp && $course && !str_starts_with($number,$course . ' · ')
                    && !($subject==='istoriya' && $row['kind']==='result')) continue;
                $score = 0;
                if ($point !== null) {
                    if ($number===$point) $score = 120;
                    elseif (str_starts_with($number,$point.'.')) $score = 90;
                    else continue;
                } else {
                    $body = self::clean($row['text']);
                    foreach ($words as $word) if (str_contains($body,$word)) $score += 4;
                    foreach ($anchors[$type] ?? [] as $prefix) {
                        if ($prefix===$number || str_starts_with($number,$prefix.'.')) $score += 15;
                    }
                    if ($frp && $row['grade']===$grade) {
                        if ($row['kind']==='result' && preg_match('~результат|науч|уметь|к концу~u',$text)) $score += 12;
                        if ($row['kind']==='content' && preg_match('~содержани|входит|изуча|проходят|темы~u',$text)) $score += 12;
                        if ($score) $score += 13;
                    }
                    if (!$score || ($score===4 && count($words)>1)) continue;
                }
                $id = $doc['id'].':'.$n;
                if ($follow && in_array($id,explode(',',$input['source_ids']),true)) $score+=8;
                if (mb_strlen($row['text'])<50) $score-=4;
                $label = $frp ? 'ФРП · ' . $doc['name'] . ' · ' . $grade . ' класс · ' . SCHOOL_LEVELS[$level] : $doc['name'];
                $scored[$id] = ['score'=>$score, 'id'=>$id, 'doc'=>$doc['id'], 'name'=>$label,
                    'point'=>$frp ? $number . ', с. ' . $row['page'] : $number, 'text'=>$row['text'],
                    'url'=>$frp ? $doc['url'].'#page='.$row['page'] : $row['url'], 'edition'=>$doc['edition']];
            }
        }
        uasort($scored, static fn($a,$b)=>$b['score']<=>$a['score']);
        $sources = array_slice(array_values($scored),0,6);
        $reply = compact('sources','context') + ['school'=>['stage'=>SCHOOL_STAGES[$stage][2],'grade'=>$grade,
            'subject'=>$program['name'] ?? '', 'course'=>$course, 'level'=>$program ? SCHOOL_LEVELS[$level] : '', 'year'=>SCHOOL_YEAR]];
        if ($courseRows && $sources) {
            $lesson = schoolLessons()[schoolLessonKey($grade,$subject,$level)] ?? null;
            if ($lesson && $course) {
                $content = array_filter($courseRows,static fn($r)=>$r['kind']==='content');
                $topic = schoolExcerpt($content,$lesson['keywords']);
                if (!$topic || !str_starts_with($topic['point'],$course . ' · ')) $lesson = null;
            }
            if ($lesson) {
                $reply += ['link'=>schoolLessonUrl($lesson),'linkLabel'=>'Комплект Word · ' . $lesson['title']];
            }
        }
        return $reply;
    }
}
