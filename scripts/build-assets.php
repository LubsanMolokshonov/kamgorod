#!/usr/bin/env php
<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die('CLI only');
}

/**
 * php scripts/build-assets.php собирает общий CSS и отдельные файлы CSS/JS.
 * С --check сравнивает результат с файлами на диске без записи.
 * Публикуем готовые файлы вместе с исходниками, на сервере нет dev-зависимостей.
 */
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../includes/asset-helpers.php';

use MatthiasMullie\Minify\CSS;
use MatthiasMullie\Minify\JS;

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$sources = ['fonts.css', 'main.css', 'search.css', 'redesign.css', 'redesign-info.css'];
$bundle = new CSS();
foreach ($sources as $f) {
    $path = $root . '/assets/css/' . $f;
    if (!is_file($path)) {
        fwrite(STDERR, "ОШИБКА: не найден исходник $path\n");
        exit(1);
    }
    // Внешний @import в середине склейки браузер игнорирует по спецификации —
    // шрифты молча отвалятся. Ловим до того, как это уедет на прод.
    if (preg_match('#@import\s+url\(\s*[\'"]?https?://#i', file_get_contents($path))) {
        fwrite(STDERR, "ОШИБКА: внешний @import в $f — уберите его перед сборкой бандла\n");
        exit(1);
    }
    $bundle->add($path);
}

$builds = ['/assets/css/bundle.min.css' => $bundle];
foreach (minifiedAssetPaths() as $source => $target) {
    if (!is_file($root . $source)) {
        fwrite(STDERR, "ОШИБКА: не найден исходник $source\n");
        exit(1);
    }
    // Не объединяем скрипты: сохраняем порядок defer и условия загрузки виджета.
    $builds[$target] = str_ends_with($source, '.js') ? new JS($root . $source) : new CSS($root . $source);
}

$failed = false;
foreach ($builds as $target => $minifier) {
    $path = $root . $target;
    // Путь нужен для относительных url() в CSS даже при проверке без записи.
    $content = $minifier->execute($path);
    if ($content === '') {
        throw new RuntimeException("Получен пустой файл $target");
    }
    if ($check) {
        if (!is_file($path) || file_get_contents($path) !== $content) {
            fwrite(STDERR, "Нужно пересобрать $target\n");
            $failed = true;
        }
    } elseif (file_put_contents($path, $content) !== strlen($content)) {
        throw new RuntimeException("Не удалось записать $target");
    }
    printf("%s: %d байт (gzip ~%d)\n", basename($path), strlen($content), strlen(gzencode($content, 6)));
}
exit($failed ? 1 : 0);
