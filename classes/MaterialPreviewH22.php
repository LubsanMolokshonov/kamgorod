<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/** Условия работы бесплатного предпросмотра и возврата к готовому материалу. */
final class MaterialPreviewH22
{
    public const PAUSED = 'preview_service_paused';
    public const UNAVAILABLE = 'Сервис подготовки материалов временно недоступен. Попробуйте позже.';
    public const GRACE = 2 * 3600;
    private const MAX_AGE = 86400 + self::GRACE;

    private Database $db;

    public function __construct(PDO $pdo)
    {
        $this->db = new Database($pdo);
    }

    /** Тело ответа провайдера может содержать ввод пользователя. Сохраняем только категорию. */
    public static function failure(Throwable $error): string
    {
        if (preg_match('/^OpenRouter HTTP (\d{3})\b/i', $error->getMessage(), $match)) {
            return 'OpenRouter HTTP ' . $match[1];
        }
        if ($error->getMessage() === self::PAUSED) {
            return self::PAUSED;
        }
        return $error instanceof OpenRouterAIServiceException ? 'OpenRouter unavailable' : 'generation_failed';
    }

    /** Пауза после отказа в доступе или лимита. Локальные отказы её не продлевают. */
    public function paused(): bool
    {
        return (bool)$this->db->queryOne(
            "SELECT id FROM material_generations
              WHERE mode = 'preview' AND status = 'failed' AND finished_at > FROM_UNIXTIME(?)
                AND (error_message LIKE 'OpenRouter HTTP 401%' OR error_message LIKE 'OpenRouter HTTP 402%'
                  OR error_message LIKE 'OpenRouter HTTP 403%' OR error_message LIKE 'OpenRouter HTTP 429%')
              LIMIT 1",
            [time() - 900]
        );
    }

    public static function publicFailure(string $error, bool $isPreview): array
    {
        $unavailable = $error === self::PAUSED || preg_match('/openrouter|timeout|cURL:|ИИ вернул|пуст/iu', $error);
        $message = $unavailable ? self::UNAVAILABLE : 'Не удалось подготовить материал. Попробуйте позже.';
        return [
            'code' => $unavailable ? 'ai_error' : 'failed',
            'error' => $message . ($isPreview ? ' За предпросмотр токены не списываются.' : ''),
        ];
    }

    /** Проверяем и то, что видно на странице, и данные для формирования файла при скачивании. */
    public static function sample(array $material): ?string
    {
        $data = json_decode((string)($material['ai_output_json'] ?? ''), true);
        if (!is_array($data) || !$data || trim((string)($material['slug'] ?? '')) === '') {
            return null;
        }
        $text = strip_tags(str_replace('<', ' <', (string)($material['content'] ?? '')));
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '' || $text === trim((string)($material['title'] ?? ''))) {
            return null;
        }
        return mb_strlen($text) > 220 ? mb_substr($text, 0, 220) . '…' : $text;
    }

    /** После сбоя ждём нового успешного результата, в том числе для остальных рекламных треков. */
    public function promotionReady(): bool
    {
        $row = $this->db->queryOne(
            "SELECT g.status, g.finished_at, g.error_message, m.status AS publication, m.is_generated,
                    m.title, m.slug, m.ai_output_json, m.content
               FROM material_generations g LEFT JOIN materials m ON m.id = g.output_material_id
              WHERE g.id = (
                  SELECT id FROM material_generations
                   WHERE mode = 'preview' AND status IN ('done','failed')
                     AND created_at >= FROM_UNIXTIME(?) AND finished_at IS NOT NULL
                   ORDER BY finished_at DESC, id DESC LIMIT 1)
                AND g.finished_at BETWEEN g.created_at AND NOW()",
            [time() - self::MAX_AGE]
        );
        return $row && $row['status'] === 'done' && empty($row['error_message'])
            && $row['publication'] === 'published' && (int)$row['is_generated'] === 1
            && self::sample($row) !== null && !$this->paused();
    }

    /** Последняя попытка, без поиска предыдущего удачного материала при сбое новой. */
    public function readyForUser(int $userId, ?int $materialId = null): ?array
    {
        $row = $this->db->queryOne(
            "SELECT UNIX_TIMESTAMP(g.finished_at) AS finished_ts, m.id, m.slug, m.title, m.content,
                    m.ai_output_json, m.unlock_token_cost
               FROM material_generations g
               JOIN materials m ON m.id = g.output_material_id AND m.user_id = g.user_id
              WHERE g.user_id = ? AND g.id = (
                    SELECT MAX(id) FROM material_generations WHERE user_id = ? AND mode = 'preview')
                AND g.mode = 'preview' AND g.status = 'done' AND COALESCE(g.error_message, '') = ''
                AND g.created_at >= FROM_UNIXTIME(?) AND g.finished_at BETWEEN g.created_at AND NOW()
                AND m.status = 'published' AND m.is_generated = 1 AND m.is_unlocked = 0
                AND m.unlock_token_cost > 0
                AND NOT EXISTS (
                    SELECT 1 FROM material_generations outage
                     WHERE outage.mode = 'preview' AND outage.status = 'failed'
                       AND outage.finished_at > g.finished_at AND outage.error_message LIKE 'OpenRouter%')
                AND NOT EXISTS (
                    SELECT 1 FROM token_transactions t WHERE t.user_id = g.user_id
                       AND ((t.reason = 'download' AND t.material_id = m.id)
                         OR (t.reason = 'purchase' AND t.created_at >= g.finished_at)))
              LIMIT 1",
            [$userId, $userId, time() - self::MAX_AGE]
        );
        if (!$row || ($materialId !== null && (int)$row['id'] !== $materialId)) {
            return null;
        }
        $sample = self::sample($row);
        if ($sample === null) {
            return null;
        }
        return [
            'id' => (int)$row['id'], 'slug' => $row['slug'], 'finished_at' => date('Y-m-d H:i:s', (int)$row['finished_ts']),
            'sample' => $sample, 'cost' => (int)$row['unlock_token_cost'],
        ];
    }

    private static function enabled(): bool
    {
        if (!class_exists('EmailGrowthExperiment', false) && is_file(__DIR__ . '/EmailGrowthExperiment.php')) {
            require_once __DIR__ . '/EmailGrowthExperiment.php';
        }
        return class_exists('EmailGrowthExperiment', false) && EmailGrowthExperiment::enabled(22);
    }

    /** Только после проверок получателя и лимитов, непосредственно перед сборкой письма. */
    public static function variant(PDO $pdo, int $userId, int $materialId): ?string
    {
        try {
            if (self::enabled()) {
                return EmailGrowthExperiment::assigned($pdo, 22, $userId)
                    ?? EmailGrowthExperiment::variant($pdo, 22, $userId, $materialId);
            }
        } catch (Throwable $e) {
            error_log('H22: не удалось определить группу');
        }
        return null;
    }

    public static function event(PDO $pdo, int $userId, string $event, int $entityId): void
    {
        try {
            if (self::enabled() && EmailGrowthExperiment::assigned($pdo, 22, $userId) !== null) {
                EmailGrowthExperiment::event($pdo, 22, $userId, $event, $entityId);
            }
        } catch (Throwable $e) {
            // Сбой аналитики не повод повторить отправку или отменить начисление.
            error_log('H22: не удалось сохранить событие');
        }
    }
}
