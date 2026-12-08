#!/usr/bin/env php
<?php
/**
 * Cron Script: Inbound Emails → Support Alerts
 *
 * Читает непрочитанные письма с IMAP-ящика info@fgos.pro, классифицирует через
 * заголовки + YandexGPT и:
 *   - ответы на наши исходящие → дописывает в alert_messages существующего алерта;
 *   - явные алерты → создаёт запись в support_alerts с source='email';
 *   - всё остальное → помечает \Seen и оставляет в INBOX (лог в inbound_email_log).
 *
 * IMAP-доступ через webklex/php-imap (pure PHP), чтобы не тащить native imap-extension
 * (libc-client deprecated в Debian Bookworm).
 *
 * Расписание: каждые 5 минут (см. Dockerfile, /etc/cron.d/email-automation).
 *
 * Флаги окружения:
 *   DRY_RUN=1 — не пишет в support_alerts/alert_messages, не ставит \Seen, только лог в inbound_email_log.
 */

if (php_sapi_name() !== 'cli') {
    die('CLI only');
}

// Хард-лимит по времени: cron запускается каждые 5 минут, поэтому скрипт обязан
// уложиться, иначе предыдущий процесс будет держать lock и блокировать следующие.
// 28.04.2026 был случай: webklex IMAP завис на 22 часа, lock не снимался — все
// последующие запуски выходили из-за «Another instance is running».
set_time_limit(240);
ini_set('default_socket_timeout', '30'); // и для IMAP-сокета вебклекса

define('BASE_PATH', dirname(__DIR__));

require_once BASE_PATH . '/config/config.php';
require_once BASE_PATH . '/config/database.php';

// bootstrap.php читает ключи через getenv() — прокидываем PHP-константы в env
putenv('YANDEX_GPT_API_KEY=' . YANDEX_GPT_API_KEY);
putenv('YANDEX_GPT_FOLDER_ID=' . YANDEX_GPT_FOLDER_ID);
putenv('YANDEX_GPT_MODEL=' . (defined('YANDEX_GPT_MODEL') ? YANDEX_GPT_MODEL : 'yandexgpt-lite'));
putenv('DB_HOST=' . DB_HOST);
putenv('DB_NAME=' . DB_NAME);
putenv('DB_USER=' . DB_USER);
putenv('DB_PASS=' . DB_PASS);
putenv('SITE_URL=' . SITE_URL);

require_once BASE_PATH . '/vendor/autoload.php';
require_once BASE_PATH . '/ai-consultant/src/bootstrap.php';
require_once BASE_PATH . '/classes/TelegramNotifier.php';

use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;
use Webklex\PHPIMAP\Exceptions\ConnectionFailedException;
use Webklex\PHPIMAP\Exceptions\ImapServerErrorException;
use Webklex\PHPIMAP\Exceptions\RuntimeException as ImapRuntimeException;
use Webklex\PHPIMAP\Message;

TelegramNotifier::registerFatalHandler('process-inbound-emails');

$dryRun = (getenv('DRY_RUN') === '1');
$batchLimit = 50;
$lockFile = '/tmp/inbound_emails.lock';

if (file_exists($lockFile)) {
    $lockAge = time() - filemtime($lockFile);
    $lockPid = (int)trim((string)@file_get_contents($lockFile));
    // Считаем lock протухшим, если: (а) старше 5 минут (= cron-интервалу); либо
    // (б) процесса с таким PID уже нет (предыдущий упал, не успев убрать lock).
    $pidAlive = $lockPid > 0 && posix_kill($lockPid, 0);
    if ($lockAge > 300 || !$pidAlive) {
        unlink($lockFile);
        echo date('Y-m-d H:i:s') . " - Stale lock removed (age={$lockAge}s, pid={$lockPid}, alive=" . ($pidAlive ? 'yes' : 'no') . ")\n";
    } else {
        echo date('Y-m-d H:i:s') . " - Another instance is running (pid={$lockPid}, age={$lockAge}s). Exiting.\n";
        exit(0);
    }
}
file_put_contents($lockFile, getmypid());

