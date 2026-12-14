<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Publication.php';

define('PUBLICATION_TAG_AUDIENCE_MAP', ['primary-school' => ['type' => [2], 'group' => 'Начальная школа']]);
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec(<<<'SQL'
CREATE TABLE publications (
    id INTEGER PRIMARY KEY, slug TEXT, title TEXT, source TEXT, status TEXT, redirect_to_slug TEXT,
    views_count INTEGER, user_id INTEGER, publication_type_id INTEGER
);
CREATE TABLE publication_types (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, full_name TEXT);
CREATE TABLE publication_tags (id INTEGER PRIMARY KEY, slug TEXT, tag_type TEXT, display_order INTEGER);
CREATE TABLE publication_tag_relations (publication_id INTEGER, tag_id INTEGER);
CREATE TABLE courses (
    id INTEGER PRIMARY KEY, slug TEXT, title TEXT, course_group TEXT, hours INTEGER,
    price INTEGER, program_type TEXT, is_active INTEGER, display_order INTEGER, created_at TEXT
);
INSERT INTO publications VALUES
    (1, 'main', 'Основная статья', 'blog', 'published', NULL, 1, 1, 1),
    (2, 'editorial', 'Статья той же ступени', 'blog', 'published', NULL, 2, 1, 1),
    (3, 'teacher-work', 'Работа педагога', 'upload', 'published', NULL, 300, 1, 1),
    (4, 'generic', 'Другая методическая статья', 'blog', 'published', NULL, 400, 1, 1),
    (5, 'planned', 'Будущая статья', 'blog', 'draft', NULL, 500, 1, 1),
    (6, 'merged', 'Перенесённая статья', 'blog', 'published', 'editorial', 600, 1, 1);
INSERT INTO publication_tags VALUES (1, 'primary-school', 'direction', 0), (2, 'methodology', 'direction', 1);
INSERT INTO publication_tag_relations VALUES (1, 1), (1, 2), (2, 1), (3, 1), (4, 2), (5, 1), (6, 1);
INSERT INTO courses VALUES (1, 'unrelated', 'Действующий курс по другой теме', '', 36, 1, 'kpk', 1, 0, '2026-01-01');
SQL);

$publications = new Publication($pdo);
function expectSlugs(array $rows, array $expected): void
{
    $slugs = array_column($rows, 'slug');
    if ($slugs !== $expected) {
        throw new RuntimeException(sprintf('Ожидались адреса %s, получены %s', json_encode($expected), json_encode($slugs)));
    }
}

expectSlugs($publications->getRelated(1, 4, 'blog'), ['editorial']);
expectSlugs($publications->getRelated(4, 4, 'blog'), []);
expectSlugs($publications->getPublishedBlogBySlugs(['generic', 'planned', 'editorial', 'merged', 'teacher-work']), ['generic', 'editorial']);
expectSlugs($publications->getRecommendedCourses(4, 3, allowPopularFallback: false), []);
expectSlugs($publications->getRecommendedCourses(4, 3), ['unrelated']);

echo "OK: тематические редакционные связи, исключение черновиков и сохранение прежнего добора для публикаций пользователей.\n";
