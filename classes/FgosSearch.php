<?php
declare(strict_types=1);

/** Поиск только внутри сверенных редакций. Внешние ссылки не берём из запроса. */
final class FgosSearch
{
    private array $records = [];
    private array $texts = [];

    // Якоря словаря задают приоритет. Внутри темы различаем вопросы по словам.
    private const TOPICS = [
        'диагност|наблюден|мониторинг|оценив|оценк[иуае]|аттест|экзамен|балл' => ['fgos:3.2.3', 'fop:16', 'fgos:4.3'],
        'целев\w* ориентир|планируем\w* результат|достижени\w* дете' => ['fgos:4.3', 'fop:15', 'fop:16.3'],
        'психологическ\w* диагност' => ['fgos:3.2.3', 'fop:16.10'],
        'рппс|пространствен|предметн\w* сред|угол[ок]|уединени|оснащен|насыщенн|трансформируем|полифункц|оборудован' => ['fgos:3.3', 'fop:31'],
        'родител|семь[ияею]|семьями|семей|сотрудничеств\w* с семь' => ['fop:26', 'fgos:3.2.5', 'fgos:3.2.8'],
        'инициатив|самостоятел|свободн\w* выбор' => ['fop:25', 'fgos:3.2.5'],
        'культурн\w* практик|планирован|план на|организ\w* занят|распланир|прогулк|игров\w* деятел' => ['fop:24', 'fgos:2.7', 'fop:25'],
        'метод\w* обучен|метод\w* воспитан|форм\w* работ|способ\w* реализац' => ['fop:23', 'fgos:2.11.2'],
        'режим|длительност|распоряд|продолжительност|дневн\w* сн|сколько минут|нагрузк' => ['fop:35', 'fgos:3.2.9'],
        'праздник|памятн\w* дат|календарн\w* план' => ['fop:36'],
        'книг|литератур|чтени|произведени|мультфильм|мультипликац|репертуар' => ['fop:33'],
        'кадров|квалификаци|сотрудник|профессионал\w* развити' => ['fgos:3.4', 'fop:34'],
        'финансир|финансов\w* услов' => ['fgos:3.6'],
        'материально.техническ|оснащени\w* програм' => ['fgos:3.5', 'fop:32'],
        'структур|раздел\w* програм|состав\w* програм|презентаци\w* програм|основн\w* образовательн\w* програм' => ['fgos:2.11', 'fgos:2.13', 'fop:6'],
        'обязательн\w* част|вариативн\w* част|част\w* програм|процент|60\s*%|40\s*%|60\s*[/:-]\s*40|соотношени|формируем\w* участник' => ['fgos:2.10', 'fgos:2.9', 'fop:4'],
        'чем отлич|(?:фгос|фоп).*(?:отлич|разниц|связан)|разниц\w* между|что такое фго|что такое фоп|(?:чем|как) связаны|взаимосвязь|соотносятся|утвержда\w* програм' => ['fgos:1.1', 'fgos:2.5', 'fop:1', 'fop:4'],
        'образовательн\w* област|направлени\w* развити' => ['fgos:2.6', 'fop:17'],
        'цел[ьи] (стандарта|фгос)|задач\w* (фгос|стандарта)' => ['fgos:1.5', 'fgos:1.6'],
        'принцип' => ['fgos:1.4', 'fop:14.3'],
        '(?:цел[ьи]|задач\w*) (?:решает )?(?:фоп|федеральн\w* программ)' => ['fop:14.1', 'fop:14.2'],
        'преемствен|готовност\w* к школ' => ['fgos:4.7', 'fgos:4.6', 'fop:15.4'],
        'наполняемост|сколько детей' => ['fgos:3.2.4'],
        'овз|коррекцион|инклюзи|особы\w* образовательн' => ['fop:27', 'fop:28', 'fgos:3.2.2'],
        'программ\w* воспитания|патриотич|ценност' => ['fop:29'],
        'адаптаци|благополуч|психолого.педагогич' => ['fgos:3.2.1', 'fop:30'],
    ];
    private const AREAS = [
        18 => 'социальн|коммуникатив|трудов\w* воспитан|сверстник|правил\w* поведен',
        19 => 'познават|матема|счет\w*|считат|геометр|исследовател|эксперимент|природ',
        20 => '\bреч[иеь]|речев|говорит|словар|грамот[аыеу]|звук|пересказ',
        21 => 'художествен|эстетич|рисова|рисунк|музык|лепк|конструир|аппликац|театрал',
        22 => 'физиче|двигательн|подвижн\w* игр|физкультур|спорт|гимнастик|прыжк',
    ];
    private const PATHS = [
        'rpps' => 'рппс',
        'diagnostika' => 'педагогическая диагностика',
        'planirovanie' => 'планирование',
        'rabota-s-roditelyami' => 'родители',
    ];

