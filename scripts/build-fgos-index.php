<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

/**
 * Локальная пересборка служебного индекса по сверенным экземплярам приказов.
 * Сети нет. Источники и команды получения перечислены в README библиотеки.
 */
function sourceText(string $text): string
{
    return trim(preg_replace('/\s+/u', ' ', $text));
}

/** В PDF длинные строки таблиц сливаются между колонками. Берём ячейки из HTML того же акта. */
function fopTableRows(string $filename): array
{
    if (!is_file($filename)) {
        throw new RuntimeException('Нет файла raw/fop-do-tables.html. См. инструкцию библиотеки.');
    }
    $dom = new DOMDocument();
    $dom->loadHTMLFile($filename, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $result = [];
    foreach ($xpath->query('//table[@class="primeTab"]') as $table) {
        $title = $xpath->evaluate('string(preceding-sibling::p[1])', $table);
        if (!preg_match('/^([\d.]+)\.\s/u', $title, $m)) {
            throw new RuntimeException('У таблицы нет номера пункта.');
        }
        $point = $m[1];
        // Надстрочные цифры относятся к сноскам, а не к значению в ячейке.
        foreach ($xpath->query('.//span[contains(@style,"super")]', $table) as $note) {
            $note->parentNode->removeChild($note);
        }
        $rows = [];
        foreach ($xpath->query('.//tr', $table) as $i => $row) {
            $col = 0;
            foreach ($xpath->query('th|td', $row) as $cell) {
                while (isset($rows[$i][$col])) {
                    ++$col;
                }
                $value = sourceText($cell->textContent);
                for ($d = 0; $d < max(1, (int)$cell->getAttribute('rowspan')); ++$d) {
                    for ($h = 0; $h < max(1, (int)$cell->getAttribute('colspan')); ++$h) {
                        $rows[$i + $d][$col + $h] = $value;
                    }
                }
            }
        }
        $header = array_shift($rows);
        if ($point === '35.14' || $point === '35.15') {
            foreach (array_shift($rows) as $i => $label) {
                if ($label !== $header[$i]) {
                    $header[$i] .= ' (' . $label . ')';
                }
            }
        }
        $period = '';
        foreach ($rows as $cells) {
            if (count($cells) !== count($header)) {
                throw new RuntimeException("ФОП ДО, п. $point. Не совпадает число столбцов.");
            }
            if (count(array_unique($cells)) === 1) {
                $period = $cells[0] . ' | ';
                continue;
            }
            $result[$point][] = $period . implode(' | ', array_map(
                fn($key, $value) => $key . ' — ' . $value, $header, $cells
            ));
        }
    }
    return $result;
}

/** Пункты с отображением на страницу PDF. Вырезаем обложки, редакционные пометы и сноски на другие акты. */
function guideParagraphs(string $file, string $doc): array
{
    $command = 'pdftotext -layout -enc UTF-8 ' . escapeshellarg($file) . ' -';
    exec($command, $lines, $code);
    if ($code !== 0) {
        throw new RuntimeException('Нужен pdftotext (Poppler).');
    }
    $points = [];
    $point = null;
    $page = 1;
    $paragraph = '';
    $start = 1;
    $flush = static function () use (&$paragraph, &$points, &$point, &$start, $doc) {
        if ($paragraph === '') {
            return;
        }
        $text = sourceText($paragraph);
        $paragraph = '';
        if (preg_match('/^(?:[IV]+\.|-{5,}|<\d+>)/u', $text)) {
            // В отличие от ссылочных сносок, сноска 5 ФГОС содержит отдельное ограничение.
            if ($doc === 'fgos' && str_starts_with($text, '<5> ')) {
                $points[$point][] = [$start, substr($text, 4)];
            }
            return;
        }
        if (preg_match('/^([1-9]\d?(?:\.\d+)*)\. (.+)$/u', $text, $m)) {
            $point = $m[1];
            $text = $m[2];
        }
        if ($point !== null) {
            $points[$point][] = [$start, preg_replace('/ *<\d+>/', '', $text)];
        }
    };
    foreach ($lines as $line) {
        $page += substr_count($line, "\f");
        $line = trim(str_replace("\f", '', $line));
        if ($line === '' || preg_match('/^(?:\(.*Приказ.*Минпросвещения|[IV]+\. |-{5,}|<\d+>|[1-9]\d?(?:\.\d+)*\. |\d+\) )/u', $line)) {
            $flush();
        }
        if ($line === '' || preg_match('/^\(.*Приказ.*Минпросвещения/u', $line)) {
            continue;
        }
        if ($paragraph === '') {
            $start = $page;
        }
        $paragraph .= ' ' . $line;
    }
    $flush();
    return $points;
}

/** Группируем целые абзацы. Если один больше окна, предпочитаем границу предложения. */
function guideChunks(array $paragraphs): Generator
{
    $buffer = '';
    $first = 0;
    foreach ($paragraphs as [$page, $text]) {
        if ($buffer !== '' && mb_strlen($buffer . ' ' . $text) > 1300) {
            yield [$first, $buffer];
            $buffer = '';
        }
        while (mb_strlen($text) > 1300) {
            $head = mb_substr($text, 0, 1300);
            $pos = max(mb_strrpos($head, '. '), mb_strrpos($head, '; '));
            if ($pos < 600) {
                $pos = mb_strrpos($head, ' ');
            }
            if (!$pos) {
                throw new RuntimeException('Не удалось разделить абзац.');
            }
            yield [$page, trim(mb_substr($text, 0, $pos + 1))];
            $text = ltrim(mb_substr($text, $pos + 1));
        }
        if ($buffer === '') {
            $first = $page;
        }
        $separator = str_contains($text, ' | ') ? "\n" : ' ';
        $buffer = trim($buffer . $separator . $text);
    }
    if ($buffer !== '') {
        yield [$first, $buffer];
    }
}

try {
    if (count($argv) !== 2 || !in_array($argv[1], ['--write', '--verify'], true)) {
        throw new InvalidArgumentException('php scripts/build-fgos-index.php --verify или --write');
    }
    $dir = dirname(__DIR__) . '/editorial/source-library';
    $target = $dir . '/fgos/index.json';
    $catalog = json_decode(file_get_contents($dir . '/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
    $sources = array_column($catalog['sources'], null, 'id');
    $index = [];
    foreach (['fgos' => 'FGOS-DO-2022', 'fop' => 'FOP-DO-2022'] as $doc => $key) {
        $source = $sources[$key];
        $file = $dir . '/' . $source['raw_file'];
        if (!is_file($file) || hash_file('sha256', $file) !== $source['raw_sha256']) {
            throw new RuntimeException("$key. Нет PDF либо его SHA256 изменился. Проверьте редакцию.");
        }
        $points = guideParagraphs($file, $doc);
        if ($doc === 'fop') {
            $tables = fopTableRows($dir . '/raw/fop-do-tables.html');
            $digest = hash('sha256', json_encode($tables, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            if (count($tables) !== 11 || $digest !== $source['tables_sha256']) {
                throw new RuntimeException('Изменились таблицы ФОП ДО. Проверьте ячейки. SHA256 ' . $digest);
            }
            foreach ($tables as $point => $rows) {
                [$page, $title] = $points[$point][0];
                $points[$point] = [[$page, $title]];
                foreach ($rows as $row) {
                    $points[$point][] = [$page, $row];
                }
            }
        }
        if (count($points) !== ($doc === 'fgos' ? 61 : 395)) {
            throw new RuntimeException("$key. Проверьте нумерацию пунктов (" . count($points) . ').');
        }
        foreach ($points as $number => $paragraphs) {
            $point = (string)$number;
            foreach (guideChunks($paragraphs) as $i => [$page, $text]) {
                $id = "$doc:$point" . ($i ? ':' . ($i + 1) : '');
                $url = $source['url'] . '#page=' . $page;
                $edition = $source['edition'];
                $index[] = json_encode(compact('id', 'doc', 'point', 'text', 'url', 'edition'),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            }
        }
    }
    $output = "[\n" . implode(",\n", $index) . "\n]\n";
    if ($argv[1] === '--write') {
        if (file_put_contents($target . '.tmp', $output, LOCK_EX) !== strlen($output)
            || !rename($target . '.tmp', $target)) {
            throw new RuntimeException('Ошибка записи индекса.');
        }
    } elseif (!is_file($target) || file_get_contents($target) !== $output) {
        throw new RuntimeException('Версия в Git отличается от результата сборки.');
    }
    printf("Нормативных фрагментов %d, SHA256 %s\n", count($index), hash('sha256', $output));
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
