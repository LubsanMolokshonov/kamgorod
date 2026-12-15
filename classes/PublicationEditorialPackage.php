<?php
declare(strict_types=1);

/** Данные для удалённой редактуры и проверенный снимок версии для закрытого предпросмотра. */
final class PublicationEditorialPackage
{
    private const PREFIX = '/assets/images/blog/journal/';
    private const MARKER = '<!--illustration-->';
    private const PUBLIC_URL = '(?:https://(?:[a-z0-9-]+\.)*(?:gov\.ru|edu\.ru|edsoo\.ru|consultant\.ru|garant\.ru)/'
        . '|(?:https://fgos\.pro)?/(?:blog|publikaciya|kursy|materialy|konkursy|olimpiady|vebinary|zhurnal)/)[a-z0-9_./-]*';
    private const TAGS = [
        'p', 'h2', 'h3', 'h4', 'strong', 'em', 'u', 'blockquote', 'br', 'hr', 'ol', 'ul',
        'li', 'a', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
        'sup', 'sub', 'pre', 'code',
    ];

    private static function root(): string
    {
        $path = PHP_SAPI === 'cli' && defined('PUBLICATION_EDITORIAL_TEST_ROOT')
            ? PUBLICATION_EDITORIAL_TEST_ROOT : dirname(__DIR__);
        return realpath($path) ?: throw new RuntimeException('Каталог проекта недоступен.');
    }

    /** Только текст и известные редакционные изображения. Не передаём профиль, исходный файл и его реквизиты. */
    public static function input(array $publication): array
    {
        $body = self::parse($publication['content'] ?? null);
        $images = $body->getElementsByTagName('img');
        if ($images->length > 1) {
            throw new RuntimeException('Для нескольких исходных иллюстраций требуется редактор.');
        }
        $title = self::text($publication['title'] ?? null, 500);
        $annotation = self::text(strip_tags((string)($publication['annotation'] ?? '')), 10000, true);
        $html = trim(self::render($body, false));
        $plain = self::plain($html);
        if (trim($plain) === '' || str_contains($plain, 'Содержание публикации сокращено из-за большого объёма')) {
            throw new RuntimeException('Не удалось получить полный текст статьи.');
        }
        self::assertAnonymous($title . "\n" . $annotation . "\n" . $plain, $publication);
        $coverPath = $publication['cover_image_url'] ?? '';
        $inlinePath = $images->item(0)?->getAttribute('src') ?? '';
        return [
            'title' => $title, 'annotation' => $annotation, 'html' => $html,
            'cover' => self::existingImage($coverPath, true),
            'inline' => self::existingImage($inlinePath, false),
        ];
    }

    /** Отдельная статья редакции. Исходное тело, вложения и профиль остаются на ФГОС. */
    public static function topic(array $publication): array
    {
        $title = $annotation = '';
        foreach (['title','annotation'] as $field) {
            try {
                $value = self::text(strip_tags((string)($publication[$field] ?? '')), $field === 'title' ? 500 : 10000);
                self::assertAnonymous($value, $publication);
                if ($field === 'title') $title = $value;
                else $annotation = $value;
            } catch (RuntimeException) {
                // Не передаём даже часть поля, если оно содержит возможные идентификаторы.
            }
        }
        if (mb_strlen($title) < 10 && mb_strlen($annotation) < 70) {
            throw new RuntimeException('Недостаточно обезличенных данных для темы.');
        }
        $title = $title ?: 'Методический практикум';
        return self::input(['title'=>$title, 'annotation'=>$annotation, 'cover_image_url'=>'',
            'content'=>'<p>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</p>'] + $publication);
    }

