<?php
declare(strict_types=1);

require_once __DIR__ . '/NewsCover.php';

/** Публичные выборки и ручное исправление новостей. Время в MySQL — UTC. */
final class News
{
    public const CATEGORIES = [
        'school' => 'Школьное образование',
        'preschool' => 'Дошкольное образование',
        'standards' => 'ФГОС и законодательство',
        'exams' => 'ЕГЭ и ОГЭ',
        'teachers' => 'Зарплаты, льготы и аттестация',
        'vocational' => 'СПО и дополнительное образование',
        'opportunities' => 'Конкурсы и возможности',
        'inclusion' => 'Инклюзивное образование',
    ];

    public function __construct(private PDO $db, private ?string $coverRoot = null) {}

    public static function url(array $row): string
    {
        return '/novosti/' . $row['slug'] . '/';
    }

    public static function date(string $time): DateTimeImmutable
    {
        return (new DateTimeImmutable($time, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Moscow'));
    }

    public static function paragraphs(array $row): array
    {
        return preg_split('~\R+~u', trim($row['body']), -1, PREG_SPLIT_NO_EMPTY);
    }

    private function publicRows(string $fields, ?string $category, string $suffix = '', array $params = []): PDOStatement
    {
        $filter = "status='published' AND published_at<=?";
        $args = [gmdate('Y-m-d H:i:s')];
        if ($category !== null) {
            $filter .= ' AND category=?';
            $args[] = $category;
        }
        $query = $this->db->prepare("SELECT $fields FROM news_articles WHERE $filter $suffix");
        $query->execute(array_merge($args, $params));
        return $query;
    }

    public function published(int $limit = 20, int $offset = 0, ?string $category = null): array
    {
        $limit = max(0, $limit);
        $offset = max(0, $offset);
        return $this->publicRows('*', $category, "ORDER BY published_at DESC,id DESC LIMIT $limit OFFSET $offset")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countPublished(?string $category = null): int
    {
        return (int)$this->publicRows('COUNT(*)', $category)->fetchColumn();
    }

    public function bySlug(string $slug): ?array
    {
        return $this->publicRows('*', null, 'AND slug=?', [$slug])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function enabled(): bool
    {
        return (bool)$this->db->query('SELECT enabled FROM news_settings WHERE id=1')->fetchColumn();
    }

    public function setEnabled(bool $enabled): void
    {
        $this->db->prepare('UPDATE news_settings SET enabled=? WHERE id=1')->execute([(int)$enabled]);
    }

    public static function validate(string $category, string $title, string $lead, string $body): void
    {
        if (!isset(self::CATEGORIES[$category])) {
            throw new InvalidArgumentException('Выберите рубрику новости.');
        }
        foreach ([[$title,15,120,'Заголовок'],[$lead,40,550,'Лид'],[$body,100,8000,'Текст']] as [$text,$min,$max,$label]) {
            if (mb_strlen(trim($text)) < $min || mb_strlen($text) > $max) {
                throw new InvalidArgumentException("$label должен содержать от $min до $max символов.");
            }
            if (!preg_match('/[а-яё]/u', $text) || preg_match('~[<>\x00-\x08\x0B\x0C\x0E-\x1F]|https?://|www\.|\*\*~iu', $text)) {
                throw new InvalidArgumentException("$label должен быть обычным русским текстом без разметки и ссылок.");
            }
        }
        if (preg_match('/\R|\.\s*$/u', $title) || preg_match('/\R/u', $lead)) {
            throw new InvalidArgumentException('Уберите переносы в заголовке и лиде, а также точку в конце заголовка.');
        }
    }

    public function edit(int $id, string $category, string $title, string $lead, string $body): void
    {
        [$title,$lead,$body] = array_map('trim', [$title,$lead,$body]);
        self::validate($category, $title, $lead, $body);
        $stmt = $this->db->prepare("SELECT * FROM news_articles WHERE id=? AND status='published'");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('Новость уже снята с публикации или не найдена.');
        }
        if ([$category,$title,$lead,$body] === [$row['category'],$row['title'],$row['lead'],$row['body']]) {
            return;
        }
        $cover = NewsCover::make($category, $title, $row['published_at'], $this->coverRoot);
        $this->db->prepare("UPDATE news_articles SET category=?,title=?,`lead`=?,body=?,cover_url=?,modified_at=?
            WHERE id=? AND status='published'")->execute([$category,$title,$lead,$body,$cover,gmdate('Y-m-d H:i:s'),$id]);
    }

    public function withdraw(int $id): void
    {
        $this->db->prepare("UPDATE news_articles SET status='withdrawn',modified_at=? WHERE id=? AND status='published'")
            ->execute([gmdate('Y-m-d H:i:s'),$id]);
    }
}
