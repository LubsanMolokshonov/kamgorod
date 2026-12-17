<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/lib/editorial-materials.php';

$args = array_slice($argv, 1);
if ($args && $args !== ['--apply']) {
    fwrite(STDERR, "Использование: php scripts/import-editorial-materials.php [--apply]\n");
    exit(2);
}
try {
    $packages = editorialMaterialPackages();
    if (!$args) {
        echo "Проверка исходников без подключения к БД. Для передачи на модерацию укажите --apply.\n";
        foreach ($packages as $slug => $p) {
            echo $slug, ' · ', $p['record']['file_format'], ' · ', $p['record']['title'], PHP_EOL;
        }
        exit(0);
    }
    require __DIR__ . '/../config/database.php';
    foreach (importEditorialMaterials($db, $packages) as $slug => $result) {
        echo $slug, ' · ', $result, PHP_EOL;
    }
} catch (Throwable $e) {
    $detail = $e instanceof PDOException ? 'Ошибка БД, проверьте схему и подключение' : $e->getMessage();
    fwrite(STDERR, "Импорт прерван. $detail\n");
    exit(1);
}
