<?php
declare(strict_types=1);
if (php_sapi_name() !== 'cli') { http_response_code(403); die('CLI only'); }

require_once __DIR__ . '/../classes/NewsQueue.php';
require_once __DIR__ . '/../classes/NewsSources.php';

function newsJob(array $argv): ?array
{
    $action = $argv[1] ?? '--dry-run';
    $sources = new NewsSources(__DIR__ . '/../config/news-edu-ca.crt');
    if ($action === '--dry-run') {
        $log = [];
        $rows = $sources->collect(time()-172800, static function ($source,$state,$message) use (&$log) {
            $log[] = [$source,$state,$message];
        });
        return ['sources'=>$log,'candidates'=>count($rows)];
    }
    if (!in_array($action, ['--collect','--claim','--finish','--enable','--disable','--status'],true)) {
        throw new InvalidArgumentException('Неверная команда');
    }
    $db = require __DIR__ . '/../config/database.php';
    $queue = new NewsQueue($db);
    $news = new News($db);
    if ($action === '--status') {
        return ['enabled'=>$news->enabled(), 'published'=>$news->countPublished(),
            'queue'=>$db->query('SELECT status,COUNT(*) FROM news_queue GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR),
            'sources'=>$db->query('SELECT * FROM news_sources ORDER BY source_name')->fetchAll(PDO::FETCH_ASSOC)];
    }
    if (in_array($action,['--enable','--disable'],true)) {
        $news->setEnabled($action==='--enable');
        return ['enabled'=>$news->enabled()];
    }
    if ($action === '--claim') return $queue->claim();
    if ($action === '--finish') {
        $result = json_decode(stream_get_contents(STDIN,131073), true, 32, JSON_THROW_ON_ERROR);
        return $queue->finish($result['id'],$result['lease'],$result['answer']);
    }
    if (!$news->enabled()) return ['enabled'=>false];
    $since = time()-172800;
    $known = $db->prepare('SELECT source_url FROM news_queue WHERE source_date>=?');
    $known->execute([gmdate('Y-m-d H:i:s', $since)]);
    $errors = 0;
    $rows = $sources->collect($since, static function ($source,$state,$message) use ($queue,&$errors) {
        $queue->sourceStatus($source,$state,$message);
        if ($state==='error') $errors++;
    }, 12, array_fill_keys($known->fetchAll(PDO::FETCH_COLUMN),true));
    $added = 0;
    foreach ($rows as $row) {
        if ($queue->add($row)) $added++;
    }
    return ['enabled'=>true,'seen'=>count($rows),'added'=>$added,'source_errors'=>$errors];
}

try {
    echo json_encode(newsJob($argv),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),"\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка очереди новостей: '.get_class($e).' '.$e->getCode().' '.basename($e->getFile()).':'.$e->getLine()."\n");
    exit(1);
}
