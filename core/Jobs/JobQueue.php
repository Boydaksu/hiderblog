<?php

declare(strict_types=1);

namespace Core\Jobs;

use Core\Database;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Durable, database-backed job queue for work that should not run inside a page request.
 *
 * Delivery is at-least-once: a job whose worker dies is picked up again when its lease expires,
 * so handlers must be idempotent (or record their own progress).
 *
 * Handlers: fn(array $payload, JobContext $ctx): mixed
 *   - return normally          → job done
 *   - return JobQueue::again() → save the new payload/progress and run again (chunked work)
 *   - throw                    → retried with exponential backoff, "dead" after max_attempts
 *
 * Workers: `work()` from cron (CLI or bounded pseudo-cron) and `runOne()` for an admin page that
 * drives a specific long job forward in short steps.
 */
final class JobQueue
{
    public const string QUEUED = 'queued';
    public const string RUNNING = 'running';
    public const string DONE = 'done';
    public const string DEAD = 'dead';

    /**
     * A claim is held for the run's time budget plus this margin. A worker that dies (out of
     * memory, max_execution_time) frees its job within about a minute instead of five.
     */
    private const int LEASE_MARGIN_SECONDS = 60;
    private const int MAX_BACKOFF_SECONDS = 3600;

    /** @var array<string, callable(array<string, mixed>, JobContext): mixed> */
    private array $handlers = [];

    private readonly string $workerId;

    /** @var (callable(): int)|null */
    private $clock;

    public function __construct(private readonly Database $db, ?callable $clock = null)
    {
        $this->workerId = substr(gethostname() ?: 'host', 0, 40) . ':' . getmypid() . ':' . bin2hex(random_bytes(3));
        $this->clock = $clock;
    }

    /**
     * @param callable(array<string, mixed>, JobContext): mixed $handler
     */
    public function registerHandler(string $type, callable $handler): void
    {
        $this->handlers[$type] = $handler;
    }

    public function hasHandler(string $type): bool
    {
        return isset($this->handlers[$type]);
    }

