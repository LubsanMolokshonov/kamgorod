<?php
/** Разметка каталога по карточкам, показанным на текущей странице. */
function buildCollectionJsonLd(
    string $canonicalUrl,
    string $name,
    string $description,
    array $items,
    callable $urlForItem,
    int $offset,
    int $total
): array {
    $elements = [];
    foreach (array_values($items) as $index => $item) {
        $path = $urlForItem($item);
        if ($path === null || $path === '') continue;
        $elements[] = [
            '@type' => 'ListItem',
            'position' => $offset + $index + 1,
            'url' => rtrim(SITE_URL, '/') . $path,
            'name' => $item['title'],
        ];
    }
    return [
        '@context' => 'https://schema.org',
        '@type' => 'CollectionPage',
        '@id' => $canonicalUrl . '#collection',
        'url' => $canonicalUrl,
        'name' => $name,
        'description' => $description,
        'mainEntity' => [
            '@type' => 'ItemList',
            '@id' => $canonicalUrl . '#items',
            'numberOfItems' => $total,
            'itemListElement' => $elements,
        ],
    ];
}
