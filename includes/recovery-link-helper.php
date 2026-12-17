<?php
/**
 * Recovery Link Helper
 * HMAC-токены для cart-restore после неудачной оплаты.
 * Привязка к (order_id, user_id) — утёкший токен не открывает чужие заказы.
 */

require_once __DIR__ . '/magic-link-helper.php';

/**
 * Сгенерировать recovery-токен.
 *
 * @param int $orderId
 * @param int $userId
 * @param int $expirySeconds TTL в секундах (по умолчанию 72ч)
 * @param string|null $cartScope Подписанный режим и отпечаток позиций первого напоминания
 * @return string base64url-encoded
 */
function generateRecoveryToken(int $orderId, int $userId, int $expirySeconds = 259200, ?string $cartScope = null): string {
    $expiry = time() + $expirySeconds;
    $payload = $orderId . ':' . $userId . ':' . $expiry;
    if ($cartScope !== null) {
        $payload .= ':' . $cartScope;
    }
    $hmac = hash_hmac('sha256', $payload, getMagicLinkSecret());
    return base64url_encode($payload . ':' . $hmac);
}

/**
 * Валидировать recovery-токен.
 *
 * @param string $token
 * @return array{order_id:int, user_id:int, cart_scope?:string}|false
 */
function validateRecoveryToken(string $token) {
    if ($token === '') {
        return false;
    }

    $decoded = base64url_decode($token);
    if ($decoded === false || $decoded === '') {
        return false;
    }

    $parts = explode(':', $decoded);
    // У старых ссылок и других касаний нет отпечатка. Удалить его из новой
    // ссылки без потери подписи нельзя.
    $hmac = array_pop($parts);
    if (count($parts) !== 3 && !(count($parts) === 4 && preg_match('/^(restore|review)-[a-f0-9]{64}$/D', $parts[3]))) {
        return false;
    }

    list($orderId, $userId, $expiry) = $parts;
    $payload = implode(':', $parts);
    try {
        $expected = hash_hmac('sha256', $payload, getMagicLinkSecret());
    } catch (RuntimeException $e) {
        return false;
    }

    if (!hash_equals($expected, $hmac)) {
        return false;
    }

    if (time() > (int)$expiry) {
        return false;
    }

    $claims = [
        'order_id' => (int)$orderId,
        'user_id'  => (int)$userId,
    ];
    if (isset($parts[3])) {
        $claims['cart_scope'] = $parts[3];
    }
    return $claims;
}

/**
 * Сформировать полный URL для recovery-ссылки.
 * Path-формат /r/<token> устойчив к мангелингу в редиректорах
 * Unisender/Gmail/антиспам — по аналогии с /m/<token>.
 */
function generateRecoveryUrl(int $orderId, int $userId, int $expirySeconds = 259200, ?string $cartScope = null): string {
    $token = generateRecoveryToken($orderId, $userId, $expirySeconds, $cartScope);
    return SITE_URL . '/r/' . $token;
}
