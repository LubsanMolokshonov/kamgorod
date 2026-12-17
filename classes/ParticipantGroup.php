<?php
/**
 * ParticipantGroup
 * Метаданные групповой заявки (групповые дипломы конкурсов/олимпиад).
 *
 * Хранит зафиксированный размер группы и % объёмной скидки на момент создания,
 * чтобы тариф не «плыл» при частичном удалении/оплате позиций корзины.
 *
 * Связь: participant_groups.id == registrations.group_batch_id
 *                              == olympiad_registrations.group_batch_id
 */

class ParticipantGroup {
    private $db;

    public function __construct($pdo) {
        $this->db = new Database($pdo);
    }

    /**
     * Сгенерировать UUID v4 без внешних зависимостей.
     */
    public static function generateBatchId(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // версия 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // вариант
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Создать запись группы.
     * @param array $data id, user_id, product_type, product_id, size, discount_percent
     * @return string batch_id
     */
    public function create(array $data): string {
        $this->db->insert('participant_groups', [
            'id'               => $data['id'],
            'user_id'          => $data['user_id'],
            'product_type'     => $data['product_type'],
            'product_id'       => $data['product_id'],
            'size'             => $data['size'],
            'discount_percent' => $data['discount_percent'] ?? 0,
        ]);
        return $data['id'];
    }

    /**
     * Получить группу по batch_id.
     */
    public function getByBatchId(string $batchId): ?array {
        $row = $this->db->queryOne(
            "SELECT * FROM participant_groups WHERE id = ?",
            [$batchId]
        );
        return $row ?: null;
    }

    /**
     * Процент объёмной скидки группы (0, если группы нет).
     */
    public function getDiscountPercent(string $batchId): int {
        $row = $this->getByBatchId($batchId);
        return $row ? (int)$row['discount_percent'] : 0;
    }

    /** Две группы одинакового размера могут оформляться в соседних вкладках. */
    public function findRecentDuplicate(int $userId, string $productType, int $productId, array $participants,
                                        array $data, ?array $guestBatches): ?array {
        if ($guestBatches === []) return null;
        $competition = $productType === 'competition';
        $table = $competition ? 'registrations' : 'olympiad_registrations';
        $product = $competition ? 'competition_id' : 'olympiad_id';
        $organization = $competition ? 'participant_organization' : 'organization';
        $city = $competition ? 'participant_city' : 'city';
        $work = $competition ? 'r.work_title' : 'NULL';
        $nomination = $competition ? 'AND r.nomination = ?' : '';
        $since = $this->db->getPDO()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "datetime('now', '-30 minutes')" : 'NOW() - INTERVAL 30 MINUTE';
        $params = [$userId, $productType, $productId, count($participants), $data['supervisor_name'],
            $data['organization'], $data['city'] ?? '', $data['participation_date'], (int)$data['template_id'],
            ($data['competition_type'] ?? '') ?: ($competition ? '' : 'всероссийская')];
        if ($competition) $params[] = $data['nomination'];
        $allowed = '';
        if ($guestBatches !== null) {
            $allowed = 'AND g.id IN (' . implode(',', array_fill(0, count($guestBatches), '?')) . ')';
            array_push($params, ...$guestBatches);
        }
        $rows = $this->db->query(
            "SELECT g.id, g.size, g.discount_percent, r.participant_name, r.placement, $work AS work_title
             FROM participant_groups g JOIN $table r
               ON r.group_batch_id = g.id AND r.user_id = g.user_id AND r.$product = g.product_id
             WHERE g.user_id = ? AND g.product_type = ? AND g.product_id = ? AND g.size = ?
               AND g.created_at >= $since AND r.supervisor_name = ? AND r.$organization = ?
               AND COALESCE(r.$city, '') = ? AND r.participation_date = ? AND r.diploma_template_id = ?
               AND COALESCE(r.competition_type, '') = ? $nomination $allowed
             ORDER BY g.created_at DESC, g.id, r.id",
            $params
        );
        $expected = array_map(static fn(array $p): array =>
            [$p['fio'], $p['placement'], $competition ? $p['work_title'] : null], $participants);
        $lists = [];
        foreach ($rows as $row) {
            $lists[$row['id']][] = [$row['participant_name'], (string)$row['placement'], $row['work_title']];
            if ($lists[$row['id']] === $expected) {
                return ['id' => $row['id'], 'size' => $row['size'], 'discount_percent' => $row['discount_percent']];
            }
        }
        return null;
    }
}
