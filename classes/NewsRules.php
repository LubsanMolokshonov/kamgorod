<?php
declare(strict_types=1);

require_once __DIR__ . '/News.php';

/** Последний барьер между недоверенным ответом модели и публичной страницей. */
final class NewsRules
{
    public static function normal(string $s): string
    {
        return trim(preg_replace('/[^\p{L}\d]+/u', ' ', str_replace('ё','е',mb_strtolower($s))));
    }

    private static function shingles(string $s, int $n): array
    {
        $tokens = explode(' ', self::normal($s));
        $set = [];
        for ($i=0; $i<=count($tokens)-$n; ++$i) {
            $set[implode(' ', array_slice($tokens,$i,$n))] = true;
        }
        return $set;
    }

    private static function values(string $s): array
    {
        $s = mb_strtolower(preg_replace('/[\p{Z}\t]+/u', ' ', $s));
        $month = '(?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)';
        preg_match_all('~(?:№\s*)?\d+(?:[.,:/-]\d+)*(?:\s*%|\s+'.$month.'(?:\s+\d{4})?|-[а-я]{2,6}\b)?~u', $s, $matches);
        // «5 мая» допустимо и для «5 мая 2026 года», но произвольная подстановка года недопустима.
        $values = $matches[0];
        foreach ($matches[0] as $value) {
            if (preg_match('~^(\d+ '.$month.') (\d{4})$~u',$value,$date)) {
                $values[] = $date[1];
                $values[] = $date[2];
            }
        }
        return array_unique($values);
    }

    public static function slug(string $title, int $id): string
    {
        $letters = preg_split('//u', 'абвгдежзийклмнопрстуфхцчшщъыьэюя', -1, PREG_SPLIT_NO_EMPTY);
        $latin = explode(',', 'a,b,v,g,d,e,zh,z,i,y,k,l,m,n,o,p,r,s,t,u,f,h,ts,ch,sh,sch,,y,,e,yu,ya');
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtr(self::normal($title), array_combine($letters,$latin)));
        return trim(substr($slug,0,105), '-') . '-' . $id;
    }

    /** Возвращает готовые поля только при положительном решении обеих независимых сессий. */
    public static function evaluate(array $source, array $response, array $recent): array
    {
        $draft = $response['draft'] ?? null;
        $review = $response['review'] ?? null;
        if (!is_bool($draft['publish'] ?? null)) throw new UnexpectedValueException('Ответ редактора не распознан');
        if (!$draft['publish']) throw new DomainException(self::reason($draft,'Вне тематики'));
        if (!is_bool($review['verified'] ?? null)) throw new UnexpectedValueException('Нет результата сверки');
        if (!$review['verified']) throw new DomainException(self::reason($review,'Не прошла сверку'));
        if (empty($review['evidence']) || !is_array($review['evidence'])) throw new DomainException('Нет фрагментов источника');
        $original = $source['source_text'];
        $clean = self::normal($original);
        foreach ($review['evidence'] as $quote) {
            if (!is_string($quote) || mb_strlen(self::normal($quote)) < 18 || !str_contains($clean, self::normal($quote))) {
                throw new DomainException('Не найдено подтверждение в первоисточнике');
            }
        }
        foreach (['category','title','lead','event','document_url'] as $field) {
            if (!is_string($draft[$field] ?? null)) throw new UnexpectedValueException('Ошибка формата заметки');
        }
        $parts = $draft['paragraphs'] ?? null;
        if (!is_array($parts) || count($parts)<2 || count($parts)>6 || count(array_filter($parts,'is_string'))!==count($parts)) {
            throw new DomainException('Не хватает содержательных абзацев');
        }
        $category = $draft['category'];
        $title = trim($draft['title']);
        $lead = trim($draft['lead']);
        $body = implode("\n\n",array_map('trim',$parts));
        try {
            News::validate($category,$title,$lead,$body);
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }
        $all = "$title\n$lead\n$body";
        $document = $draft['document_url'];
        if ($document !== '' && (!in_array($document, $source['source_links'], true)
            || !preg_match('~^https://(?:[a-z0-9-]+\.)*(?:gov\.ru|edsoo\.ru|ikp-rao\.ru|firpo\.ru|fipi\.ru)/[^<>"\s]+$~D', $document)
            || !filter_var($document, FILTER_VALIDATE_URL))) {
            throw new DomainException('Ссылка на документ не подтверждена источником');
        }
        $binding = '/\b(?:обязан[ыао]?|вступ(?:ил[аио]?|ит|ают|ает) в силу|утвержд[её]н[аыо]? приказ|вводится требование|начн[её]т действовать)\b/iu';
        if (preg_match($binding,$all) && ($document === '' || !preg_match('/(?:№|приказ|постановлени|закон)/iu', $original)
            || !preg_match($binding,$original)
            || preg_match('/\b(?:проект[аеуом]* (?:приказа|закона|постановления)|законопроект|общественное обсуждение)/iu',$original))) {
            throw new DomainException('Не подтверждены документ и статус нормативного требования');
        }
        preg_match_all('/«([^»]{48,})»/u',$all,$quotes);
        foreach ($quotes[1] as $quote) {
            if (!str_contains($clean,self::normal($quote))) throw new DomainException('Цитата расходится с источником');
        }
        if (array_diff(self::values($all), self::values($original."\n".$source['source_title']))) {
            throw new DomainException('Есть неподтверждённое число, дата или номер документа');
        }
        if (preg_match('/(?:https?:|@|(?:\+7|8)[\s(-]*\d{3}[\s)-]*\d{3}[\s-]*\d{2}[\s-]*\d{2})/u',$all)) {
            throw new DomainException('Обнаружены контактные данные или ссылки');
        }
        $shingles = self::shingles("$lead $body",5);
        if (count(array_intersect_key($shingles,self::shingles($original,5))) > 0.38*count($shingles)) {
            throw new DomainException('Слишком много дословных совпадений с источником');
        }
        $event = self::normal($draft['event']);
        if (mb_strlen($event)<8) throw new DomainException('Не определено событие');
        $eventHash = hash('sha256',$event);
        $words = self::shingles($title,1);
        foreach ($recent as $row) {
            $other = self::shingles($row['title'],1);
            if ($row['event_hash']===$eventHash || count(array_intersect_key($words,$other)) >= .75*count($words+$other)) {
                throw new DomainException('Событие уже освещалось');
            }
        }
        return compact('category','title','lead','body','document','eventHash');
    }

    private static function reason(array $decision, string $fallback): string
    {
        $value = $decision['reason'] ?? '';
        if (!is_string($value) || preg_match('/[<>@]|\d{7}|https?:/i',$value)) return $fallback;
        return mb_substr(trim($value),0,300) ?: $fallback;
    }
}