    /**
     * @param array<string, mixed> $payload
     * @param string|null $idempotencyKey Same key → same job (returns the existing id).
     */
    public function enqueue(string $type, array $payload = [], ?int $availableAt = null, int $maxAttempts = 5, ?string $idempotencyKey = null): int
    {
        if ($type === '' || strlen($type) > 64) {
            throw new InvalidArgumentException('Invalid job type.');
        }

        if ($idempotencyKey !== null) {
            $existing = $this->db->fetchColumn('SELECT id FROM jobs WHERE idempotency_key = ?', [$idempotencyKey]);
            if ($existing !== false) {
                return (int) $existing;
            }
        }

        $now = $this->sqlTime($this->now());

        return $this->db->insert('jobs', [
            'type' => $type,
            'payload' => self::encode($payload),
            'status' => self::QUEUED,
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'available_at' => $this->sqlTime($availableAt ?? $this->now()),
            'idempotency_key' => $idempotencyKey,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Marker a handler returns to be called again with an updated payload.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $progress shown in the admin UI
     */
    public static function again(array $payload, ?array $progress = null): JobContinuation
    {
        return new JobContinuation($payload, $progress);
    }

    /**
     * Runs due jobs until the time budget or job count is used up.
     *
     * @return array{ran: int, done: int, continued: int, failed: int, dead: int}
     */
    public function work(int $maxJobs = 20, float $timeBudgetMs = 20_000.0): array
    {
        $start = hrtime(true);
        $stats = ['ran' => 0, 'done' => 0, 'continued' => 0, 'failed' => 0, 'dead' => 0];

        while ($stats['ran'] < $maxJobs) {
            $remainingMs = $timeBudgetMs - (hrtime(true) - $start) / 1_000_000;
            if ($remainingMs <= 0) {
                break;
            }
            $job = $this->claimNext($remainingMs);
            if ($job === null) {
                break;
            }
            $outcome = $this->execute($job, $remainingMs);
            $stats['ran']++;
            $stats[$outcome]++;
        }

        return $stats;
    }

    /**
     * Claims and runs one specific job (e.g. the import the admin is watching).
     *
     * @return array{outcome: string, job: array<string, mixed>|null}
     */
    public function runOne(int $id, float $timeBudgetMs = 8_000.0): array
    {
        $job = $this->claim($id, $timeBudgetMs);
        if ($job === null) {
            return ['outcome' => 'not_claimed', 'job' => $this->find($id)];
        }
        $outcome = $this->execute($job, $timeBudgetMs);

        return ['outcome' => $outcome, 'job' => $this->find($id)];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT * FROM jobs WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $row['payload'] = self::decode((string) $row['payload']);
        $row['progress'] = $row['progress'] !== null ? self::decode((string) $row['progress']) : null;

        return $row;
    }

    /**
     * Newest queued or running job of a type (e.g. to resume a scan instead of starting twice).
     *
     * @return array<string, mixed>|null
     */
    public function activeOfType(string $type): ?array
    {
        $id = $this->db->fetchColumn(
            'SELECT id FROM jobs WHERE type = ? AND status IN (?, ?) ORDER BY id DESC LIMIT 1',
            [$type, self::QUEUED, self::RUNNING],
        );

        return $id !== false && $id !== null ? $this->find((int) $id) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(?string $status = null, int $limit = 50): array
    {
        $q = $this->db->table('jobs')->select('id', 'type', 'status', 'attempts', 'max_attempts', 'available_at', 'last_error', 'progress', 'created_at', 'finished_at');
        if ($status !== null) {
            $q->where('status', $status);
        }

        return array_map(static function (array $r): array {
            $r['progress'] = $r['progress'] !== null ? self::decode((string) $r['progress']) : null;

            return $r;
        }, $q->orderBy('id', 'DESC')->limit(max(1, min(200, $limit)))->get());
    }

    /**
     * @return array<string, int> status => count
     */
    public function stats(): array
    {
        $out = [self::QUEUED => 0, self::RUNNING => 0, self::DONE => 0, self::DEAD => 0];
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS n FROM jobs GROUP BY status') as $row) {
            $out[(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /** Puts a dead job back in the queue with a fresh attempt budget. */
    public function retry(int $id): bool
    {
        $now = $this->sqlTime($this->now());

        return $this->db->execute(
            'UPDATE jobs SET status = ?, attempts = 0, available_at = ?, locked_until = NULL, locked_by = NULL, updated_at = ? WHERE id = ? AND status = ?',
            [self::QUEUED, $now, $now, $id, self::DEAD],
        ) === 1;
    }

    /** Deletes finished jobs older than the given age, and dead ones after 30 days (kept that long for a look). */
    public function purgeFinished(int $olderThanSeconds = 7 * 86400): int
    {
        return $this->db->execute(
            'DELETE FROM jobs WHERE (status = ? AND finished_at < ?) OR (status = ? AND finished_at < ?)',
            [
                self::DONE,
                $this->sqlTime($this->now() - $olderThanSeconds),
                self::DEAD,
                $this->sqlTime($this->now() - max($olderThanSeconds, 30 * 86400)),
            ],
        );
    }

    /**
     * @param array<string, mixed> $job
     */
    private function execute(array $job, float $budgetMs): string
    {
        $id = (int) $job['id'];
        $type = (string) $job['type'];
        $now = $this->now();

        $handler = $this->handlers[$type] ?? null;
        if ($handler === null) {
            // Unknown type (module switched off, code removed): park it without burning attempts.
            $this->db->execute(
                'UPDATE jobs SET status = ?, locked_until = NULL, locked_by = NULL, available_at = ?, last_error = ?, updated_at = ? WHERE id = ?',
                [self::QUEUED, $this->sqlTime($now + 3600), 'İşleyici kayıtlı değil: ' . $type, $this->sqlTime($now), $id],
            );

            return 'failed';
        }

        if ((int) $job['attempts'] >= (int) $job['max_attempts']) {
            $this->db->execute(
                'UPDATE jobs SET status = ?, locked_until = NULL, locked_by = NULL, last_error = ?, updated_at = ?, finished_at = ? WHERE id = ? AND locked_by = ?',
                [self::DEAD, 'İş yarıda kesildi (bellek ya da süre sınırı); deneme hakkı bitti.', $this->sqlTime($now), $this->sqlTime($now), $id, $this->workerId],
            );

            return 'dead';
        }

        $ctx = new JobContext($id, (int) $job['attempts'] + 1, microtime(true) + max(0.5, $budgetMs / 1000));

        try {
            $result = $handler(self::decode((string) $job['payload']), $ctx);
        } catch (Throwable $e) {
            $attempts = (int) $job['attempts'] + 1;
            $isDead = $attempts >= (int) $job['max_attempts'];
            $backoff = min(self::MAX_BACKOFF_SECONDS, 30 * (2 ** ($attempts - 1)));
            $this->db->execute(
                'UPDATE jobs SET status = ?, attempts = ?, available_at = ?, locked_until = NULL, locked_by = NULL, last_error = ?, updated_at = ?, finished_at = ? WHERE id = ? AND locked_by = ?',
                [
                    $isDead ? self::DEAD : self::QUEUED,
                    $attempts,
                    $this->sqlTime($now + $backoff),
                    mb_substr($e->getMessage(), 0, 2000),
                    $this->sqlTime($now),
                    $isDead ? $this->sqlTime($now) : null,
                    $id,
                    $this->workerId,
                ],
            );

            return $isDead ? 'dead' : 'failed';
        }

        if ($result instanceof JobContinuation) {
            $this->db->execute(
                'UPDATE jobs SET status = ?, payload = ?, progress = ?, available_at = ?, locked_until = NULL, locked_by = NULL, last_error = NULL, updated_at = ? WHERE id = ? AND locked_by = ?',
                [self::QUEUED, self::encode($result->payload), $result->progress !== null ? self::encode($result->progress) : null, $this->sqlTime($now), $this->sqlTime($now), $id, $this->workerId],
            );

            return 'continued';
        }

        $progress = is_array($result) ? self::encode($result) : null;
        $this->db->execute(
            'UPDATE jobs SET status = ?, progress = COALESCE(?, progress), locked_until = NULL, locked_by = NULL, last_error = NULL, updated_at = ?, finished_at = ? WHERE id = ? AND locked_by = ?',
            [self::DONE, $progress, $this->sqlTime($now), $this->sqlTime($now), $id, $this->workerId],
        );

        return 'done';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claimNext(float $budgetMs): ?array
    {
        $now = $this->sqlTime($this->now());
        // A few candidates, then claim one atomically; losing a race just tries the next.
        $candidates = $this->db->fetchAll(
            'SELECT id FROM jobs WHERE (status = ? AND available_at <= ?) OR (status = ? AND locked_until < ?) ORDER BY available_at, id LIMIT 5',
            [self::QUEUED, $now, self::RUNNING, $now],
        );
        foreach ($candidates as $c) {
            $job = $this->claim((int) $c['id'], $budgetMs);
            if ($job !== null) {
                return $job;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function claim(int $id, float $budgetMs): ?array
    {
        $nowTs = $this->now();
        $now = $this->sqlTime($nowTs);
        $lease = (int) ceil(max(0.0, $budgetMs) / 1000) + self::LEASE_MARGIN_SECONDS;
        // Taking over an expired 'running' job means its worker died mid-run (a fatal error never
        // reaches the catch in execute()): that counts as a failed attempt. `attempts` is assigned
        // first because MySQL evaluates SET left to right and must still see the old status.
        $claimed = $this->db->execute(
            'UPDATE jobs SET attempts = attempts + CASE WHEN status = ? THEN 1 ELSE 0 END,
                status = ?, locked_until = ?, locked_by = ?, updated_at = ?
             WHERE id = ? AND ((status = ? AND available_at <= ?) OR (status = ? AND locked_until < ?))',
            [self::RUNNING, self::RUNNING, $this->sqlTime($nowTs + $lease), $this->workerId, $now, $id, self::QUEUED, $now, self::RUNNING, $now],
        );

        return $claimed === 1 ? $this->db->fetchOne('SELECT * FROM jobs WHERE id = ?', [$id]) : null;
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    private function sqlTime(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): string
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new RuntimeException('Job payload could not be encoded.');
        }

        return $json;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }
}
