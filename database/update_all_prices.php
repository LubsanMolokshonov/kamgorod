<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

$args = array_slice($argv, 1);
if ($args && $args !== ['--apply']) {
    fwrite(STDERR, "Использование: php database/update_all_prices.php [--apply]\n");
    exit(2);
}

require_once __DIR__ . '/../config/database.php';

try {
    $preview = file_get_contents(__DIR__ . '/update_prices.sql');
    $name = '211_competition_price_169.sql';
    $update = file_get_contents(__DIR__ . '/migrations/' . $name);
    if (!$preview || !$update) throw new RuntimeException('Нет SQL для проверки цены');

    $countBase = static function () use ($db, $preview): int {
        $count = 0;
        foreach ($db->query($preview) as $row) {
            echo $row['price'], ' ₽ — ', $row['competition_count'], " конкурсов\n";
            if ((float)$row['price'] === 149.0) $count = (int)$row['competition_count'];
        }
        return $count;
    };
    if (!$args) {
        $count = $countBase();
        echo "Без изменений. К переводу на 169 ₽ — $count. Для записи укажите --apply.\n";
        exit(0);
    }

    $db->beginTransaction();
    $applied = $db->prepare('SELECT id FROM migrations WHERE migration_name = ? FOR UPDATE');
    $applied->execute([$name]);
    if ($applied->fetchColumn() !== false) {
        $db->rollBack();
        echo "Миграция 211 уже выполнена. Цены не изменены.\n";
        exit(0);
    }
    $applied->execute(['210_competition_price_history.sql']);
    if (!$applied->fetchColumn()) {
        throw new RuntimeException('Для снимка цен нужна миграция 210');
    }
    $expected = $countBase();
    // В 211 ровно два запроса без внутренних точек с запятой. Внешняя транзакция
    // дополнительно включает проверку результата и регистрацию миграции.
    $parts = array_map('trim', explode(';', trim(preg_replace('/^--.*$/m', '', $update), ";\r\n ")));
    if (count($parts) !== 4 || $parts[0] !== 'BEGIN' || $parts[3] !== 'COMMIT') {
        throw new RuntimeException('Изменился формат миграции 211');
    }
    $db->exec($parts[1]);
    $changed = $db->exec($parts[2]);
    if ($changed !== $expected || $countBase() !== 0) {
        throw new RuntimeException('Состав каталога изменился');
    }
    $db->prepare('INSERT INTO migrations (migration_name) VALUES (?)')->execute([$name]);
    $db->commit();
    echo "На 169 ₽ переведено конкурсов: $changed.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Не удалось обновить цены. Проверьте каталог и состояние БД.\n");
    exit(1);
}
