<?php
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/PublicationResumeCampaign.php';

$send = in_array('--send', $argv, true);
$enqueue = in_array('--enqueue', $argv, true);
$limit = 20;
foreach (array_slice($argv,1) as $arg) {
    if (in_array($arg, ['--send','--enqueue','--dry-run'], true)) continue;
    if (!preg_match('/^--limit=([1-9][0-9]?)$/D', $arg, $m) || $m[1]>50) exit(2);
    $limit = (int)$m[1];
}
if ($send && (in_array('--dry-run', $argv, true) || PRICING_AB_ACTIVE || !EMAIL_SENDING_ENABLED
    || rtrim(SITE_URL, '/') !== 'https://fgos.pro')) exit(2);
if ($send && date('Y-m-d') > '2026-12-23') exit(0);
try {
    $counts = (new PublicationResumeCampaign($db))->run(1211, $send, $enqueue, $limit);
    echo date('c') . ' ' . json_encode($counts) . PHP_EOL;
    if ($counts['review']) exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e) . ' ' . $e->getCode() . ' ' . basename($e->getFile()) . '#' . $e->getLine() . PHP_EOL);
    exit(1);
}
