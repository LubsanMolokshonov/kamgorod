<?php
/**
 * Хелперы для подключения статики.
 */

if (!function_exists('assetUrl')) {
    /** Одни и те же пути использует сборка и публичные шаблоны. */
    function minifiedAssetPaths(): array
    {
        return [
            '/assets/css/seo-accessibility.css' => '/assets/css/seo-accessibility.min.css',
            '/assets/css/ai-consultant.css' => '/assets/css/ai-consultant.min.css',
            '/assets/css/news.css' => '/assets/css/news.min.css',
            '/assets/js/visit-tracker.js' => '/assets/js/visit-tracker.min.js',
            '/assets/js/ecommerce-replay.js' => '/assets/js/ecommerce-replay.min.js',
            '/assets/js/redesign.js' => '/assets/js/redesign.min.js',
            '/assets/js/main.js' => '/assets/js/main.min.js',
            '/assets/js/search.js' => '/assets/js/search.min.js',
            '/assets/js/ai-consultant.js' => '/assets/js/ai-consultant.min.js',
        ];
    }

    /**
     * Выбирает свежую сборку и версионирует фактически подключённый файл.
     * Внешние URL и ссылки с параметрами оставляет без изменений.
     */
    function assetUrl(string $url): string
    {
        if (strpos($url, '?') !== false || preg_match('#^(https?:)?//#', $url)) {
            return $url;
        }
        $root = dirname(__DIR__);
        if (!is_file($root . $url)) {
            return $url;
        }

        $mtime = filemtime($root . $url);
        $min = minifiedAssetPaths()[$url] ?? null;
        if ($min !== null && is_file($root . $min) && filesize($root . $min) > 0) {
            $minTime = filemtime($root . $min);
            if ($minTime >= $mtime) {
                return $min . '?v=' . $minTime;
            }
        }
        return $url . '?v=' . $mtime;
    }
}
