<?php
declare(strict_types=1);

require_once __DIR__ . '/EmailCampaignDiscount.php';
require_once __DIR__ . '/PricingMode.php';
require_once __DIR__ . '/SubscriptionService.php';
require_once __DIR__ . '/../includes/group-pricing.php';

/** Условия третьего письма конкурса. Скидка хранится на аккаунте, а не на заявке. */
final class EmailGrowthH23
{
    // Одинаковая нейтральная тема из миграции 129, в том числе при отказе выдачи.
    private const SUBJECT = '{user_name}, ваша заявка на конкурс ещё активна';
    private const CAMPAIGN = 'comp_journey_winback';

    /** @return array{grant:bool, single:bool, variant:?string} */
    public static function decide(PDO $pdo, array $email, float $rate, int $hours): array
    {
        $userId = (int)$email['user_id'];
        $id = (int)$email['registration_id'];
        $decision = ['grant' => false, 'single' => false, 'variant' => null];
        if ($userId <= 0 || $id <= 0 || !empty($email['dry_run']) || ($email['status'] ?? '') !== 'pending'
            || ($email['touchpoint_code'] ?? '') !== 'touch_3d'
            || (defined('EMAIL_SENDING_ENABLED') && !EMAIL_SENDING_ENABLED)) {
            return $decision;
        }

        try {
            require_once __DIR__ . '/EmailGrowthExperiment.php';
            if (EmailGrowthExperiment::live()) {
                // Третье письмо не создаёт и не изменяет скидку, в том числе при отказе аналитики.
                $decision['variant'] = 'B';
                $decision['single'] = self::singleWork($pdo, $email);
                EmailGrowthExperiment::variant($pdo, 23, $userId, $id);
                return $decision;
            }
            // Общее исправление: upsert не снимает отметку использования и может ухудшить старые условия.
            $stmt = $pdo->prepare(
                'SELECT rate, expires_at, used_in_order_id, expires_at > NOW() AS active
                   FROM email_campaign_discounts WHERE user_id = ? AND campaign_code = ?'
            );
            $stmt->execute([$userId, self::CAMPAIGN]);
            $old = $stmt->fetch(PDO::FETCH_ASSOC);
            $better = $old && $old['active']
                && ((float)$old['rate'] > $rate || strtotime($old['expires_at']) > time() + $hours * 3600);
            $decision['grant'] = !$old || (!$better && $old['used_in_order_id'] === null);

            if (!EmailGrowthExperiment::enabled(23)) {
                return $decision;
            }

            // При повторе состав корзины мог измениться. В B выдача всё равно запрещена.
            $decision['variant'] = EmailGrowthExperiment::assigned($pdo, 23, $userId);
            $decision['grant'] = $decision['grant'] && $decision['variant'] !== 'B';
            // Не набирать из просроченной очереди, если 72 часа уже пересекутся с седьмым днём.
            if ($decision['variant'] === null && (!$decision['grant'] || (int)$email['attempts'] !== 0
                || strtotime($email['scheduled_at']) <= time() - 86400 || EmailCampaignDiscount::getActive($pdo, $userId))) {
                return $decision;
            }
            $decision['single'] = EmailCampaignDiscount::calculate((float)$email['competition_price'], $rate)['amount'] > 0
                && self::singleWork($pdo, $email) && self::applicable($pdo, $email);
            if ($decision['single'] && $decision['variant'] === null) {
                $decision['variant'] = EmailGrowthExperiment::variant($pdo, 23, $userId, $id);
                $decision['grant'] = $decision['variant'] !== 'B';
            }
        } catch (Throwable $e) {
            error_log('H23: не удалось проверить условия третьего письма');
        }
        return $decision;
    }

