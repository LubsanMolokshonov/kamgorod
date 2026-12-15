<?php
declare(strict_types=1);

/** Видимый статус зависит от срока. Финансовую историю при этом не меняем. */
final class SubscriptionStatus
{
    public const STATUS_SQL = "CASE
        WHEN us.status='active' AND us.expires_at<=CURRENT_TIMESTAMP THEN 'expired'
        WHEN us.status='active' AND us.started_at>CURRENT_TIMESTAMP THEN 'pending'
        ELSE us.status END";

    public static function upcoming(PDO $db, int $userId): ?array
    {
        $stmt = $db->prepare("SELECT us.started_at, p.name AS plan_name
            FROM user_subscriptions us JOIN subscription_plans p ON p.id=us.plan_id
            WHERE us.user_id=? AND us.status='active' AND us.started_at>CURRENT_TIMESTAMP
              AND (us.expires_at IS NULL OR us.expires_at>us.started_at)
            ORDER BY us.started_at, us.id LIMIT 1");
        $stmt->execute([$userId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Параметры возврата из магазина сами по себе не подтверждают оплату. */
    public static function returnedOrder(PDO $db, int $userId, mixed $number): ?array
    {
        if (!is_string($number) || $number === '' || strlen($number) > 100) {
            return null;
        }
        $stmt = $db->prepare("SELECT order_number, payment_status FROM orders
            WHERE user_id=? AND order_number=? AND subscription_plan_id IS NOT NULL");
        $stmt->execute([$userId, $number]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Сроки рабочего магазина записаны в UTC. В интерфейсе указываем московское время. */
    public static function date(string $utc, int $daysBefore = 0): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->modify('-' . max(0, $daysBefore) . ' days')
            ->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i') . ' мск';
    }

    public static function chargeFrom(string $expiresAt): string
    {
        return self::date($expiresAt, defined('SUBSCRIPTION_RENEW_LEAD_DAYS') ? SUBSCRIPTION_RENEW_LEAD_DAYS : 1);
    }
}