// Гарантированное снятие lock-а на любом выходе из скрипта (включая fatal).
register_shutdown_function(static function () use ($lockFile) {
    if (file_exists($lockFile) && (int)trim((string)@file_get_contents($lockFile)) === getmypid()) {
        @unlink($lockFile);
    }
});

$client = null;
try {
    if (IMAP_USERNAME === '' || IMAP_PASSWORD === '') {
        throw new RuntimeException('IMAP credentials not configured (IMAP_USERNAME / IMAP_PASSWORD)');
    }

    $cm = new ClientManager();
    $imapConfig = [
        'host'           => IMAP_HOST,
        'port'           => IMAP_PORT,
        'encryption'     => IMAP_ENCRYPTION === 'ssl' ? 'ssl' : (IMAP_ENCRYPTION ?: 'ssl'),
        'validate_cert'  => true,
        'username'       => IMAP_USERNAME,
        'password'       => IMAP_PASSWORD,
        'protocol'       => 'imap',
        'authentication' => null,
        'timeout'        => 30,
    ];
    // Webklex подключается и при getConnection(), поэтому сразу вызываем connect().
    echo date('Y-m-d H:i:s') . sprintf(" - Connecting to %s:%d ...\n", IMAP_HOST, IMAP_PORT);
    for ($attempt = 1; ; $attempt++) {
        $client = $cm->make($imapConfig);
        try {
            $client->connect();
            break;
        } catch (ImapServerErrorException $e) {
            throw new RuntimeException('IMAP-сервер отклонил запрос при входе', 0, $e);
        } catch (ConnectionFailedException | AuthFailedException $e) {
            $loginFailed = $e instanceof AuthFailedException;
            // Webklex оборачивает разрыв или таймаут на команде LOGIN в AuthFailedException.
            $loginInterrupted = $loginFailed && $e->getPrevious() instanceof ImapRuntimeException;
            $reason = match (true) {
                $loginInterrupted => 'IMAP-соединение прервалось при входе',
                $loginFailed => 'Не удалось авторизоваться на IMAP-сервере',
                default => 'Не удалось установить IMAP-соединение',
            };
            if ($loginFailed && !$loginInterrupted) {
                throw new RuntimeException($reason, 0, $e);
            }
            if ($attempt === 2) {
                throw new RuntimeException($reason . ' после двух попыток', 0, $e);
            }
            echo date('Y-m-d H:i:s') . " - {$reason}, повтор через 5 секунд.\n";
            // Деструктор Webklex может попытаться закрыть оборванную сессию.
            try {
                $client = null;
            } catch (Throwable $ignored) {
            }
            sleep(5);
        }
    }

    $folder = $client->getFolderByPath(IMAP_MAILBOX);
    if (!$folder) {
        throw new RuntimeException('IMAP folder not found: ' . IMAP_MAILBOX);
    }

    /** @var \Webklex\PHPIMAP\Support\MessageCollection $messages */
    $messages = $folder->query()
        ->unseen()
        ->setFetchOrder('asc')
        ->limit($batchLimit)
        ->get();

    if ($messages->isEmpty()) {
        echo date('Y-m-d H:i:s') . " - No unseen messages.\n";
        return;
    }
    echo date('Y-m-d H:i:s') . " - Processing " . $messages->count() . " unseen message(s)" . ($dryRun ? ' [DRY_RUN]' : '') . "\n";

    $alertService = new AlertService($db);
    // Порог 0.5 (а не 0.6): лучше лишний алерт, чем потерянное обращение педагога.
    $processor = new InboundEmailProcessor($db, $alertService, 0.5, $dryRun);

    $stats = ['alert_new' => 0, 'alert_reply' => 0, 'not_alert' => 0, 'skipped' => 0, 'error' => 0];

    foreach ($messages as $message) {
        $uid = (int)$message->getUid();
        try {
            $email = normalize_message($message);
            if ($email === null) {
                $stats['error']++;
                continue;
            }

            $result = $processor->process($email);
            $stats[$result['classification']] = ($stats[$result['classification']] ?? 0) + 1;

            $shouldMarkSeen = !$dryRun && in_array($result['classification'], ['alert_new', 'alert_reply', 'not_alert', 'skipped'], true);
            if ($shouldMarkSeen) {
                try { $message->setFlag('Seen'); } catch (Throwable $ignored) {}
            }

            echo date('Y-m-d H:i:s') . sprintf(
                " - uid=%d from=%s class=%s reason=%s alert=%s\n",
                $uid,
                $email['from_email'],
                $result['classification'],
                $result['reason'] ?? '-',
                $result['alert_id'] !== null ? '#' . $result['alert_id'] : '-'
            );
        } catch (Throwable $e) {
            $stats['error']++;
            error_log('process-inbound-emails uid=' . $uid . ': ' . $e->getMessage());
            echo date('Y-m-d H:i:s') . " - uid={$uid} EXCEPTION: " . $e->getMessage() . "\n";
        }
    }

    echo date('Y-m-d H:i:s') . " - Done. " . json_encode($stats) . "\n";

    // Классификатор лежит — надо знать сразу. Повод: 25.08-01.09.2026 YandexGPT отдавал 403
    // (закрыт доступ к облачной папке), письма 10 дней крутились с classification='error',
    // алерты не заводились, и в дашборде это выглядело как «обращений нет».
    // Дедуп в TelegramNotifier (30 мин) не даёт спамить на каждом пятиминутном запуске.
    if (!$dryRun && $stats['error'] > 0) {
        try {
            TelegramNotifier::instance($db)->alert(
                'inbound_classifier_failing',
                '[Поддержка] Входящие письма не классифицируются',
                [
                    'необработано'  => $stats['error'],
                    'заведено'      => $stats['alert_new'],
                    'причина'       => 'см. logs/ai-consultant.log — обычно YandexGPT недоступен',
                    'последствие'   => 'обращения не попадают в /admin/alerts/, письма ждут в INBOX',
                ],
                'critical'
            );
        } catch (Throwable $ignored) {
        }
    }

} catch (Throwable $e) {
    error_log('process-inbound-emails fatal: ' . $e->getMessage());
    echo date('Y-m-d H:i:s') . " - FATAL: " . $e->getMessage() . "\n";
    try {
        TelegramNotifier::instance($db)->alert(
            'cron_exception_process-inbound-emails',
            '[Cron] Exception: process-inbound-emails',
            ['error' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()],
            'critical'
        );
    } catch (Throwable $ignored) {
    }
} finally {
    if ($client) {
        try { $client->disconnect(); } catch (Throwable $ignored) {}
    }
    if (file_exists($lockFile)) {
        unlink($lockFile);
    }
}