    public function __construct(?array $records = null)
    {
        if ($records === null) {
            $file = __DIR__ . '/../editorial/source-library/fgos/index.json';
            $records = json_decode((string)file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        }
        foreach ($records as $row) {
            $id = $row['id'];
            if (!preg_match('/^(fgos|fop):(\d+(?:\.\d+)*)(?::\d+)?$/D', $id, $parts)
                || $parts[1] !== $row['doc'] || $parts[2] !== (string)$row['point']
                || isset($this->records[$id]) || !preg_match('~^https?://~', $row['url'])
                || !filter_var($row['url'], FILTER_VALIDATE_URL) || trim($row['text']) === '') {
                throw new UnexpectedValueException('Ошибка базы справочника.');
            }
            $this->records[$id] = $row;
            $this->texts[$id] = self::normalize($row['text']);
        }
    }

    private static function normalize(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower($text, 'UTF-8'));
    }

    /** Нормализация самых частых русских окончаний, без отдельного индекса или внешнего сервиса. */
    private static function words(string $text): array
    {
        preg_match_all('/[а-я]{4,}/u', $text, $matches);
        $terms = [];
        foreach ($matches[0] as $word) {
            if (preg_match('/^(како|каки|чего|кака|чему|этот|этой|этом|этих|этог|если|можн|может|долж|нуж|надо|привед|расскаж|покаж|поясн|объясн|подскаж|пожалуйст|дайте|составь|предлож|придума|сдела|помог|опиши|почему|обязател|требуе|требов|стандарт|пункт|фгос|федеральн|программ|групп|старше|средне|младш|подготовительн|детск|ребен|детей|детям|детьм|возраст|дошкольн|образовательн|воспитател|педагог|саду|пример|такое|сколько|будет|нельзя|тогда|чтобы|согласно|работ|когда|качеств|делать|проводит|учитыва|соответств|является|есть$)/u', $word)) {
                continue;
            }
            $base = preg_replace('/(иями|ями|ыми|ами|ого|его|ому|ему|ую|ая|яя|ое|ее|ий|ый|ые|ие|ей|ой|ая|ых|их|ам|ом|ов|ах|ям|ем|ия|ию|ии|ию|ях|а|я|е|и|ы|у|ь)$/u', '', $word);
            if (mb_strlen($base) >= 3) {
                $terms[$base] = true;
            }
        }
        return array_slice(array_keys($terms), 0, 14);
    }

    private static function age(string $text): ?int
    {
        if (preg_match('/младен|до (?:1 )?года/u', $text)) return 1;
        if (preg_match('/\b([1-6])\s*(?:лет|года?|г\.)\s*\d+\s*мес/u', $text, $m)) return (int)$m[1] + 1;
        if (preg_match('/\b(\d+)\s*мес(?:яц\w*|\.)/u', $text, $m)) return min(7, intdiv((int)$m[1], 12) + 1);
        if (preg_match('/\b([1-6])[.,]\d+\s*(?:года?|лет)/u', $text, $m)) return (int)$m[1] + 1;
        if (preg_match('/\bк ([1-7]) (?:год|годам)/u', $text, $m)) return (int)$m[1];
        $text = str_replace('-летн', 'летн', $text);
        if (preg_match('/\b([1-6])\s*(?:(?:лет|года?)?\s*(?:до|[–—-])\s*\d\s*)?(?:лет|год|года|годик\w*|летн\w*)\b/u', $text, $a)) {
            return (int)$a[1] + 1;
        }
        foreach (['младш' => 4, 'средн' => 5, 'старш' => 6, 'подготовительн' => 7] as $part => $age) {
            if (preg_match('/\b' . $part . '\w* групп/u', $text)) {
                return $age;
            }
        }
        return null;
    }

