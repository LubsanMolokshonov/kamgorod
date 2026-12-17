<?php
declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ParticipantGroup.php';
require_once __DIR__ . '/../includes/session.php';

/** Одна заявка организатора в обычной корзине. Выбор группы не меняет содержимое корзины. */
final class EmailGrowthH20
{
    private static function enabled(): bool
    {
        $api = __DIR__ . '/EmailGrowthExperiment.php';
        if (!is_file($api)) return false;
        require_once $api;
        return EmailGrowthExperiment::enabled(20);
    }

    /** Первые id в двух таблицах могут совпадать. UUID не приводим к int. */
    private static function entityId(string $type, int $firstId): int
    {
        return 2 * $firstId + (int)($type === 'olympiad');
    }

    /** Только после фиксации группы и выдачи прав. Повтор формы не назначает вариант. */
    public static function redirect(PDO $db, int $owner, string $type, string $batch, ?int $firstId): string
    {
        $cart = '/pages/cart.php';
        if (!self::enabled()) return $cart;
        if ($firstId === null) {
            $variant = EmailGrowthExperiment::assigned($db, 20, $owner);
        } else {
            $entity = self::entityId($type, $firstId);
            $variant = EmailGrowthExperiment::variant($db, 20, $owner, $entity);
            if ($variant !== null) EmailGrowthExperiment::event($db, 20, $owner, 'submitted', $entity);
        }
        return $variant === 'B' ? '/korzina/?h20_group=' . rawurlencode($batch) : $cart;
    }

    public static function validBatch(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $value) === 1;
    }

    /** Одна проверка для страницы и POST оплаты. accountId приходит из verifiedAccountId(). */
    public static function scope(PDO $db, ?int $accountId, mixed $batch, array $documents, array $openOrders): array
    {
        $denied = 'Заявка недоступна. Откройте её в браузере оформления или войдите в кабинет организатора.';
        if (!self::validBatch($batch) || !self::enabled()
            || ($accountId === null && ($_SESSION['guest_group_batches'][$batch] ?? false) !== true)) {
            throw new DomainException($denied);
        }
        $group = (new ParticipantGroup($db))->getByBatchId($batch);
        $owner = (int)($group['user_id'] ?? 0);
        if (!$owner || ($accountId !== null && $owner !== $accountId)
            || !in_array($group['product_type'], ['competition', 'olympiad'], true)
            || EmailGrowthExperiment::assigned($db, 20, $owner) !== 'B') {
            throw new DomainException($denied);
        }

        $competition = $group['product_type'] === 'competition';
        $type = $competition ? 'registration' : 'olympiad_registration';
        $cartType = $competition ? 'registration' : 'olympiad_reg';
        $table = CART_PAID_STATUSES[$cartType]['table'];
        $catalog = $competition ? 'competitions' : 'olympiads';
        $product = $competition ? 'competition_id' : 'olympiad_id';
        $fields = $competition ? 'r.participant_organization AS organization, r.nomination' : 'r.organization';
        $stmt = $db->prepare(
            "SELECT r.id, r.status, r.participant_name, r.placement, r.supervisor_name, r.participation_date,
                    r.diploma_template_id, $fields, p.title
             FROM $table r JOIN $catalog p ON p.id = r.$product
             WHERE r.group_batch_id = ? AND r.user_id = ? AND r.$product = ? ORDER BY r.id"
        );
        $stmt->execute([$batch, $owner, $group['product_id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows || count($rows) !== (int)$group['size']) throw new DomainException($denied);

        $required = ['participant_name' => 'ФИО участника', 'placement' => 'место',
            'supervisor_name' => 'ФИО руководителя', 'organization' => 'учреждение',
            'participation_date' => 'дата участия', 'diploma_template_id' => 'шаблон диплома'];
        if ($competition) $required['nomination'] = 'номинация';
        $pending = $missing = [];
        foreach ($rows as $i => $row) {
            $id = (int)$row['id'];
            if ($accountId === null && !guestOwnsCartItem($cartType, $id, $owner)) throw new DomainException($denied);
            if (in_array($row['status'], CART_PAID_STATUSES[$cartType]['statuses'], true)) continue;
            if ($row['status'] !== 'pending') throw new DomainException($denied);
            $pending[$id] = true;
            foreach ($required as $field => $label) {
                if (trim((string)$row[$field]) === '' || ($field === 'diploma_template_id' && (int)$row[$field] <= 0)) {
                    $missing[$label][] = $i + 1;
                }
            }
        }

        $summary = [
            'batch' => $batch, 'owner' => $owner, 'entity' => self::entityId($group['product_type'], (int)$rows[0]['id']),
            'title' => $rows[0]['title'], 'size' => count($rows), 'paid' => count($rows) - count($pending),
            'missing' => $missing, 'documents' => [], 'orders' => [], 'restore' => [], 'type' => $type,
        ];
        if (!$pending || $missing) return $summary;

        $selected = [];
        foreach ($documents as $doc) {
            $raw = $doc['raw_data'];
            if ($doc['type'] === $type && isset($pending[$doc['id']]) && ($raw['group_batch_id'] ?? null) === $batch
                && (int)$raw['user_id'] === $owner && (int)$raw[$product] === (int)$group['product_id']) {
                $selected[(int)$doc['id']] = $doc;
            }
        }
        // Резерв нельзя спрятать фильтром. Смешанный заказ продолжают только из полной корзины.
        foreach ($openOrders as $order) {
            $ids = array_map('intval', array_column($order['items'], $type . '_id'));
            if (!array_intersect($ids, array_keys($pending))) continue;
            sort($ids, SORT_NUMERIC);
            if ($summary['orders'] || (int)$order['user_id'] !== $owner || $ids !== array_keys($pending)
                || count($ids) !== count($order['items'])) {
                $summary['orders'] = [];
                return $summary;
            }
            $summary['orders'][] = $order;
        }
        if (count($selected) === count($pending)) {
            $summary['documents'] = array_values($selected);
        } elseif (!$summary['orders']) {
            // Например, гость открыл ссылку после входа на другом устройстве.
            $summary['restore'] = array_keys(array_diff_key($pending, $selected));
        }
        return $summary;
    }

    /** Только по явному действию после повторной проверки прав и состава на POST. */
    public static function restore(array $summary, mixed $csrf): void
    {
        if (!is_string($csrf) || !validateCSRFToken($csrf)) {
            throw new DomainException('Сессия истекла. Откройте ссылку на заявку ещё раз.');
        }
        foreach ($summary['restore'] as $id) {
            if ($summary['type'] === 'registration') {
                addToCart($id);
            } else {
                addOlympiadRegistrationToCart($id);
            }
        }
    }
}