// ---------------- helpers ----------------

/**
 * Преобразует Webklex\PHPIMAP\Message в нормализованный массив
 * для InboundEmailProcessor::process().
 */
function normalize_message(Message $msg): ?array
{
    $uid = (int)$msg->getUid();

    $fromList = $msg->getFrom();
    $fromEmail = '';
    $fromName = null;
    if (!empty($fromList) && isset($fromList[0])) {
        $f = $fromList[0];
        $fromEmail = strtolower(trim((string)($f->mail ?? '')));
        $fromName = !empty($f->personal) ? (string)$f->personal : null;
    }

    $subject = decode_mime_header(trim((string)$msg->getSubject()));
    if ($fromName !== null) {
        $fromName = decode_mime_header($fromName);
    }

    $messageId = trim((string)$msg->getMessageId());
    if ($messageId !== '' && $messageId[0] !== '<') {
        $messageId = '<' . $messageId . '>';
    }

    $inReplyTo = trim((string)$msg->getInReplyTo());
    if ($inReplyTo === '') $inReplyTo = null;
    elseif ($inReplyTo[0] !== '<') $inReplyTo = '<' . $inReplyTo . '>';

    $referencesAttr = $msg->getReferences();
    $references = null;
    if ($referencesAttr) {
        $referencesArr = is_array($referencesAttr->get()) ? $referencesAttr->get() : [(string)$referencesAttr];
        $referencesArr = array_filter(array_map('strval', $referencesArr));
        if ($referencesArr) {
            $references = implode(' ', array_map(static fn($r) => $r[0] === '<' ? $r : '<' . $r . '>', $referencesArr));
        }
    }

    try {
        $dt = $msg->getDate();
        $receivedAt = $dt ? $dt->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    } catch (Throwable $e) {
        $receivedAt = date('Y-m-d H:i:s');
    }

    $bodyText = (string)$msg->getTextBody();
    $bodyHtml = (string)$msg->getHTMLBody();
    if ($bodyText === '' && $bodyHtml !== '') {
        $bodyText = trim(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $bodyHtml) ?? $bodyHtml));
    }

    $attachments = [];
    foreach ($msg->getAttachments() as $att) {
        $attachments[] = [
            'name' => (string)($att->getName() ?: 'attachment'),
            'size' => (int)$att->getSize(),
        ];
    }

    $headersMap = [];
    $headerObj = $msg->getHeader();
    if ($headerObj) {
        foreach ($headerObj->getAttributes() as $name => $attr) {
            $val = $attr->toString();
            $headersMap[strtolower((string)$name)] = $val;
        }
    }

    return [
        'uid' => $uid,
        'message_id' => $messageId,
        'in_reply_to' => $inReplyTo,
        'references' => $references,
        'from_email' => $fromEmail,
        'from_name' => $fromName,
        'subject' => $subject !== '' ? $subject : null,
        'body_text' => $bodyText,
        'body_html' => $bodyHtml !== '' ? $bodyHtml : null,
        'attachments' => $attachments,
        'received_at' => $receivedAt,
        'headers' => $headersMap,
        'raw_size' => strlen($bodyText) + strlen($bodyHtml),
    ];
}