    /** Минимальный повтор. Убираем собственные имена и цитаты, не используем аннотацию и вложения. */
    public static function shortTopic(array $publication): array
    {
        $title = self::text($publication['title'] ?? null, 500);
        $word = '\p{Lu}\p{Ll}{1,35}(?:-\p{Lu}\p{Ll}{1,35})?';
        $safe = preg_replace(['~«[^»]+»|"[^"]+"~u', '~\b' . $word . '(?:\h+' . $word . ')+\b~u',
            '~\b' . $word . '\h+[А-ЯЁ]\.(?:\h*[А-ЯЁ]\.)?~u'], ' ', $title);
        $safe = trim(preg_replace('/\s+/u', ' ', $safe), " \t\n-,:.");
        if (mb_strlen($safe) < max(24, mb_strlen($title) * 0.55) || mb_strlen($safe) > 230
            || preg_match('~[@?&=]|://|\b\p{Lu}{6,}\h+\p{Lu}{6,}\b~u', $safe)) {
            throw new RuntimeException('Недостаточно обезличенных данных для темы.');
        }
        return self::topic(['title'=>$safe, 'annotation'=>''] + $publication);
    }

    /** Для сокращённого исходника разрешён только отдельный материал по теме. */
    public static function forWorker(array $publication): array
    {
        try {
            return ['input' => self::input($publication), 'filtered' => false];
        } catch (RuntimeException $original) {
            if (($publication['source'] ?? '') !== 'upload' || !self::filterable($original)) {
                throw $original;
            }
        }

        try {
            $body = self::parse($publication['content']);
            // Вырезание фрагментов не должно скрывать недопустимый HTML, вложения или обрыв документа.
            if (str_contains($body->textContent, 'Содержание публикации сокращено из-за большого объёма')) {
                throw $original;
            }
            foreach ($body->getElementsByTagName('*') as $tag) {
                if (!in_array($tag->tagName, self::TAGS, true)
                    && !in_array($tag->tagName, ['h1','h5','h6','b','i','div','span','section'], true)) {
                    throw $original;
                }
                foreach ($tag->attributes as $attr) {
                    if ($attr->name === 'href' && $tag->tagName === 'a'
                        && preg_match('~^(?:https?://|mailto:|/)[^\s\\\\]+$~iD', $attr->value)) {
                        continue;
                    }
                    if (!in_array($attr->name, ['colspan', 'rowspan', 'class', 'id', 'data-id'], true)) {
                        throw $original;
                    }
                }
            }

            $blocks = [];
            $removed = [];
            $references = false;
            $header = [];
            $inHeader = true;
            foreach ($body->childNodes as $node) {
                if ($node instanceof DOMText && trim($node->textContent) === '') { continue; }
                if (!$node instanceof DOMElement) { throw $original; }
                $html = $node->ownerDocument->saveHTML($node);
                $line = trim(preg_replace('/\s+/u', ' ', self::plain($html)));
                if ($line === '') { continue; }
                $i = count($blocks);
                $blocks[] = [$html, $line, $node->tagName];
                if (preg_match('~^(?:список (?:использованн(?:ой|ых) |рекомендуемой )?(?:литературы|источников)|литература|библиография|источники|интернет-ресурсы|использованная литература)\s*[:.]?$~iu', $line)) {
                    $references = true;
                }
                if ($references) {
                    $removed[$i] = true;
                    continue;
                }
                // Имя, должность и учреждение могут быть на соседних строках титульного блока.
                $inHeader = $inHeader && $i < 12 && in_array($node->tagName, ['p','h1','h2','h3','h4','h5','h6'], true)
                    && mb_strlen($line) < 220 && !preg_match('~^(?:введение|основная часть|актуальность|цель|аннотация)\s*[:.]?$~iu', $line);
                if ($inHeader) { $header[$i] = true; }
                try {
                    self::input(['content' => $html, 'annotation' => '', 'cover_image_url' => ''] + $publication);
                } catch (RuntimeException $error) {
                    if (!self::filterable($error)) { throw $original; }
                    // В длинном абзаце могут быть и описание упражнения, и ссылка.
                    // Не выбрасываем методическую часть из-за одного фрагмента.
                    if ($node->tagName === 'p' && mb_strlen($line) >= 220) {
                        if (preg_match('~\b(?:ученик|ученица|воспитанник|воспитанница|обучающийся|обучающаяся|родитель|реб[её]нок)\b~iu', $line)) {
                            throw $original;
                        }
                        $safe = self::cleanParagraph($node, $publication);
                        if ($safe === $html) { throw $original; }
                        self::input(['content' => $safe, 'annotation' => '', 'cover_image_url' => ''] + $publication);
                        $blocks[$i] = [$safe, trim(self::plain($safe)), 'p'];
                        continue;
                    }
                    $collection = in_array($node->tagName, ['table','ul','ol'], true);
                    $citation = preg_match('~https?://|www\.|\b[А-ЯЁ]\.\s*[А-ЯЁ]\.~u', $html);
                    $signature = $inHeader && $node->tagName === 'p';
                    // Не маскируем контакт ребёнка или частный случай внутри методического текста.
                    if ((!$collection && !$citation && !$signature)
                        || preg_match('~\b(?:учени[кц]|воспитанни|реб[её]н|дата рождения|родител|паспорт|снилс|адрес проживания)|\b\d{1,2}\s*[а-яё]?\s*класс~iu', $line)
                        || (!$signature && preg_match('~@|\b(?:тел\.|телефон|моб\.)|(?:\d[\s().-]*){10,}~iu', $line))) {
                        throw $original;
                    }
                    $removed[$i] = true;
                }
            }

            if (array_intersect_key($header, $removed)) { $removed += $header; }
            $kept = [];
            $paragraphs = 0;
            foreach ($blocks as $i => [$html, $line, $tag]) {
                if (isset($removed[$i])) { continue; }
                $kept[] = $html;
                if ($tag === 'p' && mb_strlen($line) >= 80) { $paragraphs++; }
            }
            $content = implode("\n", $kept);
            $length = mb_strlen(preg_replace('/\s+/u', '', self::plain($content)));
            $total = mb_strlen(preg_replace('/\s+/u', '', $body->textContent));
            if ($paragraphs < 2 || $length < 600 || $length < $total * 0.65) { throw $original; }
            $copy = ['content' => $content] + $publication;
            try {
                self::assertAnonymous(strip_tags((string)($copy['annotation'] ?? '')), $publication);
            } catch (RuntimeException $error) {
                if (!self::filterable($error)) { throw $original; }
                $copy['annotation'] = '';
            }
            return ['input' => self::input($copy), 'filtered' => true];
        } catch (RuntimeException $unsafe) {
            throw $original;
        }
    }

