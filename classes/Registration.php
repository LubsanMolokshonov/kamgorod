<?php
/**
 * Registration Class
 * Handles user registrations, cart logic, and promotion calculation
 */

class Registration {
    private $db;

    public function __construct($pdo) {
        $this->db = new Database($pdo);
    }

    /**
     * Create a new registration
     * Returns registration ID
     */
    public function create($data) {
        $insertData = [
            'user_id' => $data['user_id'],
            'group_batch_id' => $data['group_batch_id'] ?? null,
            'participant_name' => $data['participant_name'] ?? '',
            'participant_organization' => $data['organization'] ?? null,
            'participant_city' => $data['city'] ?? null,
            'supervisor_city' => $data['supervisor_city'] ?? null,
            'phone' => $data['phone'] ?? null,
            'competition_id' => $data['competition_id'],
            'nomination' => $data['nomination'],
            'work_title' => $data['work_title'] ?? null,
            'competition_type' => $data['competition_type'] ?? null,
            'placement' => $data['placement'] ?? null,
            'participation_date' => $data['participation_date'] ?? null,
            'diploma_template_id' => $data['diploma_template_id'] ?? null,
            'has_supervisor' => $data['has_supervisor'] ?? 0,
            'supervisor_name' => $data['supervisor_name'] ?? null,
            'supervisor_email' => $data['supervisor_email'] ?? null,
            'supervisor_organization' => $data['supervisor_organization'] ?? null,
            'status' => 'pending',
            'utm_source' => $data['utm_source'] ?? null,
            'utm_medium' => $data['utm_medium'] ?? null,
            'utm_campaign' => $data['utm_campaign'] ?? null,
            'utm_content' => $data['utm_content'] ?? null,
            'utm_term' => $data['utm_term'] ?? null,
        ];

        return $this->db->insert('registrations', $insertData);
    }

    /**
     * Единый расчёт для корзины и напоминаний. Псевдонимы r и c обозначают
     * заявку и конкурс. До миграции 210 у всех заявок действует цена каталога.
     */
    public static function competitionPriceSql(PDO $pdo): string {
        static $ready;
        $ready ??= new WeakMap();
        if (!isset($ready[$pdo])) {
            $check = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'competition_registration_prices'"
                : "SELECT 1 FROM information_schema.tables
                   WHERE table_schema = DATABASE() AND table_name = 'competition_registration_prices'";
            if (!$pdo->query($check)->fetchColumn()) {
                return 'c.price';
            }
            $ready[$pdo] = true;
        }

        return 'COALESCE((SELECT p.price FROM competition_registration_prices p
                          WHERE p.registration_id = r.id AND p.competition_id = c.id), c.price)';
    }

    /**
     * Get registration by ID
     */
    public function getById($id) {
        $price = self::competitionPriceSql($this->db->getPDO());
        return $this->db->queryOne(
            "SELECT r.*, c.title as competition_title, {$price} as competition_price, c.category
             FROM registrations r
             JOIN competitions c ON r.competition_id = c.id
             WHERE r.id = ?",
            [$id]
        );
    }

    /**
     * Get user's registrations
     */
    public function getUserRegistrations($userId, $status = null) {
        $price = self::competitionPriceSql($this->db->getPDO());
        if ($status) {
            return $this->db->query(
                "SELECT r.*, c.title as competition_title, {$price} as competition_price
                 FROM registrations r
                 JOIN competitions c ON r.competition_id = c.id
                 WHERE r.user_id = ? AND r.status = ?
                 ORDER BY r.created_at DESC",
                [$userId, $status]
            );
        } else {
            return $this->db->query(
                "SELECT r.*, c.title as competition_title, {$price} as competition_price
                 FROM registrations r
                 JOIN competitions c ON r.competition_id = c.id
                 WHERE r.user_id = ?
                 ORDER BY r.created_at DESC",
                [$userId]
            );
        }
    }

    /**
     * Update registration
     */
    public function update($id, $data) {
        $updateData = [];
        $allowedFields = [
            'nomination', 'work_title', 'competition_type', 'placement',
            'participation_date', 'diploma_template_id', 'has_supervisor',
            'supervisor_name', 'supervisor_email', 'supervisor_organization', 'status'
        ];

        foreach ($allowedFields as $field) {
            if (isset($data[$field])) {
                $updateData[$field] = $data[$field];
            }
        }

        if (empty($updateData)) {
            return 0;
        }

        return $this->db->update('registrations', $updateData, 'id = ?', [$id]);
    }

    /**
     * Calculate cart total with promotion (2+1 free)
     */
    public function calculateCartTotal($registrationIds) {
        if (empty($registrationIds)) {
            return [
                'items' => [],
                'subtotal' => 0,
                'discount' => 0,
                'total' => 0,
                'promotion_applied' => false
            ];
        }

        $items = [];
        $subtotal = 0;

        // Get all registration details
        foreach ($registrationIds as $regId) {
            $registration = $this->getById($regId);

            if (!$registration) {
                continue;
            }

            $items[] = [
                'registration_id' => $regId,
                'competition_name' => $registration['competition_title'],
                'nomination' => $registration['nomination'],
                'price' => (float)$registration['competition_price'],
                'is_free' => false
            ];

            $subtotal += (float)$registration['competition_price'];
        }

        // Apply 2+1 promotion
        $discount = 0;
        $itemCount = count($items);

        if ($itemCount >= 3) {
            // Sort by price descending to make cheapest items free
            usort($items, function($a, $b) {
                return $b['price'] <=> $a['price'];
            });

            // Calculate free items (every 3rd item)
            $freeItemCount = floor($itemCount / 3);

            for ($i = 0; $i < $freeItemCount; $i++) {
                $freeIndex = ($i + 1) * 3 - 1; // Indices: 2, 5, 8, ...
                if (isset($items[$freeIndex])) {
                    $items[$freeIndex]['is_free'] = true;
                    $discount += $items[$freeIndex]['price'];
                }
            }
        }

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'total' => $subtotal - $discount,
            'promotion_applied' => $discount > 0
        ];
    }

    /**
     * Get competition details for a registration
     */
    public function getCompetition($competitionId) {
        return $this->db->queryOne(
            "SELECT * FROM competitions WHERE id = ?",
            [$competitionId]
        );
    }

    /**
     * Delete registration
     */
    public function delete($id) {
        return $this->db->delete('registrations', 'id = ?', [$id]);
    }

    /**
     * Get all registrations (admin)
     */
    public function getAll($limit = 100, $offset = 0) {
        return $this->db->query(
            "SELECT r.*, u.email, u.full_name, c.title as competition_title
             FROM registrations r
             JOIN users u ON r.user_id = u.id
             JOIN competitions c ON r.competition_id = c.id
             ORDER BY r.created_at DESC
             LIMIT ? OFFSET ?",
            [$limit, $offset]
        );
    }

    /**
     * Count registrations
     */
    public function count($status = null) {
        if ($status) {
            $result = $this->db->queryOne(
                "SELECT COUNT(*) as total FROM registrations WHERE status = ?",
                [$status]
            );
        } else {
            $result = $this->db->queryOne("SELECT COUNT(*) as total FROM registrations");
        }

        return $result['total'] ?? 0;
    }
}