/**
 * Декодирует MIME-encoded-word (`=?utf-8?Q?...?=`) → plain UTF-8.
 * Webklex возвращает Subject/From-name «как есть», поэтому декодируем сами.
 */
function decode_mime_header(string $value): string
{
    if ($value === '') return '';
    $decoded = $value;
    if (function_exists('mb_decode_mimeheader')) {
        $d = @mb_decode_mimeheader($value);
        if ($d !== false && $d !== '') $decoded = $d;
    } elseif (function_exists('iconv_mime_decode')) {
        $d = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($d !== false && $d !== '') $decoded = $d;
    }
    return fix_double_encoded_utf8($decoded);
}

/**
 * Чинит «двойную кодировку» UTF-8, ошибочно прочитанного как Windows-1252 и снова
 * сохранённого в UTF-8: «Ð—Ð°Ð²ÐµÑ€ÑˆÐ¸Ñ‚Ðµ Ð¾Ð¿Ð»Ð°Ñ‚Ñƒ â€” 149 â‚½» → «Завершите оплату — 149 ₽».
 * Реверс применяется ТОЛЬКО если после него кириллицы становится больше — поэтому
 * корректные строки (обычный UTF-8, латиница) остаются нетронутыми.
 */
function fix_double_encoded_utf8(string $s): string
{
    if ($s === '' || !mb_check_encoding($s, 'UTF-8')) return $s;
    $reversed = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    if ($reversed === false || $reversed === '' || !mb_check_encoding($reversed, 'UTF-8')) {
        return $s;
    }
    $cyr = static fn(string $x): int => (int)preg_match_all('/\p{Cyrillic}/u', $x);
    return $cyr($reversed) > $cyr($s) ? $reversed : $s;
}
