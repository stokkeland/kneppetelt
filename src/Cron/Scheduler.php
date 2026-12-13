<?php

declare(strict_types=1);

namespace Kneppetelt\Cron;

use Kneppetelt\Core\Database;
use Kneppetelt\Core\Logger;

/**
 * Runs maintenance tasks on their own schedules from a single crontab line:
 *
 *   * * * * * www-data php /var/www/kneppetelt/bin/kneppetelt cron
 *
 * A lock file stops overlapping runs. Each task's last run is kept in
 * `cron_state`. See docs/plan/07-operations.md ("Cron / maintenance").
 */
final class Scheduler
{
    /** @var array<string, array{minutes: int, run: callable(): string}> */
    private array $tasks = [];

    public function __construct(
        private readonly Database $db,
        private readonly Logger $logger,
        private readonly string $lockFile,
    ) {
    }

    /** @param callable(): string $run returns a short summary, e.g. "3 sent" */
    public function add(string $name, int $everyMinutes, callable $run): void
    {
        $this->tasks[$name] = ['minutes' => max(1, $everyMinutes), 'run' => $run];
    }

    /** @return array<string, array{minutes: int, run: callable(): string}> */
    public function tasks(): array
    {
        return $this->tasks;
    }

    /**
     * Runs every due task (or every task with $force). Returns per-task results,
     * or null if another run holds the lock.
     *
     * @return array<string, array{status: string, message: string}>|null
     */
    public function runDue(bool $force = false): ?array
    {
        $lock = fopen($this->lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }

        try {
            $last = [];
            foreach ($this->db->fetchAll('SELECT task, UNIX_TIMESTAMP(last_started_at) AS started FROM cron_state') as $row) {
                $last[(string) $row['task']] = $row['started'] === null ? null : (int) $row['started'];
            }

            $results = [];
            foreach ($this->tasks as $name => $task) {
                $started = $last[$name] ?? null;
                // A minute of slack, so a task "every 60 minutes" is not skipped
                // when cron starts a few seconds early.
                if ($force || $started === null || time() - $started >= $task['minutes'] * 60 - 30) {
                    $results[$name] = $this->runTask($name);
                }
            }

            return $results;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{status: string, message: string} */
    public function runTask(string $name): array
    {
        if (!isset($this->tasks[$name])) {
            throw new \InvalidArgumentException("Unknown cron task: {$name}");
        }

        $this->db->execute(
            'INSERT INTO cron_state (task, last_started_at) VALUES (?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE last_started_at = UTC_TIMESTAMP()',
            [$name],
        );

        try {
            $message = ($this->tasks[$name]['run'])();
            $status = 'ok';
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $status = 'failed';
            $this->logger->error('Cron task failed', ['task' => $name, 'error' => $message]);
        }

        $this->db->execute(
            'UPDATE cron_state SET last_finished_at = UTC_TIMESTAMP(), last_status = ?, last_message = ? WHERE task = ?',
            [$status, mb_substr($message, 0, 1000), $name],
        );

        return ['status' => $status, 'message' => $message];
    }

    /** @return list<array<string, mixed>> */
    public function state(): array
    {
        return $this->db->fetchAll('SELECT * FROM cron_state ORDER BY task');
    }
}
