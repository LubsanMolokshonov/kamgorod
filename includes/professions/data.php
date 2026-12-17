<?php
declare(strict_types=1);

require_once __DIR__ . '/../url-helper.php';
require_once __DIR__ . '/../installment-helper.php';
require_once __DIR__ . '/../../classes/CoursePriceAB.php';

function professionGuide(): array
{
    return json_decode(file_get_contents(__DIR__ . '/guide.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** Номер профиля равен ID переподготовки. Повышение квалификации подбирается редакцией отдельно. */
function professionCourseTypes(array $profiles): array
{
    $types = [];
    foreach ($profiles as $profile) {
        $types[$profile['id']] = 'pp';
        foreach ($profile['kpk'] as $id) $types[$id] = 'kpk';
    }
    return $types;
}

/** Один запрос на весь справочник. Снятые программы не заменяем случайными курсами. */
function professionCourses(PDO $db, array $types, string $variant, int $discount): array
{
    if (!$types) return [];
    $marks = implode(',', array_fill(0, count($types), '?'));
    $query = $db->prepare("SELECT id, title, slug, hours, price, program_type
        FROM courses WHERE is_active = 1 AND id IN ($marks)");
    $query->execute(array_keys($types));
    $result = [];
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $id = (int)$row['id'];
        if ($row['program_type'] !== $types[$id]) continue;
        if (trim((string)$row['title']) === '' || (int)$row['hours'] <= 0 || !is_numeric($row['price']) || $row['price'] < 0) continue;
        $url = getCourseUrl($row['slug'], $id);
        if (!$url) continue;
        $price = CoursePriceAB::getAdjustedPrice((float)$row['price'], $variant, $row['program_type']);
        $row['amount'] = $discount > 0 ? coursePriceWithSubscription($price, $discount) : $price;
        $row['url'] = $url;
        $row['title'] = preg_replace('/\s*\R+\s*/u', ' · ', trim($row['title']));
        $result[$id] = $row;
    }
    return $result;
}
