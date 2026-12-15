<?php
declare(strict_types=1);

require_once __DIR__ . '/PublicationEditorialPackage.php';
require_once __DIR__ . '/../includes/seo-publication-registry.php';

/** Один согласованный комплект на публикацию и поколение. Все даты очереди в UTC. */
final class PublicationEditorial
{
    public const SUBMISSION_TERMS = '2026-12-15-submit-v2';
    private const PREVIOUS_TERMS = '2026-12-15-v1';
    public const STATUSES = [
        'queued', 'processing', 'review', 'waiting_consent', 'ready',
        'applied', 'failed', 'rolled_back', 'stale', 'skipped',
    ];
    private const SOURCE = "t.slug='article' AND p.source IN ('generator','upload')
        AND COALESCE(p.redirect_to_slug,'')='' AND COALESCE(p.slug,'')<>''";
    private const ARCHIVE_LIMIT = 50;
    private const MAX_ATTEMPTS = 4;
    // 0 — обычное задание, 1 — не удалось передать тело, 2 — одна попытка только по теме.
    private const TITLE_ONLY = 2;
    private const LEASE_SECONDS = 5400;
    private string $lock;
    private ?bool $available = null;

    public function __construct(private PDO $pdo)
    {
        $this->lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    }

    private function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private static function now(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Просмотры, оплата сертификата и дата модерации не инвалидируют подготовленный материал. */
    private static function fingerprint(array $publication): string
    {
        $version = [];
        foreach (['id','user_id','source','slug','publication_type_id','title','annotation',
                  'content','file_path','cover_image_url','cover_status','format_status'] as $name) {
            $version[$name] = isset($publication[$name]) ? (string)$publication[$name] : null;
        }
        return hash('sha256', self::json($version));
    }

    /** Допускает выкладку PHP перед миграцией. Другие ошибки БД не скрываются. */
    public function enabled(): bool
    {
        if ($this->available !== null) return $this->available;
        try {
            $this->query('SELECT s.id FROM publication_editorial_settings s, publication_editorial_jobs j,
                publication_editorial_consents c, publication_editorial_revisions r, publication_editorial_excluded e WHERE 1=0');
            return $this->available = (bool)$this->query('SELECT id FROM publication_editorial_settings WHERE id=1')->fetchColumn();
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table')) throw $e;
            return $this->available = false;
        }
    }

    /** Сериализуем короткие операции очереди. Генерация за пределами транзакции. */
    private function atomic(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $settings = $this->query('SELECT * FROM publication_editorial_settings WHERE id=1' . $this->lock)
                ->fetch(PDO::FETCH_ASSOC);
            if (!$settings) throw new LogicException('Нет настроек редактуры');
            $result = $fn($settings);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    public function state(): array
    {
        $row = $this->query('SELECT * FROM publication_editorial_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->query('SELECT status, COUNT(*) AS n FROM publication_editorial_jobs GROUP BY status') as $group) {
            $counts[$group['status']] = (int)$group['n'];
        }
        return [
            'mode' => $row['mode'], 'pilot_approved' => !empty($row['approved_pilot_hash']),
            'used_percent' => isset($row['used_percent']) ? (int)$row['used_percent'] : null,
            'reset_at' => isset($row['reset_at']) ? (int)$row['reset_at'] : null,
            'checked_at' => $row['checked_at'], 'counts' => $counts,
        ];
    }

    public function setMode(string $mode): void
    {
        $this->atomic(function ($settings) use ($mode) {
            $activeMode = empty($settings['approved_pilot_hash']) ? 'pilot' : 'running';
            if ($mode !== 'paused' && $mode !== $activeMode) {
                throw new LogicException('Режим недоступен на текущем этапе пилота');
            }
            $this->query('UPDATE publication_editorial_settings SET mode=?,activated_at=COALESCE(activated_at,?) WHERE id=1',
                [$mode, $mode === 'running' ? self::now() : null]);
        });
    }

    public function updateQuota(?int $percent, ?int $resetAt): void
    {
        if ($percent === null || $percent < 0 || $percent > 100 || !$resetAt || $resetAt < 1) {
            $percent = $resetAt = null;
        }
        $this->query('UPDATE publication_editorial_settings SET used_percent=?, reset_at=?, checked_at=? WHERE id=1',
            [$percent, $resetAt, self::now()]);
    }

    /** Условия отбора одинаковы при сканировании, выдаче и перед самой заменой. */
    private static function eligible(): string
    {
        $hidden = [];
        foreach (publicationSeoRegistry()['pages'] as $entry) {
            if (($entry['action'] ?? '') === 'HIDE_PENDING_ORIGINAL') $hidden[] = (int)$entry['id'];
        }
        return self::SOURCE . " AND p.status='published'" . ($hidden ? ' AND p.id NOT IN (' . implode(',', $hidden) . ')' : '');
    }

    public function discover(): int
    {
        return $this->atomic(function ($settings) {
            // Первый снимок под блокировкой settings включает только 50 последних загрузок.
            // Исключаем остальные ID архива навсегда. После запуска учитываем оба источника,
            // включая поступившие на модерацию до запуска и опубликованные позже.
            $first = $settings['archive_fixed_at'] === null;
            $eligible = self::eligible();
            // Закрепляем исключение даже для скрытых старых статей, если их откроют позднее.
            $scope = $first ? "t.slug='article' AND p.source IN ('generator','upload') AND p.status='published'" : $eligible;
            $articles = $this->query("SELECT p.id, CASE WHEN $eligible THEN p.source ELSE 'excluded' END
                FROM publications p
                JOIN publication_types t ON t.id=p.publication_type_id
                LEFT JOIN publication_editorial_jobs j ON j.publication_id=p.id
                LEFT JOIN publication_editorial_excluded e ON e.publication_id=p.id
                WHERE j.id IS NULL AND e.publication_id IS NULL AND $scope"
                . " ORDER BY p.published_at DESC,p.id DESC")->fetchAll(PDO::FETCH_KEY_PAIR);
            $ids = $excluded = [];
            foreach ($articles as $id => $source) {
                if ($first && ($source !== 'upload' || count($ids) >= self::ARCHIVE_LIMIT)) {
                    $excluded[] = $id;
                } else {
                    $ids[] = $id;
                }
            }
            if ($first) {
                foreach (array_chunk($excluded, 100) as $chunk) {
                    $values = implode(',', array_fill(0, count($chunk), '(?)'));
                    $this->query("INSERT INTO publication_editorial_excluded (publication_id) VALUES $values", $chunk);
                }
                $this->query('UPDATE publication_editorial_settings SET archive_fixed_at=? WHERE id=1', [self::now()]);
            }
            $total = 0;
            foreach (array_chunk($ids, 100) as $chunk) {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $total += $this->query("INSERT INTO publication_editorial_jobs (publication_id,user_id,next_attempt,updated_at)
                    SELECT p.id,p.user_id,?,? FROM publications p
                    JOIN publication_types t ON t.id=p.publication_type_id
                    WHERE p.id IN ($marks) AND " . self::eligible(), [self::now(), self::now(), ...$chunk])->rowCount();
            }
            return $total;
        });
    }

    private function publication(int $id, bool $lock = false): ?array
    {
        $row = $this->query('SELECT p.* FROM publications p JOIN publication_types t ON t.id=p.publication_type_id
            WHERE p.id=? AND ' . self::eligible() . ($lock ? $this->lock : ''), [$id])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Только при создании статьи с отмеченными условиями новой формы.
     * Гостевая подача относится к этому исходнику, без подписи от имени аккаунта по его email. */
    public function recordSubmission(int $publicationId, ?int $accountId): void
    {
        if (!$this->pdo->inTransaction()) throw new LogicException('Нужна транзакция подачи статьи');
        if (!$this->enabled()) return;
        $p = $this->query("SELECT p.* FROM publications p JOIN publication_types t ON t.id=p.publication_type_id
            WHERE p.id=? AND p.status IN ('pending','published') AND " . self::SOURCE . "
            AND NOT EXISTS (SELECT 1 FROM publication_editorial_jobs j WHERE j.publication_id=p.id)",
            [$publicationId])->fetch(PDO::FETCH_ASSOC);
        if (!$p || ($accountId !== null && $accountId !== (int)$p['user_id'])) return;
        $this->query("INSERT INTO publication_editorial_consents
            (publication_id,user_id,terms_version,generation,input_hash,package_hash,accepted_at)
            VALUES (?,?,?,0,?,'',?)", [$publicationId, $accountId ?? 0, self::SUBMISSION_TERMS, self::fingerprint($p), self::now()]);
    }

    private function submittedForEditing(array $job): bool
    {
        return (bool)$this->query("SELECT 1 FROM publication_editorial_consents
            WHERE publication_id=? AND generation=0 AND input_hash=? AND
                ((terms_version=? AND user_id IN (0,?)) OR (terms_version=? AND user_id=?)) LIMIT 1",
            [$job['publication_id'], $job['input_hash'], self::SUBMISSION_TERMS, $job['user_id'],
             self::PREVIOUS_TERMS, $job['user_id']])->fetchColumn();
    }

    private const JOBS = "SELECT j.id, j.publication_id, j.status, j.error, j.package_hash, j.updated_at,
        j.is_pilot, j.filtered_input, j.generation, j.input_hash, j.attempts, j.next_attempt, p.title,
        CASE WHEN j.user_id=p.user_id AND p.status='published' THEN j.user_id ELSE 0 END AS user_id
        FROM publication_editorial_jobs j JOIN publications p ON p.id=j.publication_id";

    public function listJobs(int $limit, int $offset, string $status = ''): array
    {
        $limit = min(200, max(1, $limit));
        $offset = max(0, $offset);
        $filter = $status !== '' ? ' WHERE j.status=?' : '';
        return $this->query(self::JOBS . $filter . " ORDER BY j.updated_at DESC, j.id DESC LIMIT $limit OFFSET $offset",
            $filter ? [$status] : [])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getJob(int $id): array
    {
        $row = $this->query(self::JOBS . ' WHERE j.id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new OutOfBoundsException('Задание не найдено');
        return $row;
    }

    public function byPublication(int $publicationId): ?array
    {
        $row = $this->query(self::JOBS . ' WHERE j.publication_id=?', [$publicationId])
            ->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Однократный перевод прежних ожиданий в новый процесс. Не одобряет старые комплекты. */
    public function resumeAutomatic(?string $expectedHash = null): array
    {
        return $this->atomic(function ($settings) use ($expectedHash) {
            if (!$settings['approved_pilot_hash'] || $settings['mode'] !== 'running') {
                throw new LogicException('Очередь не запущена');
            }
            $rows = $this->query("SELECT j.id,j.publication_id,j.user_id,j.status,j.generation,j.input_hash,j.package_hash
                FROM publication_editorial_jobs j WHERE j.is_pilot=0 AND j.generation=1
                  AND j.status IN ('review','waiting_consent') ORDER BY j.id" . $this->lock)->fetchAll(PDO::FETCH_ASSOC);
            $valid = [];
            foreach ($rows as $j) {
                if ($this->matches($j, $this->publication((int)$j['publication_id'], $expectedHash !== null))) {
                    $valid[] = $j;
                }
            }
            $hash = hash('sha256', self::json($valid));
            if ($expectedHash !== null) {
                if (!$valid || !hash_equals($hash, $expectedHash)) throw new LogicException('Состав очереди изменился');
                foreach ($valid as $j) {
                    // Сохраняем input_hash при возврате. Смена оригинала после проверки остановит выдачу.
                    $this->query("UPDATE publication_editorial_jobs SET generation=generation+1,attempts=0,package_hash=''
                        WHERE id=?", [$j['id']]);
                    $this->transition((int)$j['id'], 'queued');
                }
            }
            return ['eligible'=>count($valid), 'excluded'=>count($rows)-count($valid), 'sha256'=>$hash,
                'queued'=>$expectedHash === null ? 0 : count($valid)];
        });
    }

    /** Одна попытка с минимальными данными для пропущенных работ. Никаких старых текстов и кадров. */
    public function retryTopics(): int
    {
        return $this->atomic(function ($settings) {
            if ($settings['mode'] !== 'running' || !$settings['approved_pilot_hash']) return 0;
            $ids = $this->query("SELECT id FROM publication_editorial_jobs
                WHERE status='skipped' AND is_pilot=0 AND filtered_input<>? AND input_hash<>''
                ORDER BY updated_at,id LIMIT 10" . $this->lock, [self::TITLE_ONLY])->fetchAll(PDO::FETCH_COLUMN);
            $total = 0;
            foreach ($ids as $id) {
                $job = $this->getJob((int)$id);
                $p = $this->publication((int)$job['publication_id'], true);
                if (!$this->matches($job, $p)) {
                    $this->transition((int)$id, 'stale', 'Публикация изменилась');
                    continue;
                }
                $this->query("UPDATE publication_editorial_jobs SET generation=generation+1, attempts=0,
                    package_hash='', filtered_input=? WHERE id=?", [self::TITLE_ONLY, $id]);
                $this->transition((int)$id, 'queued');
                $total++;
            }
            return $total;
        });
    }

    public function claim(?int $pilotPublicationId = null): ?array
    {
        return $this->atomic(function ($settings) use ($pilotPublicationId) {
            $pilot = $pilotPublicationId !== null;
            if ($settings['mode'] !== ($pilot ? 'pilot' : 'running')
                || $pilot !== empty($settings['approved_pilot_hash'])
                || $settings['used_percent'] === null || (int)$settings['used_percent'] >= 70
                || (int)$settings['reset_at'] <= time() || $settings['checked_at'] < self::now(-900)) return null;

            $now = self::now();
            $this->query("UPDATE publication_editorial_jobs SET lease=NULL, updated_at=?, error='Задание прервано',
                status=CASE WHEN attempts>=? THEN 'failed' ELSE 'queued' END
                WHERE status='processing' AND next_attempt<=?", [$now, self::MAX_ATTEMPTS, $now]);
            if ($this->query("SELECT id FROM publication_editorial_jobs WHERE status='processing' LIMIT 1")->fetchColumn()) {
                return null;
            }
            if ($pilot && $this->query("SELECT id FROM publication_editorial_jobs WHERE is_pilot=1
                AND publication_id<>? AND (status='queued' OR (status='review' AND package_hash<>'')) LIMIT 1", [$pilotPublicationId])->fetchColumn()) {
                throw new LogicException('Сначала завершите проверку выбранного пилота');
            }

            $row = $this->query("SELECT j.id FROM publication_editorial_jobs j
                JOIN publications p ON p.id=j.publication_id AND p.user_id=j.user_id
                JOIN publication_types t ON t.id=p.publication_type_id
                WHERE j.status='queued' AND j.next_attempt<=? AND " . self::eligible()
                . ($pilot ? ' AND p.id=?' : '') . ' ORDER BY p.published_at DESC,p.id DESC LIMIT 1',
                $pilot ? [$now, $pilotPublicationId] : [$now])->fetchColumn();
            if (!$row) return null;
            $jobId = (int)$row;
            $job = $this->getJob($jobId);
            $p = $this->publication((int)$job['publication_id'], true);
            if (!$this->matches($job, $p)) {
                $this->transition($jobId, 'stale', 'Публикация изменилась');
                return null;
            }
            $author = $this->query('SELECT full_name AS author_name, organization AS author_organization
                FROM users WHERE id=?', [$p['user_id']])->fetch(PDO::FETCH_ASSOC);
            if (!$author) throw new LogicException('Сведения для обезличивания отсутствуют');
            $lease = bin2hex(random_bytes(16));
            $titleOnly = !$pilot && (int)$job['filtered_input'] === self::TITLE_ONLY;
            $this->query("UPDATE publication_editorial_jobs SET status='processing', input_hash=?, is_pilot=?, filtered_input=?,
                lease=?, next_attempt=?, attempts=attempts+1, error='', updated_at=? WHERE id=?",
                [self::fingerprint($p), (int)$pilot, $titleOnly ? self::TITLE_ONLY : 0, $lease, self::now(self::LEASE_SECONDS), $now, $jobId]);
            $claimed = $this->getJob($jobId);
            return $claimed + ['lease' => $lease, 'publication' => $p + $author,
                'companion' => !$pilot && ($titleOnly || !$this->submittedForEditing($claimed)),
                'title_only' => $titleOnly];
        });
    }

    private function matches(array $job, ?array $p): bool
    {
        return $p && (int)$job['user_id'] === (int)$p['user_id']
            && ($job['input_hash'] === '' || hash_equals($job['input_hash'], self::fingerprint($p)));
    }

    private function leased(int $jobId, string $lease): array
    {
        if (!$this->query("SELECT id FROM publication_editorial_jobs WHERE id=? AND status='processing'
            AND lease=? AND next_attempt>?" . $this->lock, [$jobId, $lease, self::now()])->fetchColumn()) {
            throw new LogicException('Задание уже завершено или срок обработки истёк');
        }
        return $this->getJob($jobId);
    }

    private function transition(int $id, string $status, string $error = '', ?string $next = null): void
    {
        $this->query('UPDATE publication_editorial_jobs SET status=?,error=?,lease=NULL,next_attempt=?,updated_at=? WHERE id=?',
            [$status, $error, $next ?? self::now(), self::now(), $id]);
    }

    /** Обезличивание на сайте нельзя отменить ответом с VPS. */
    public function markFiltered(int $id, string $lease): void
    {
        $this->atomic(function () use ($id, $lease) {
            $this->leased($id, $lease);
            $this->query('UPDATE publication_editorial_jobs SET filtered_input=1 WHERE id=?', [$id]);
        });
    }

    public function defer(int $jobId, string $lease, int $untilUnix): void
    {
        $this->atomic(function () use ($jobId, $lease, $untilUnix) {
            $this->leased($jobId, $lease);
            $this->query('UPDATE publication_editorial_jobs SET attempts=attempts-1 WHERE id=?', [$jobId]);
            $this->transition($jobId, 'queued', 'Пауза по лимиту подписки', gmdate('Y-m-d H:i:s', $untilUnix));
        });
    }

    public function fail(int $jobId, string $lease, string $reason, bool $retry): void
    {
        $this->atomic(function () use ($jobId, $lease, $reason, $retry) {
            $job = $this->leased($jobId, $lease);
            $attempts = (int)$job['attempts'];
            $status = !$retry ? ($job['is_pilot'] ? 'review' : 'skipped')
                : ($attempts < self::MAX_ATTEMPTS ? 'queued' : 'failed');
            $message = trim(preg_split('/[\r\n]/', $reason, 2)[0] ?? '');
            if (!$message || !preg_match('/^[\p{Cyrillic}a-z0-9 ,.…:;–()«»!_-]{1,300}$/iuD', $message)
                || preg_match('/token|password|api[ _-]?key|secret|sk-|bearer|[a-z0-9]{24}/i', $message)) {
                $message = 'Ошибка обработки. Требуется проверка';
            }
            $this->transition($jobId, $status, $message, self::now(300 * 2 ** ($attempts - 1)));
        });
    }

    public function retry(int $jobId, ?int $expectedGeneration = null, ?string $expectedStatus = null): void
    {
        $this->atomic(function ($settings) use ($jobId, $expectedGeneration, $expectedStatus) {
            $job = $this->getJob($jobId);
            if (($expectedGeneration !== null && (int)$job['generation'] !== $expectedGeneration)
                || ($expectedStatus !== null && $job['status'] !== $expectedStatus)
                || in_array($job['status'], ['processing','applied'], true) || !$job['user_id']
                || !$this->publication((int)$job['publication_id'], true)) {
                throw new LogicException('Повторная обработка сейчас невозможна');
            }
            // До первого запуска серии согласован должен быть именно действующий пилот.
            if ($job['is_pilot'] && !$settings['activated_at']) {
                $this->query('UPDATE publication_editorial_settings SET approved_pilot_hash=NULL WHERE id=1');
            }
            $this->query("UPDATE publication_editorial_jobs SET generation=generation+1, attempts=0,
                package_hash='',input_hash='' WHERE id=?", [$jobId]);
            $this->transition($jobId, 'queued');
        });
    }

    public function complete(int $jobId, string $lease, array $package): void
    {
        $this->atomic(function () use ($jobId, $lease, $package) {
            $job = $this->leased($jobId, $lease);
            $p = $this->publication((int)$job['publication_id'], true);
            if (!$this->matches($job, $p)) {
                $this->transition($jobId, 'stale', 'Публикация изменилась во время редактуры');
                return;
            }
            PublicationEditorialPackage::verify($package, (int)$p['id']);
            $isFeature = !empty($package['companion']);
            $needsFeature = $job['filtered_input'] || !$this->submittedForEditing($job);
            $ready = !$job['is_pilot'] && $package['passed'] && $isFeature === $needsFeature;
            $this->query('INSERT INTO publication_editorial_revisions
                (job_id,generation,input_hash,package_hash,original,package,created_at,approved_at)
                VALUES (?,?,?,?,?,?,?,?)',
                [$jobId, $job['generation'], $job['input_hash'], $package['hash'], (string)$p['content'],
                self::json($package), self::now(), $ready ? self::now() : null]);
            $this->query('UPDATE publication_editorial_jobs SET package_hash=? WHERE id=?', [$package['hash'], $jobId]);
            $status = $ready ? 'ready' : ($job['is_pilot'] ? 'review' : 'skipped');
            $this->transition($jobId, $status, $status !== 'skipped' ? '' :
                ($package['passed'] ? 'Не совпал вид материала' : 'Автоматическая проверка не пройдена. Исходник сохранён.'));
        });
    }

    private function revision(array $job, ?string $expectedHash = null): array
    {
        if (!$job['user_id'] || !$job['package_hash']
            || ($expectedHash !== null && !hash_equals($job['package_hash'], $expectedHash))) {
            throw new LogicException('Нет доступа к редакции или версия изменилась');
        }
        $r = $this->query('SELECT * FROM publication_editorial_revisions WHERE job_id=? AND generation=?',
            [$job['id'], $job['generation']])->fetch(PDO::FETCH_ASSOC);
        if (!$r || !hash_equals($job['package_hash'], $r['package_hash']) || !hash_equals($job['input_hash'], $r['input_hash'])) {
            throw new LogicException('Редакция не соответствует заданию');
        }
        $r['package'] = json_decode($r['package'], true, 64, JSON_THROW_ON_ERROR);
        PublicationEditorialPackage::verify($r['package'], (int)$job['publication_id']);
        if (!hash_equals($job['package_hash'], $r['package']['hash'])) {
            throw new LogicException('Хеш редакции не совпадает');
        }
        return $r;
    }

    /** Публичная проекция. Не отдаём журнал проверок, исходник, снимок строки или данные учётной записи. */
    public function companion(array $publication): ?array
    {
        if (($publication['status'] ?? '') !== 'published' || empty($publication['cover_image_url'])) return null;
        $r = $this->query("SELECT r.package,j.package_hash FROM publication_editorial_jobs j
            JOIN publication_editorial_revisions r ON r.job_id=j.id AND r.generation=j.generation
                AND r.package_hash=j.package_hash AND r.input_hash=j.input_hash
            WHERE j.publication_id=? AND j.user_id=? AND j.status='applied' AND r.output_hash=?
                AND r.applied_at IS NOT NULL AND r.rolled_back_at IS NULL",
            [$publication['id'], $publication['user_id'], self::fingerprint($publication)])->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $package = json_decode($r['package'], true, 64, JSON_THROW_ON_ERROR);
        if (empty($package['companion']) || empty($package['passed'])
            || $package['cover'] !== $publication['cover_image_url'] || !hash_equals($r['package_hash'], $package['hash'])) return null;
        PublicationEditorialPackage::verify($package, (int)$publication['id']);
        return array_intersect_key($package, array_flip(['heading','annotation','html','cover','cover_alt']));
    }

    /** Повторно используем только проверяемые кадры предыдущего комплекта этой же статьи. */
    public function previousImages(array $job): array
    {
        if ($job['generation'] <= 1) return [];
        $r = $this->query("SELECT package, package_hash FROM publication_editorial_revisions WHERE job_id=?
            AND generation=? AND input_hash=? AND applied_at IS NULL AND rolled_back_at IS NULL",
            [$job['id'], $job['generation'] - 1, $job['input_hash']])->fetch(PDO::FETCH_ASSOC);
        if (!$r) return [];
        $package = json_decode($r['package'], true, 64, JSON_THROW_ON_ERROR);
        PublicationEditorialPackage::verify($package, (int)$job['publication_id']);
        if (!hash_equals($r['package_hash'], $package['hash'])) throw new LogicException('Подмена комплекта');
        return ['cover' => $package['cover_data'], 'inline' => $package['inline_data']];
    }

    public function preview(int $jobId): array
    {
        $r = $this->revision($this->getJob($jobId));
        return ['original' => $r['original']] + array_intersect_key($r['package'],
            array_flip(['html','annotation','cover','inline','cover_alt','inline_alt','review','companion','heading']));
    }

    public function image(int $jobId, string $role): string
    {
        if (!in_array($role, ['cover','inline'], true)) throw new InvalidArgumentException('Неизвестный тип изображения');
        $r = $this->revision($this->getJob($jobId));
        $bytes = base64_decode($r['package'][$role . '_data'], true);
        if (!$bytes) throw new UnexpectedValueException('Изображение повреждено');
        return $bytes;
    }

    /** Пилот, согласованный до запуска, может не входить в выбранные 50 загрузок.
     * Проверяем его на сайте, не создавая задания или публичной версии. */
    public function referencePilot(int $id, string $slug, string $originalHash, array $result,
                                   string $approvedHash, bool $apply = false): void
    {
        $this->atomic(function ($settings) use ($id, $slug, $originalHash, $result, $approvedHash, $apply) {
            $row = $this->publication($id, true);
            if (!$row || $row['slug'] !== $slug || $row['source'] !== 'generator'
                || !hash_equals(hash('sha256', (string)$row['content']), $originalHash)
                || $settings['mode'] !== 'pilot' || $settings['activated_at'] || !$settings['archive_fixed_at']
                || ($settings['approved_pilot_hash'] && !hash_equals($settings['approved_pilot_hash'], $approvedHash))
                || !$this->query('SELECT publication_id FROM publication_editorial_excluded WHERE publication_id=?', [$id])->fetchColumn()
                || $this->query('SELECT id FROM publication_editorial_jobs WHERE is_pilot=1 OR publication_id=? LIMIT 1', [$id])->fetchColumn()) {
                throw new LogicException('Проверьте границы очереди и версию образца');
            }
            $author = $this->query('SELECT full_name author_name, organization author_organization FROM users WHERE id=?',
                [$row['user_id']])->fetch(PDO::FETCH_ASSOC);
            if (!$author) throw new LogicException('Автор не найден');
            $package = PublicationEditorialPackage::prepare(['id' => $id] + $author, $result);
            PublicationEditorialPackage::verify($package, $id);
            if (!hash_equals($package['hash'], $approvedHash)) throw new LogicException('Изменился согласованный образец');
            if ($apply) {
                $this->query('UPDATE publication_editorial_settings SET approved_pilot_hash=? WHERE id=1', [$approvedHash]);
            }
        });
    }

    public function approve(int $jobId, string $packageHash): void
    {
        $this->atomic(function () use ($jobId, $packageHash) {
            $job = $this->getJob($jobId);
            if (!$job['is_pilot'] || $job['status'] !== 'review') throw new LogicException('Пилот не ожидает проверки');
            $this->revision($job, $packageHash);
            if (!$this->matches($job, $this->publication((int)$job['publication_id'], true))) {
                $this->transition($jobId, 'stale', 'Исходная статья изменилась');
                return;
            }
            $this->query('UPDATE publication_editorial_revisions SET approved_at=? WHERE job_id=? AND generation=?',
                [self::now(), $jobId, $job['generation']]);
            if ($job['is_pilot']) {
                $this->query('UPDATE publication_editorial_settings SET approved_pilot_hash=? WHERE id=1', [$packageHash]);
            }
            $this->transition($jobId, 'ready');
        });
    }

    /** Каждая версия в своей транзакции. */
    public function applyReady(int $limit = 5, bool $dryRun = false): int
    {
        $limit = max(1, min(50, $limit));
        $ids = $this->query("SELECT id FROM publication_editorial_jobs WHERE status='ready'
            ORDER BY updated_at,id LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
        $count = 0;
        foreach ($ids as $id) {
            try {
                $count += (int)$this->applyOne((int)$id, $dryRun);
            } catch (Throwable $e) {
                if ($dryRun || $e instanceof PDOException) throw $e;
                error_log('Ошибка выпуска редакции #' . (int)$id . ' (' . get_class($e) . ')');
                $this->query("UPDATE publication_editorial_jobs SET status='failed',
                    error='Проверить комплект и запись изображений', updated_at=? WHERE id=? AND status='ready'",
                    [self::now(), $id]);
            }
        }
        return $count;
    }

    private function applyOne(int $id, bool $dryRun): bool
    {
        return $this->atomic(function ($settings) use ($id, $dryRun) {
            if ($settings['mode'] !== 'running' || !$settings['approved_pilot_hash']) return false;
            $job = $this->getJob($id);
            if ($job['status'] !== 'ready') return false;
            $p = $this->publication((int)$job['publication_id'], true);
            if (!$this->matches($job, $p)) {
                if (!$dryRun) $this->transition($id, 'stale', 'Публикация изменилась перед записью');
                return false;
            }
            $r = $this->revision($job);
            if (!$r['approved_at'] || $r['applied_at']) throw new LogicException('Неверное состояние редакции');
            $package = $r['package'];
            $isFeature = !empty($package['companion']);
            if (!$job['is_pilot'] && (!$package['passed']
                || $isFeature !== ($job['filtered_input'] || !$this->submittedForEditing($job)))) {
                if (!$dryRun) $this->transition($id, 'skipped', 'Условия выпуска изменились. Исходник сохранён.');
                return false;
            }
            if ($dryRun) return true;
            // У отдельного практикума собственный текст в revisions. Для карточек меняется обложка.
            $next = array_replace($p, ['cover_image_url' => $package['cover'], 'cover_status' => 'done']);
            if (!$isFeature) {
                $next['content'] = $package['html'];
                $next['annotation'] = $package['annotation'];
                $next['format_status'] = 'done';
            }
            $this->query('UPDATE publication_editorial_revisions SET backup_json=?, output_hash=?, applied_at=?
                WHERE job_id=? AND generation=?', [self::json($p), self::fingerprint($next), self::now(), $id, $job['generation']]);
            PublicationEditorialPackage::publish($package);
            $this->writeFields($next, $isFeature);
            $this->transition($id, 'applied');
            return true;
        });
    }

    private function writeFields(array $p, bool $coverOnly): void
    {
        if ($coverOnly) {
            $written = $this->query("UPDATE publications SET cover_image_url=?, cover_status=?
                WHERE id=? AND slug=? AND user_id=? AND status='published'",
                [$p['cover_image_url'], $p['cover_status'], $p['id'], $p['slug'], $p['user_id']]);
        } else {
            // MySQL вычисляет присваивания слева направо. Сначала сохраняем исходное содержимое.
            $written = $this->query("UPDATE publications SET content_original=COALESCE(NULLIF(content_original,''),content),
                content=?, annotation=?, cover_image_url=?, cover_status=?, format_status=?
                WHERE id=? AND slug=? AND user_id=? AND status='published'",
                [$p['content'], $p['annotation'], $p['cover_image_url'], $p['cover_status'], $p['format_status'],
                 $p['id'], $p['slug'], $p['user_id']]);
        }
        if ($written->rowCount() !== 1) throw new RuntimeException('Обновление не затронуло ровно одну статью');
        $stored = $this->publication((int)$p['id'], true);
        if (!$stored || !hash_equals(self::fingerprint($p), self::fingerprint($stored))) {
            throw new RuntimeException('Обновление публикации не подтверждено');
        }
    }

    public function rollback(int $jobId, string $packageHash): void
    {
        $this->atomic(function () use ($jobId, $packageHash) {
            $job = $this->getJob($jobId);
            if ($job['status'] !== 'applied' || !$job['user_id'] || !hash_equals($job['package_hash'], $packageHash)) {
                throw new LogicException('Откат этой версии невозможен');
            }
            // Откат не зависит от доступности новых изображений и валидатора новой версии.
            $r = $this->query('SELECT backup_json, output_hash FROM publication_editorial_revisions
                WHERE job_id=? AND generation=? AND package_hash=? AND rolled_back_at IS NULL',
                [$jobId, $job['generation'], $packageHash])->fetch(PDO::FETCH_ASSOC);
            $p = $this->publication((int)$job['publication_id'], true);
            if (!$r || !$p || !hash_equals($r['output_hash'], self::fingerprint($p))) {
                throw new LogicException('После выпуска статья изменилась. Откат остановлен');
            }
            $backup = json_decode($r['backup_json'], true, 64, JSON_THROW_ON_ERROR);
            if (!$this->matches($job, $backup)) throw new LogicException('Резервная копия не соответствует исходной версии');
            $coverOnly = $p['content'] === $backup['content'] && $p['annotation'] === $backup['annotation']
                && $p['format_status'] === $backup['format_status'];
            $this->writeFields($backup, $coverOnly);
            $this->query('UPDATE publication_editorial_revisions SET rolled_back_at=? WHERE job_id=? AND generation=?',
                [self::now(), $jobId, $job['generation']]);
            $this->transition($jobId, 'rolled_back');
        });
    }
}
