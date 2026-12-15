<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

// JSON-протокол локального диспетчера. Не передавать эти команды по SSH на VPS.
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../classes/PublicationEditorial.php';

function journalOutput(array $data): void {
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

function journalQuota(PublicationEditorial $queue, array $response): void {
    $percent = $response['percent'] ?? null;
    $reset = $response['reset'] ?? null;
    if (!is_int($percent) || !is_int($reset) || $reset <= time()
        || (($response['status'] ?? '') !== 'ok' && $percent < 70)) {
        $percent = $reset = null;
    }
    $queue->updateQuota($percent, $reset);
}

try {
    $queue = new PublicationEditorial($db);
    if (!$queue->enabled()) { journalOutput(['status' => 'not_installed']); }
    if ($argc === 1 || ($argc === 2 && $argv[1] === '--dry-run')) {
        journalOutput(['state' => $queue->state(), 'would_apply' => $queue->applyReady(5, true)]);
    }
    if ($argc === 3 && $argv[1] === '--dry-run' && $argv[2] === 'automatic') {
        journalOutput($queue->resumeAutomatic());
    }
    if ($argc === 4 && $argv[1] === '--apply' && $argv[2] === 'automatic'
        && preg_match('/^--approved-sha256=([a-f0-9]{64})$/D', $argv[3], $match)) {
        journalOutput($queue->resumeAutomatic($match[1]));
    }
    if ($argc === 7 && in_array($argv[1], ['--dry-run','--apply'], true) && $argv[2] === 'reference'
        && ctype_digit($argv[3]) && preg_match('/^[a-z0-9-]+$/D', $argv[4])
        && preg_match('/^[a-f0-9]{64}$/D', $argv[5]) && preg_match('/^--approved-sha256=([a-f0-9]{64})$/D', $argv[6], $match)) {
        $reply = json_decode(stream_get_contents(STDIN, 10000001), true, 32, JSON_THROW_ON_ERROR);
        $queue->referencePilot((int)$argv[3], $argv[4], $argv[5], $reply['result'], $match[1], $argv[1] === '--apply');
        journalOutput(['status'=>'verified','approved'=>$queue->state()['pilot_approved']]);
    }
    if ($argc !== 3 || $argv[1] !== '--apply' || !in_array($argv[2], ['tick', 'claim', 'receive'], true)) {
        throw new InvalidArgumentException('Неизвестный режим.');
    }
    $data = json_decode(stream_get_contents(STDIN, 10000001), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($data)) { throw new InvalidArgumentException('Некорректное задание.'); }
    if ($argv[2] === 'tick') {
        $state = $queue->state();
        if ($state['mode'] === 'paused') { journalOutput(['status' => 'paused']); }
        $new = $queue->discover();
        $queue->retryTopics();
        $applied = $queue->applyReady(5);
        $resume = null;
        if ($state['mode'] === 'pilot' && !$state['pilot_approved']) {
            // До первого --pilot ID в БД нет выбранного примера. Повторы и выход из паузы
            // разрешены только для этого же примера, пока редактор не одобрит комплект.
            $id = $db->query("SELECT publication_id FROM publication_editorial_jobs
                WHERE is_pilot=1 AND status IN ('queued','processing')
                ORDER BY updated_at DESC LIMIT 1")->fetchColumn();
            $resume = $id ? (int)$id : null;
        }
        journalOutput(['status' => $state['mode'], 'discovered' => $new, 'applied' => $applied, 'resume' => $resume]);
    }
    $response = $data['response'] ?? [];
    if ($argv[2] === 'claim') {
        journalQuota($queue, $response);
        $pilot = $data['pilot'] ?? null;
        if ($pilot !== null && (!is_int($pilot) || $pilot < 1)) {
            throw new InvalidArgumentException('Нужен ID статьи.');
        }
        if (($response['status'] ?? '') !== 'ok') { journalOutput(['status' => 'hold']); }
        $job = $queue->claim($pilot);
        if (!$job) { journalOutput(['status'=>'idle']); }
        try {
            $companion = $job['companion'];
            if (!$companion) {
                try {
                    $input = PublicationEditorialPackage::input($job['publication']);
                } catch (RuntimeException $blocked) {
                    if ($job['is_pilot']) throw $blocked;
                    $queue->markFiltered((int)$job['id'], $job['lease']);
                    $companion = true;
                }
            }
            if ($job['title_only']) {
                $input = PublicationEditorialPackage::shortTopic($job['publication']);
            } elseif ($companion) {
                $input = PublicationEditorialPackage::topic($job['publication']);
                $input = $queue->previousImages($job) + $input;
            }
        } catch (Throwable $e) {
            // Пишем категорию без фрагментов статьи, путей и деталей исключений.
            $reason = match (true) {
                (bool)preg_match('/подпись|данные|имя ученика/u', $e->getMessage()) => 'Проверьте возможные личные данные и подписи',
                str_contains($e->getMessage(), 'ссылк') => 'Проверьте ссылки в статье',
                (bool)preg_match('/иллюстрац|изображени|файл/u', $e->getMessage()) => 'Проверьте исходные изображения',
                default => 'Проверьте полноту текста и разметку',
            };
            $queue->fail((int)$job['id'], $job['lease'], $reason . '. Материал не отправлен на VPS', false);
            journalOutput(['status'=>$queue->getJob((int)$job['id'])['status']]);
        }
        journalOutput(['status'=>'claimed', 'job'=>(int)$job['id'], 'lease'=>$job['lease'],
            'request'=>['action'=>'process', 'generation'=>(int)$job['generation'], 'companion'=>$companion, 'input'=>$input]]);
    }
    $id = $data['job'] ?? null;
    $lease = $data['lease'] ?? '';
    if (!is_int($id) || $id <= 0 || !is_string($lease) || !preg_match('/^[a-f0-9]{32}$/D', $lease)) {
        throw new InvalidArgumentException('Не передано локальное задание.');
    }
    $status = $response['status'] ?? 'retry';
    if ($status === 'ok') {
        journalQuota($queue, $response);
        $q = $db->prepare('SELECT p.id,u.full_name author_name,u.organization author_organization
            FROM publication_editorial_jobs j JOIN publications p ON j.publication_id=p.id
            JOIN users u ON u.id=p.user_id WHERE j.id=? AND j.lease=?');
        $q->execute([$id, $lease]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p) { throw new LogicException('Задание недоступно.'); }
        try {
            $package = PublicationEditorialPackage::prepare($p, $response['result'] ?? []);
        } catch (Throwable $e) {
            $queue->fail($id, $lease, 'Редакция или изображения не прошли итоговую проверку', false);
            journalOutput(['status'=>$queue->getJob($id)['status']]);
        }
        $queue->complete($id, $lease, $package);
        $queue->applyReady(5);
    } elseif ($status === 'hold' || $status === 'busy') {
        if ($status === 'hold') { journalQuota($queue, $response); }
        $until = $queue->state()['reset_at'];
        $queue->defer($id, $lease, $status === 'hold' && $until ? $until : time() + 300);
    } else {
        $reason = $response['reason'] ?? '';
        if (!is_string($reason) || !preg_match('/^[a-z_]{1,36}$/D', $reason)) { $reason = 'review'; }
        $queue->fail($id, $lease, 'Обработка не завершена. Причина — ' . $reason, $status === 'retry');
    }
    journalOutput(['status'=>$queue->getJob($id)['status']]);
} catch (Throwable $e) {
    fwrite(STDERR, 'Не удалось обработать очередь журнала (' . get_class($e) . ").\n");
    exit(1);
}