    private static function topicAnchors(string $text): array
    {
        $targets = [];
        foreach (self::TOPICS as $pattern => $anchors) {
            if (preg_match('~' . $pattern . '~u', $text)) {
                $targets += array_fill_keys($anchors, 1);
            }
        }
        return $targets;
    }

    private static function area(string $text): ?int
    {
        foreach (self::AREAS as $n => $rule) {
            if (preg_match('/' . $rule . '/u', $text)) return $n;
        }
        return null;
    }

    private static function point(string $text): ?string
    {
        $text = preg_replace('/\b\d\.\d+\s*(?:года?|лет)/u', '', $text);
        if (preg_match('/^(?:(?:фгос|фоп)(?: до)? )?(\d+)$/u', $text, $m)) return $m[1];
        if (preg_match('/(?:^|\s)(?:п(?:ункт\w*)?\.?\s*|раздел\w*\s+)(\d+(?:\.\d+)*)\b|(?<!\d)(\d+(?:\.\d+)+)\b/u', $text, $m)) {
            return $m[1] ?: $m[2];
        }
        return null;
    }

    /** @return array{sources: array, age: ?int, area: ?int, context: string} */
    public function find(string $question, string $page, ?int $age = null, ?int $area = null, string $previous = '', array $priorIds = []): array
    {
        $q = self::normalize($question);
        $selectedArea = $area;
        $area = self::area($q);
        $point = self::point($q);
        $targets = self::topicAnchors($q);
        // Новый пункт или новая тема не должны унаследовать старое обсуждение.
        $follow = $previous !== '' && !$targets && !$point && !$area
            && preg_match('/^(?:а |и |тогда |теперь )?(?:для |если |в (?:младш|средн|старш|подготовительн)|как это|что еще|еще|например|привед\w* пример|покажи пример|какой пример|уточни|по нему|объясни (?:это|проще)|продолж|подробн|почему[? ]*$)/u', $q);
        $context = $follow ? self::normalize($previous) : '';
        if ($follow) {
            $area = self::area($context);
            $point = self::point($context);
            $targets = self::topicAnchors($context);
        }
        $text = trim("$q $context");
        $age = self::age($q) ?? $age ?? self::age($context);
        $doc = preg_match('/фгос|1155/u', $text) ? 'fgos' : '';
        if (preg_match('/фоп|1028/u', $text)) {
            $doc = $doc ? '' : 'fop';
        }
        // Выбор в навигаторе уточняет вопрос об образовательной области.
        // Открытый фильтр не должен вызывать платный ответ по посторонней теме.
        if (!$targets && $area === null && !$point && preg_match('/задач|содержани|заняти|упражнен|пример|игр[уаыео]|как развива|навык|в этом возрасте|направлени/u', $text)) {
            $area = $selectedArea;
        }
        if (!$targets && $area === null && isset(self::PATHS[basename($page)]) && preg_match('/^(как это|что это|а если|где об этом|какие требован|привед\w* пример|покаж\w* пример|пример)/u', $q)) {
            $targets = self::topicAnchors(self::PATHS[basename($page)]);
        }
        if ($age && isset($targets['fop:15'])) {
            $targets['fop:' . [1 => '15.1', '15.2', '15.2', '15.3.1', '15.3.2', '15.3.3', '15.4'][$age]] = 2;
        }
        if ($age && isset($targets['fop:35'])) {
            $targets['fop:35.' . min(17, 13 + $age)] = 2;
        }
        if ($age && isset($targets['fop:33'])) {
            if ($age > 1 && preg_match('/книг|литератур|чтени/u', $text)) $targets['fop:33.1.' . ($age - 1)] = 3;
            if (preg_match('/музык/u', $text)) $targets['fop:33.2.' . ($age > 2 ? $age + 1 : $age)] = 3;
        }
        if ($area !== null) {
            $targets['fop:' . $area . ($age ? ".$age" : '')] = 2;
            $targets['fgos:2.6'] = 1;
        }
        if (isset($targets['fop:31'])) {
            $targets['fgos:3.3.4'] = $targets['fop:31.3'] = 1.5;
            if (str_contains($text, 'уедин')) $targets['fgos:3.3.2'] = 2;
        }
        if (isset($targets['fop:16'])) {
            $targets['fgos:3.2.3'] = $targets['fgos:4.3'] = 1.3;
            if (preg_match('/экзамен|аттест|оценк|балл/u', $text)) $targets['fgos:4.3'] = 2;
            if (preg_match('/наблюден|записат/u', $text)) $targets['fop:16.7'] = 2;
            if (preg_match('/как часто|периодичност|сколько раз/u', $text)) $targets['fop:16.5'] = 2;
            if (preg_match('/психологическ\w* диагност/u', $text)) $targets['fop:16.10'] = 2;
        }
        if (!$targets && $point === null && $doc && preg_match('/^(фгос|фоп)( до)?[? ]*$/u', $text)) {
            $targets[$doc === 'fgos' ? 'fgos:1.1' : 'fop:1'] = 1;
        }
        $terms = self::words($text);
        $scores = [];
        foreach ($this->records as $id => $row) {
            $key = $row['doc'] . ':' . $row['point'];
            $anchor = 0;
            if ($point !== null) {
                if ($doc && $doc !== $row['doc']) continue;
                if ($point === (string)$row['point']) $anchor = 35;
                elseif (str_starts_with($row['point'], "$point.")) $anchor = 22;
                else continue;
            } else {
                if ($age && !self::matchesAge($key, $age)) continue;
                foreach ($targets as $target => $weight) {
                    if ($key === $target || str_starts_with($key, "$target.")) {
                        $anchor = max($anchor, 14 * $weight);
                    }
                }
            }
            $score = 0;
            foreach ($terms as $term) {
                if (str_contains($this->texts[$id], $term)) $score += 4;
            }
            if (!$anchor && (!$score || ($score === 4 && count($terms) > 2))) continue;
            if ($targets && !$anchor && $score < 8) continue;
            $score += $anchor;
            if ($follow && in_array($id, $priorIds, true)) $score += 3;
            if ($row['doc'] === $doc) $score += 6;
            if ($page === '/fgos/fop-do/' && $row['doc'] === 'fop') $score += 1;
            if ($page === '/fgos/do/' && $row['doc'] === 'fgos') $score += 1;
            if (mb_strlen($row['text']) < 75) $score -= 10;
            if ($key === $id) $score += 1;
            $scores[$id] = $score;
        }
        arsort($scores, SORT_NUMERIC);
        $sources = [];
        $seen = [];
        foreach ($scores as $id => $score) {
            $row = $this->records[$id];
            $key = $row['doc'] . ':' . $row['point'];
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($seen[$key] > ($point !== null ? 5 : 2)) continue;
            $sources[] = $row;
            if (count($sources) === 6) break;
        }
        return compact('sources', 'age', 'area', 'context');
    }

    /** Для результатов, литературы, музыки и режима у ФОП разные сетки возрастов. */
    private static function matchesAge(string $key, int $age): bool
    {
        if (preg_match('/^fop:(?:1[89]|2[0-2])\.([1-7])\b/', $key, $m)) return (int)$m[1] === $age;
        if (preg_match('/^fop:15\.(1|2|3\.\d|4)$/', $key, $m)) return [1 => '1', '2', '2', '3.1', '3.2', '3.3', '4'][$age] === $m[1];
        if (preg_match('/^fop:33\.1\.(\d+)$/', $key, $m)) return (int)$m[1] === $age - 1;
        if (preg_match('/^fop:33\.2\.(\d+)$/', $key, $m)) return [1 => 1, 2, 2, 3, 4, 5, 6, 7][$m[1]] === $age;
        if (preg_match('/^fop:35\.(1[4-7])$/', $key, $m)) return (int)$m[1] === min(17, 13 + $age);
        return true;
    }
}
