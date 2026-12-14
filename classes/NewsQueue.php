<?php
declare(strict_types=1);

require_once __DIR__ . '/NewsRules.php';

final class NewsQueue
{
    private News $news;

    public function __construct(private PDO $db, private ?string $coverRoot = null)
    {
        $this->news = new News($db);
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    private function now(int $delta=0): string
    {
        return gmdate('Y-m-d H:i:s',time()+$delta);
    }

    public function sourceStatus(string $name, string $state, string $detail): void
    {
        $this->query('REPLACE INTO news_sources (source_name,state,detail,checked_at) VALUES (?,?,?,?)',
            [$name,$state,mb_substr($detail,0,500),$this->now()]);
    }

    public function add(array $row): bool
    {
        if ($row['source_date'] < $this->now(-172800) || $row['source_date'] > $this->now()
            || strlen($row['source_url'])>2048 || strlen($row['source_text'])>62000) return false;
        try {
            $this->query('INSERT INTO news_queue (source_name,source_url,source_date,source_title,source_text,
                source_links,url_hash,text_hash,next_attempt,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
                [$row['source_name'],$row['source_url'],$row['source_date'],$row['source_title'],$row['source_text'],
                 json_encode($row['source_links'],JSON_THROW_ON_ERROR),hash('sha256',$row['source_url']),
                 hash('sha256',NewsRules::normal($row['source_text'])),$this->now(),$this->now()]);
            return true;
        } catch (PDOException $e) {
            if ($e->getCode()==='23000' && in_array((int)$e->errorInfo[1],[1062,19],true)) return false;
            throw $e;
        }
    }

    private function recent(): array
    {
        return $this->query('SELECT title,event_hash FROM news_articles ORDER BY published_at DESC,id DESC LIMIT 35')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function atLimit(): bool
    {
        $midnight = News::date($this->now())->setTime(0,0)->setTimezone(new DateTimeZone('UTC'));
        // Снятые новости тоже расходуют лимит дня, иначе замена создаст шестую публикацию.
        return (int)$this->query('SELECT COUNT(*) FROM news_articles WHERE published_at>=?',
            [$midnight->format('Y-m-d H:i:s')])->fetchColumn() >= 5;
    }

    /** Задание восстанавливается после падения обработчика. В сеть уходят только публичные данные. */
    public function claim(): ?array
    {
        if (!$this->news->enabled()) return null;
        $now = $this->now();
        $this->query("UPDATE news_queue SET status='failed',reason='Прервано выполнение',lease=NULL,updated_at=?
            WHERE status='processing' AND next_attempt<=?",[$now,$now]);
        $this->query("UPDATE news_queue SET status='skipped',reason='Событие старше двух суток',updated_at=?
            WHERE status IN ('failed','pending') AND source_date<?",[$now,$this->now(-172800)]);
        if ($this->atLimit()) return null;
        $row = $this->query("SELECT * FROM news_queue WHERE status IN ('pending','failed') AND next_attempt<=?
            ORDER BY next_attempt,source_date DESC,id LIMIT 1",[$now])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $lease = bin2hex(random_bytes(16));
        $changed = $this->query("UPDATE news_queue SET status='processing',attempts=attempts+1,lease=?,reason='',
            next_attempt=?,updated_at=? WHERE id=? AND status IN ('pending','failed') AND next_attempt<=?",
            [$lease,$this->now(600),$now,$row['id'],$now]);
        if ($changed->rowCount()!==1) return null;
        $source = array_intersect_key($row, array_flip(['source_name','source_title','source_url','source_text','source_date']));
        $source['source_date'] = News::date($source['source_date'])->format(DATE_ATOM);
        $source['source_links'] = json_decode($row['source_links'],true,32,JSON_THROW_ON_ERROR);
        return ['id'=>(int)$row['id'],'lease'=>$lease,'input'=>['source'=>$source,'recent'=>array_column($this->recent(),'title')]];
    }

    private function transition(int $id, string $status, string $reason='', int $delay=0): array
    {
        $this->query('UPDATE news_queue SET status=?,reason=?,lease=NULL,next_attempt=?,updated_at=? WHERE id=?',
            [$status,$reason,$this->now($delay),$this->now(),$id]);
        return ['id'=>$id,'status'=>$status];
    }

    public function finish(int $id, string $lease, ?array $answer): array
    {
        $this->db->beginTransaction();
        try {
            // Захват одной строки сериализует проверку лимита и выключателя с записью результата.
            $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FOR UPDATE' : '';
            $enabled = (bool)$this->query('SELECT enabled FROM news_settings WHERE id=1'.$lock)->fetchColumn();
            $row = $this->query("SELECT * FROM news_queue WHERE id=? AND status='processing' AND lease=?".$lock,[$id,$lease])
                ->fetch(PDO::FETCH_ASSOC);
            if (!$row) throw new LogicException('Задание уже завершено или передано другому процессу');
            if ($row['next_attempt'] <= $this->now()) {
                $out = $this->transition($id,'failed','Истекло время проверки');
            } elseif (!$enabled || $this->atLimit()) {
                $out = $this->transition($id,'pending','Выпуск отложен');
            } elseif ($row['source_date']<$this->now(-172800)) {
                $out = $this->transition($id,'skipped','Событие старше двух суток');
            } else {
                $row['source_links'] = json_decode($row['source_links'],true,32,JSON_THROW_ON_ERROR);
                try {
                    $article = NewsRules::evaluate($row, $answer ?? [], $this->recent());
                    if ($this->query('SELECT id FROM news_articles WHERE event_hash=?',[$article['eventHash']])->fetchColumn()) {
                        throw new DomainException('Повтор события из архива');
                    }
                    $now = $this->now();
                    $slug = NewsRules::slug($article['title'],$id);
                    $cover = NewsCover::make($article['category'],$article['title'],$now,$this->coverRoot);
                    $this->query("INSERT INTO news_articles (queue_id,event_hash,slug,category,title,`lead`,body,source_name,
                        source_url,document_url,source_date,published_at,modified_at,cover_url) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                        [$id,$article['eventHash'],$slug,$article['category'],$article['title'],$article['lead'],$article['body'],
                         $row['source_name'],$row['source_url'],$article['document'],$row['source_date'],$now,$now,$cover]);
                    $out = $this->transition($id,'published') + ['slug'=>$slug];
                } catch (DomainException|InvalidArgumentException $e) {
                    $out = $this->transition($id,'skipped',$e->getMessage());
                } catch (UnexpectedValueException $e) {
                    $delay = 1800 * (2 ** min(3,(int)$row['attempts']-1));
                    $out = $this->transition($id,'failed',$answer===null ? 'ChatGPT недоступен, запланирован повтор' : $e->getMessage(),$delay);
                }
            }
            $this->db->commit();
            return $out;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