    /** Только точные сведения профиля и отдельные ссылки. Соседние слова и реплики не вырезаем. */
    private static function cleanParagraph(DOMElement $node, array $publication): string
    {
        $copy = $node->cloneNode(true);
        $xpath = new DOMXPath($node->ownerDocument);
        $replacements = [];
        foreach (['author_name' => 'педагог', 'author_organization' => 'образовательная организация'] as $key => $label) {
            $value = trim((string)($publication[$key] ?? ''));
            if ($key === 'author_name'
                ? !preg_match('~^\pL[\pL-]+(?:\h+\pL[\pL-]+){2}$~uD', $value)
                : mb_strlen($value) < 10 || !preg_match('~\pL{3}~u', $value)) {
                continue;
            }
            $replacements['~(?<![\pL\d-])' . preg_quote($value, '~') . '(?![\pL\d-])~u'] = $label;
        }
        // Только замкнутая библиографическая ссылка с годом. Инициалы в повествовании оставляем на проверку.
        $surname = '[А-ЯЁ][а-яё-]{2,40}';
        $initials = '[А-ЯЁ]\.\h*[А-ЯЁ]\.';
        $citation = '(?:' . $surname . '\h+' . $initials . '|' . $initials . '\h*' . $surname . ')'
            . ',?\h+(?:18|19|20)\d{2}(?:,\h*с\.\h*\d{1,4}(?:[-–]\d{1,4})?)?';
        $replacements['~\h*(?:\(\h*' . $citation . '\h*\)|\[\h*' . $citation . '\h*\])~u'] = '';
        foreach ($xpath->query('.//a[@href]', $copy) as $anchor) {
            $url = $anchor->getAttribute('href');
            if (preg_match('~^' . self::PUBLIC_URL . '$~iD', $url) || !preg_match('~^https?://~i', $url)) { continue; }
            $caption = trim($anchor->textContent);
            if ($caption === $url || preg_match('~^(?:источник|ссылка|подробнее|здесь)$~iuD', $caption)) {
                $anchor->parentNode->replaceChild($node->ownerDocument->createTextNode(
                    $caption === $url ? 'источник' : $caption
                ), $anchor);
            }
        }
        foreach ($xpath->query('.//text()[not(ancestor::a)]', $copy) as $text) {
            $text->data = preg_replace(array_keys($replacements), array_values($replacements), $text->data);
        }
        return $node->ownerDocument->saveHTML($copy);
    }

