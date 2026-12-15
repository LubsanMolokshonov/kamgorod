<?php
declare(strict_types=1);

if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

function generateCSRFToken(): string { return 'subscription-qa'; }

$mode = $argv[1] ?? '';
define('SUBSCRIPTION_AUTORENEW_ENABLED', $mode === 'auto');
define('SUBSCRIPTION_RENEW_LEAD_DAYS', 1);
$_SESSION = $mode === 'guest' ? [] : ['user_id'=>10];
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
if (in_array($mode, ['pending','failed','refunded','succeeded'], true)) {
    $cabOrder = ['order_number'=>'QA-1', 'payment_status'=>$mode];
    $cabWaiting = $mode === 'pending';
    $cabSub = $mode === 'succeeded';
    $cartItemsCount = 1;
    include __DIR__ . '/../../includes/subscription-return.php';
    exit;
}
$plans = [
    ['id'=>1,'slug'=>'basic','name'=>'Базовый','monthly_generation_tokens'=>450,
        'course_discount_percent'=>0,'price_monthly'=>'390.50','price_yearly'=>'2990.00'],
    ['id'=>2,'slug'=>'pro','name'=>'Про','monthly_generation_tokens'=>null,
        'course_discount_percent'=>25,'price_monthly'=>'790.00','price_yearly'=>'5990.00'],
];
$activeSub = in_array($mode, ['basic','forever','prepaid'], true)
    ? ['plan_id'=>1,'expires_at'=>$mode === 'forever' ? null : '2099-01-01'] : null;
$upcomingSub = $mode === 'prepaid' ? ['plan_name'=>'Про'] : null;
include __DIR__ . '/../../includes/subscription-plans.php';