    /** Подбор для H23 выполняется только при включённой гипотезе. */
    private static function singleWork(PDO $pdo, array $email): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM cart_items ci
              WHERE ci.user_id = ? AND ci.item_type = 'registration' AND ci.item_id = ?
                AND NOT EXISTS (SELECT 1 FROM cart_items c WHERE c.user_id = ci.user_id AND c.id <> ci.id)
                AND NOT EXISTS (SELECT 1 FROM registrations s WHERE s.user_id = ci.user_id
                                 AND s.status = 'pending' AND s.id <> ci.item_id)"
        );
        $stmt->execute([(int)$email['user_id'], (int)$email['registration_id']]);
        return (bool)$stmt->fetchColumn();
    }

    /** Общее для штатного письма и опыта: можно ли обещать применение процента в корзине. */
    private static function applicable(PDO $pdo, array $email): bool
    {
        if ((float)$email['competition_price'] <= 0 || $email['email_template'] !== 'journey_touch_3d') {
            return false;
        }
        $userId = (int)$email['user_id'];
        $stmt = $pdo->prepare(
            "SELECT u.pricing_variant
               FROM registrations r
               JOIN users u ON u.id = r.user_id
               LEFT JOIN cart_items ci ON ci.user_id = u.id AND ci.item_type = 'registration' AND ci.item_id = r.id
              WHERE r.id = ? AND r.user_id = ? AND u.email = ? AND r.status = 'pending' AND r.group_batch_id IS NULL
                AND ci.reserved_in_order_id IS NULL
                AND u.has_lifetime_discount = 0 AND u.individual_cart_discount IS NULL
                AND NOT EXISTS (SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id
                                 WHERE oi.registration_id = r.id AND o.payment_status IN ('pending','processing','succeeded'))"
        );
        $stmt->execute([(int)$email['registration_id'], $userId, $email['email']]);
        $owner = $stmt->fetch(PDO::FETCH_ASSOC);
        return $owner && (!PricingMode::isActive() || $owner['pricing_variant'] === PricingMode::CONTROL)
            && !(new SubscriptionService($pdo))->getActiveSubscription($userId, true);
    }

    /** Без назначения сохраняем шаблон и тему из очереди, кроме неподтверждённых обещаний. */
    public static function prepareLetter(PDO $pdo, array $email, array $decision, array &$data): string
    {
        $subject = $email['email_subject'];
        $userId = (int)$email['user_id'];
        $price = (float)$email['competition_price'];
        $rate = $data['discount_rate'] ?? null;
        $active = EmailCampaignDiscount::getActive($pdo, $userId);
        $quote = $rate ? EmailCampaignDiscount::calculate($price, $rate) : null;
        $verified = $quote && $quote['amount'] > 0 && $active && $active['campaign_code'] === self::CAMPAIGN
            && (float)$active['rate'] === $rate;
        // Между назначением и записью скидки могли измениться подписка, льготы или заказ.
        try {
            $applicable = ($verified || $decision['variant'] === 'B') && self::applicable($pdo, $email);
        } catch (Throwable $e) {
            error_log('H23: не удалось подтвердить применимость скидки');
            $applicable = false;
        }
        if (!$verified || !$applicable) {
            unset($data['discount_rate'], $data['discount_hours']);
        }
        if ($decision['variant'] === null) {
            if (!$applicable) {
                return preg_match('/скидк|скидоч|выгод|эконом|%|₽|\d\s*руб/iu', $subject) ? self::SUBJECT : $subject;
            }
            // Сумму всего заказа не знаем. Ставка в старой теме может расходиться с выданной.
            $wrongRate = preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $subject, $match)
                && (float)str_replace(',', '.', $match[1]) !== round($rate * 100, 2);
            return $wrongRate || preg_match('/₽|\d\s*руб/iu', $subject) ? self::SUBJECT : $subject;
        }

        $data['h23Variant'] = $decision['variant'];
        $control = $decision['variant'] === 'A';
        if ($decision['single'] && $applicable && ($control ? $verified : !$active)) {
            $data['singleWorkOffer'] = [
                'amount' => groupFormatMoney($control ? $quote['final'] : $price),
                'percent' => $control ? (int)round($rate * 100) : 0,
                'until' => $control ? date('d.m.Y H:i', strtotime($active['expires_at'])) : null,
            ];
            // Подготовлены условия одной работы. Отправку фиксирует только штатный транспорт.
            EmailGrowthExperiment::event($pdo, 23, $userId, 'started', (int)$email['registration_id']);
        }
        return self::SUBJECT;
    }
}