    private static function filterable(RuntimeException $error): bool
    {
        return in_array($error->getMessage(), [
            'Требуется проверка ссылки редактором.',
            'Возможны идентифицирующие данные. Нужна проверка редактора.',
            'Обнаружена возможная подпись. Нужна проверка редактора.',
            'В списке или таблице возможны личные данные. Нужна проверка редактора.',
            'Возможное имя ученика в списке. Нужна проверка редактора.',
        ], true);
    }

    private static function text(mixed $value, int $limit, bool $optional = false): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit
            || (!$optional && trim($value) === '') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F<>]/u', $value)) {
            throw new RuntimeException('Некорректное текстовое поле редакции.');
        }
        return trim($value);
    }

    /** Не склеиваем имя и подпись между соседними абзацами и ячейками. */
    private static function plain(string $html): string
    {
        $text = preg_replace('~</(?:p|li|h\d|tr|blockquote|caption)>|<br>~i', "\n", $html);
        $text = preg_replace('~</(?:td|th)>~i', ' ', $text);
        return html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** При сомнении оставляем работу на проверку до первого запроса к генератору. */
    private static function assertAnonymous(string $text, array $publication): void
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\p{Cf}\x{00ad}]/u', '', $text);
        $lines = preg_replace('/\h+/u', ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        // В библиографии адрес первоисточника нередко одновременно служит текстом ссылки.
        // Удаляем его только из проверяемой копии. URL с параметрами не пропускаем.
        $text = preg_replace('~(?<![\pL\pN/])' . self::PUBLIC_URL . '(?=$|[\s,;!)}\]»])~iu', ' ', $text);
        // Ищем пару слов, похожих на имя и фамилию, рядом с явным обозначением
        // класса или роли. «ФГОС НОО, 3 класс» и обычные заголовки не считаем именами.
        $word = '(?:\p{Lu}\p{Ll}{1,35}(?:-\p{Lu}\p{Ll}{1,35})?|[А-ЯЁ]{4,35})';
        $name = '\b' . $word . ' ' . $word . '\b';
        $grade = '(?i:(?:[1-9]|1[01])(?:[-–](?:й|м|го|ом))?\s*[«"]?[а-яёa-z]?[»"]?)';
        $context = '(?i:\b(?:' . $grade . '\s*(?:класс(?:[аеу]|ом|ов|ах|ы)?\b|кл\.)'
            . '|класс\s*[:№]?\s*' . $grade . '(?!\pL|\d)'
            . '|ученик(?:и|а|ов)?\b|учениц(?:а|ы)?\b|воспитанни(?:к|ца|ки|цы|ков)\b'
            . '|обучающ(?:ийся|аяся|иеся|ихся|егося|ейся)\b|учащ(?:ийся|аяся|иеся|ихся)\b))';
        $gap = '[\s,.:;№()—–-]{1,12}';
        // Не составляем искусственную пару из заголовка и первого слова абзаца.
        if (preg_match('~' . $name . $gap . $context . '|' . $context . $gap . $name . '~u', $lines) !== 0
            || preg_match('~\b(?i:автор|подготовил[а]?|составил[а]?|классный руководитель|родитель)' . $gap . $name . '~u', $lines) !== 0) {
            throw new RuntimeException('Обнаружена возможная подпись. Нужна проверка редактора.');
        }
        $checks = [
            '~\b(?:фамилия[,\s]+имя\b|ф\.\s*и\.\s*о\.|дата\s+рожд\.|\d{4}\s*г\.\s*р\.)~iu',
            '~\b(?:тел(?:ефон)?\.?|моб\.)\s*[:=]?\s*\+?\d(?:[\s().-]*\d){5,}~iu',
            '~@|(?:https?://|www\.|t\.me/|vk\.com/)|\b(?:e-?mail|телефон|тел\.|почта|вайбер|whatsapp)\s*[:=]~iu',
            '~(?<!\d)(?:\+?7|8)?(?:[\s().-]*\d){10,}(?!\d)~u',
            '~\b(?:паспорт|снилс|инн|фио|дата рождения|адрес проживания|контактные данные)\b~iu',
            '~\b(?:гимназия|школа|лицей|сош|доу|мб[од]оу|гб[од]оу|детский сад)\s*№\s*\d~iu',
            '~\b(?:ул\.|улица|переулок|проспект)\s+[а-яё-]+[, ]+(?:д\.?\s*)?\d~iu',
            '~\b[А-ЯЁ][а-яё-]+\s+[А-ЯЁ][а-яё-]+(?:вич|вна|ична)\b~u',
            '~\b(?:[А-ЯЁ][а-яё-]{2,}\s+[А-ЯЁ]\.\s*[А-ЯЁ]\.|[А-ЯЁ]\.\s*[А-ЯЁ]\.\s*[А-ЯЁ][а-яё-]{2,})~u',
        ];
        foreach (['author_name', 'author_organization'] as $field) {
            $known = trim(preg_replace('/\s+/u', ' ', (string)($publication[$field] ?? '')));
            if ($field === 'author_name' && str_contains($known, ' ')) {
                foreach (explode(' ', $known) as $part) {
                    if (mb_strlen($part) >= 3) {
                        $checks[] = '~(?<!\pL)' . preg_quote($part, '~') . '(?!\pL)~iu';
                    }
                }
            }
            if (mb_strlen($known) >= 3) {
                $checks[] = '~(?<!\pL)' . preg_quote($known, '~') . '(?!\pL)~iu';
            }
        }
        foreach ($checks as $pattern) {
            if (preg_match($pattern, $text) !== 0) {
                throw new RuntimeException('Возможны идентифицирующие данные. Нужна проверка редактора.');
            }
        }
    }

    /** В списках и таблицах имя часто указано без класса, в том числе в соседних ячейках. */
    private static function checkRosterRow(DOMElement $row): void
    {
        $parts = [];
        $word = '[А-ЯЁ][а-яё]{1,35}(?:-[А-ЯЁ][а-яё]{1,35})?';
        foreach ($row->tagName === 'tr' ? $row->childNodes : [$row] as $cell) {
            $value = preg_replace('/[\p{Cf}\x{00ad}]/u', '', $cell->textContent);
            $part = trim(preg_replace('/\s+/u', ' ', $value));
            if ($part === '') { continue; }
            if (preg_match('~^(?:\d+[.)] )?' . $word . ' ' . $word . '$~u', $part) !== 0) {
                throw new RuntimeException('Возможное имя ученика в списке. Нужна проверка редактора.');
            }
            $parts[] = $part;
        }
        $line = implode(' ', $parts);
        $surname = '[А-ЯЁ][а-яё]{1,30}(?:[оеё]ва?|ин[а]?|ына?|ск(?:ий|ая)|енко|чук|ян|дзе|швили|ых|их)';
        $pair = '(?:' . $surname . ' ' . $word . '|' . $word . ' ' . $surname . ')';
        // Не принимаем любые два заглавных слова из соседних колонок за ФИО.
        if (preg_match('~\b' . $pair . '\b~u', $line) !== 0
            || preg_match('~\b' . mb_strtoupper($pair, 'UTF-8') . '\b~u', $line) !== 0) {
            throw new RuntimeException('В списке или таблице возможны личные данные. Нужна проверка редактора.');
        }
    }

    private static function parse(mixed $html): DOMElement
    {
        if (!is_string($html) || strlen($html) > 1600000 || !mb_check_encoding($html, 'UTF-8')
            || trim($html) === '' || str_contains($html, "\0")
            || preg_match('~<\s*(?:[!?](?!--)|/?(?:body|head|html|script|style|iframe|svg|math|object|template|textarea)\b)~iu', $html)) {
            throw new RuntimeException('Содержимое статьи требует проверки.');
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $ok = $doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$ok || !$body) {
            throw new RuntimeException('Не удалось прочитать разметку статьи.');
        }
        return $body;
    }

    /** Заново собираем HTML только из разрешённых тегов. Не копируем исходный фрагмент после проверки DOM. */
    private static function render(DOMElement $parent, bool $result): string
    {
        $out = '';
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                $out .= htmlspecialchars($node->data, ENT_QUOTES, 'UTF-8');
                continue;
            }
            if ($node instanceof DOMComment && (!$result || ($node->data === 'illustration' && $parent->tagName === 'body'))) {
                $out .= $result ? self::MARKER : '';
                continue;
            }
            if (!$node instanceof DOMElement) {
                throw new RuntimeException('Неожиданный узел в HTML статьи.');
            }
            $tag = $node->tagName;
            if ($tag === 'li' || $tag === 'tr') {
                self::checkRosterRow($node);
            }
            if (!$result) {
                if ($tag === 'img') { continue; }
                if (in_array($tag, ['section', 'div', 'span', 'figure', 'figcaption'], true)) {
                    $out .= self::render($node, false);
                    continue;
                }
                $tag = ['h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4', 'i' => 'em', 'b' => 'strong'][$tag] ?? $tag;
            }
            if (!in_array($tag, self::TAGS, true)) {
                throw new RuntimeException('Недопустимый элемент в HTML статьи.');
            }
            $out .= '<' . $tag;
            foreach ($node->attributes as $attr) {
                $name = $attr->name;
                $value = $attr->value;
                if ($tag === 'a' && $name === 'href') {
                    // Разрешаем только публичные разделы и публичные первоисточники без учётных данных и параметров.
                    if (str_contains($value, '..') || !preg_match('~^' . self::PUBLIC_URL . '$~iD', $value)) {
                        throw new RuntimeException('Требуется проверка ссылки редактором.');
                    }
                } elseif (in_array($tag, ['td', 'th'], true) && in_array($name, ['colspan', 'rowspan'], true)) {
                    if (!preg_match('/^[1-9]\d{0,2}$/D', $value)) {
                        throw new RuntimeException('Проверьте размеры таблицы.');
                    }
                } elseif (!$result) {
                    continue;
                } else {
                    throw new RuntimeException('Недопустимый атрибут в HTML редакции.');
                }
                $out .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '"';
            }
            $out .= '>';
            if ($tag !== 'br' && $tag !== 'hr') {
                $out .= self::render($node, $result) . '</' . $tag . '>';
            }
        }
        return $out;
    }

    /** Принимаем редакционные файлы и созданные ранее обложки YandexART. Удаляем метаданные. */
    private static function existingImage(string $path, bool $cover): ?string
    {
        if ($path === '') { return null; }
        if (!preg_match('~^/assets/images/blog/(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.(?:jpe?g|png|webp)$~iD', $path)
            && !($cover && preg_match('~^/uploads/publications/\d{4}/\d{2}/[a-z0-9-]+_img_\d{8}\.jpeg$~iD', $path))) {
            throw new RuntimeException('Неизвестный источник исходного изображения.');
        }
        $file = self::root() . $path;
        if (!file_exists($file)) { return null; }
        if (realpath($file) !== $file || !is_file($file) || filesize($file) > 5000000) {
            throw new RuntimeException('Не удалось проверить исходное изображение.');
        }
        $bytes = file_get_contents($file);
        $info = @getimagesizefromstring($bytes);
        if (!$info || $info[0] * $info[1] > 6000000
            || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('Невозможно безопасно прочитать исходное изображение.');
        }
        if ($info[2] === IMAGETYPE_WEBP) {
            self::webp(base64_encode($bytes), false);
            return base64_encode($bytes);
        }
        if (!($image = @imagecreatefromstring($bytes))) {
            throw new RuntimeException('Повреждён исходный файл.');
        }
        ob_start();
        try {
            if (!imagejpeg($image, null, 92)) {
                throw new RuntimeException('Не удалось подготовить изображение.');
            }
            return base64_encode(ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public static function prepare(array $publication, array $result): array
    {
        $id = (int)($publication['id'] ?? 0);
        if ($id < 1 || !is_bool($result['passed'] ?? null)) {
            throw new RuntimeException('Не указан материал или итог проверки.');
        }
        $html = trim(self::render(self::parse($result['html'] ?? null), true));
        if (substr_count($html, self::MARKER) !== 1 || trim(strip_tags($html)) === '') {
            throw new RuntimeException('Нужны текст и одно место для иллюстрации между блоками.');
        }
        $package = [
            'html' => $html,
            'annotation' => self::text($result['annotation'] ?? null, 1000),
            'cover_alt' => self::text($result['cover_alt'] ?? null, 300),
            'inline_alt' => self::text($result['inline_alt'] ?? null, 300),
            'review' => self::text($result['review'] ?? null, 10000),
            'passed' => $result['passed'],
        ];
        if (($result['companion'] ?? false) === true) {
            $package['companion'] = true;
            $package['heading'] = self::text($result['heading'] ?? null, 150);
        }
        self::assertAnonymous(implode("\n", [
            self::plain($html), $package['annotation'], $package['cover_alt'], $package['inline_alt'], $package['heading'] ?? '',
        ]), $publication);
        foreach (['cover', 'inline'] as $name) {
            $data = $result[$name] ?? null;
            $bytes = self::webp($data, $name === 'cover');
            $package[$name] = self::PREFIX . $id . '/' . hash('sha256', $bytes) . '.webp';
            $package[$name . '_data'] = $data;
        }
        if ($package['cover'] === $package['inline']) {
            throw new RuntimeException('Для текста нужна отдельная иллюстрация.');
        }
        $package['html'] = str_replace(self::MARKER, self::figure($package), $html);
        $package['hash'] = self::digest($package);
        return $package;
    }

    private static function figure(array $package): string
    {
        return '<figure class="pub-inline-img"><img src="' . $package['inline'] . '" alt="'
            . htmlspecialchars($package['inline_alt'], ENT_QUOTES, 'UTF-8') . '" loading="lazy"></figure>';
    }

    private static function webp(mixed $data, bool $cover): string
    {
        if (!is_string($data) || strlen($data) > 2666668 || !($bytes = base64_decode($data, true))
            || strlen($bytes) > 2000000 || base64_encode($bytes) !== $data
            || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP'
            || unpack('V', substr($bytes, 4, 4))[1] !== strlen($bytes) - 8) {
            throw new RuntimeException('Требуется файл WebP до 2 МБ без сторонних данных.');
        }
        // Принимаем только статическую картинку, без EXIF, XMP и анимации.
        $offset = 12;
        $sequence = [];
        while ($offset < strlen($bytes)) {
            if ($offset + 8 > strlen($bytes) || !in_array(substr($bytes, $offset, 4), ['VP8 ', 'VP8L', 'VP8X', 'ALPH'], true)) {
                throw new RuntimeException('Недопустимый блок в WebP.');
            }
            $type = substr($bytes, $offset, 4);
            $sequence[] = $type;
            $length = unpack('V', substr($bytes, $offset + 4, 4))[1];
            if (count($sequence) > 3 || $length < 1 || $offset + 8 + $length > strlen($bytes)
                || ($type === 'VP8X' && ($length !== 10 || (ord($bytes[$offset + 8]) & ~0x10)))
                || ($type === 'VP8 ' && ($length <= 10 || substr($bytes, $offset + 11, 3) !== "\x9d\x01\x2a"))
                || ($type === 'VP8L' && ($length <= 5 || $bytes[$offset + 8] !== "\x2f"))) {
                throw new RuntimeException('Некорректная структура WebP.');
            }
            $offset += 8 + $length + ($length % 2);
        }
        $info = @getimagesizefromstring($bytes);
        // Файл полностью декодируется Pillow на VPS. В PHP без поддержки WebP в GD
        // остаются обязательными чтение заголовка и проверка размеров и блоков RIFF.
        if (!in_array($sequence, [['VP8 '], ['VP8L'], ['VP8X', 'ALPH', 'VP8 '], ['VP8X', 'VP8L']], true)
            || $offset !== strlen($bytes) || !$info || $info[2] !== IMAGETYPE_WEBP
            || ($cover && ($info[0] !== 1200 || $info[1] !== 675))
            || $info[0] < 600 || $info[1] < 300 || $info[0] > 2400 || $info[1] > 2400
            || (function_exists('imagecreatefromwebp') && !@imagecreatefromstring($bytes))) {
            throw new RuntimeException('Изображение повреждено или не соответствует размеру.');
        }
        return $bytes;
    }

    private static function digest(array $package): string
    {
        unset($package['hash']);
        ksort($package);
        return hash('sha256', json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Проверяем и хеш, и связь обоих путей с публикацией и байтами из закрытой версии. */
    public static function verify(array $package, int $publicationId): void
    {
        if (!is_string($package['hash'] ?? null) || !hash_equals(self::digest($package), $package['hash'])) {
            throw new RuntimeException('Контрольная сумма редакции изменилась.');
        }
        $original = $package;
        $original['html'] = str_replace(self::figure($package), self::MARKER, $package['html']);
        $original['cover'] = $package['cover_data'];
        $original['inline'] = $package['inline_data'];
        $validated = self::prepare(['id' => $publicationId], $original);
        if (!hash_equals($package['hash'], $validated['hash'])) {
            throw new RuntimeException('Нарушена целостность материалов редакции.');
        }
    }

    /** Вызывать после проверки качества и блокировки публикации. До этого этапа файлов на сайте нет. */
    public static function publish(array $package): void
    {
        if (!preg_match('~^' . preg_quote(self::PREFIX, '~') . '([1-9]\d*)/[a-f0-9]{64}\.webp$~D', $package['cover'] ?? '', $m)) {
            throw new RuntimeException('Некорректный адрес изображения.');
        }
        self::verify($package, (int)$m[1]);
        $dir = self::root();
        foreach (explode('/', trim(self::PREFIX, '/'). '/' . $m[1]) as $component) {
            $dir .= '/' . $component;
            if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0755) && !is_dir($dir)) || realpath($dir) !== $dir) {
                throw new RuntimeException('Не удалось подготовить безопасную папку изображений.');
            }
        }
        $staged = [];
        try {
            foreach (['cover', 'inline'] as $name) {
                $destination = self::root() . $package[$name];
                $sha = basename($destination, '.webp');
                if (is_link($destination) || (file_exists($destination)
                    && (!is_file($destination) || hash_file('sha256', $destination) !== $sha))) {
                    throw new RuntimeException('Нельзя заменить чужой файл изображения.');
                }
                if (is_file($destination)) { continue; }
                $temp = $dir . '/.journal-' . bin2hex(random_bytes(16));
                $handle = @fopen($temp, 'xb');
                if (!$handle) { throw new RuntimeException('Не удалось создать временную копию.'); }
                $staged[$destination] = $temp;
                try {
                    $bytes = base64_decode($package[$name . '_data'], true);
                    if (fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)
                        || !chmod($temp, 0644) || hash_file('sha256', $temp) !== $sha) {
                        throw new RuntimeException('Не удалось записать изображение полностью.');
                    }
                } finally {
                    fclose($handle);
                }
            }
            foreach ($staged as $destination => $temp) {
                // link публикует только целый файл и не затирает уже существующий путь.
                if (!@link($temp, $destination) && (is_link($destination) || !is_file($destination)
                    || hash_file('sha256', $destination) !== basename($destination, '.webp'))) {
                    throw new RuntimeException('Не удалось разместить изображение.');
                }
            }
        } finally {
            foreach ($staged as $temp) { unlink($temp); }
        }
    }
}
