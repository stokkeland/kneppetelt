<?php

declare(strict_types=1);

namespace Kneppetelt\Audit;

use Kneppetelt\Core\Database;

/**
 * The append-only, hash-chained audit log. See docs/plan/06-security.md.
 *
 * row_hash = SHA3-256(prev_hash + canonical JSON of the row's fields). Rows are
 * appended one at a time under a database lock, so the chain has no forks.
 * Retention purging removes the oldest rows; verification then starts from the
 * first remaining row's prev_hash.
 */
final class AuditLog
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';
    private const LOCK = 'kneppetelt.audit';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Records an action, e.g. record($actor, 'user.create', 'user', $user->uuid, ['email' => ...]).
     * Never put passwords, tokens or codes in $details.
     *
     * @param array<string, mixed> $details
     */
    public function record(Actor $actor, string $action, ?string $subjectType = null, ?string $subjectId = null, array $details = []): void
    {
        $occurredAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
        $detailsJson = json_encode((object) $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            // Another process could not see an uncommitted row and would chain
            // onto the row before it, forking the chain. Record after commit.
            throw new \LogicException('Audit records must be written after the transaction commits.');
        }
        if ((int) $this->db->fetchValue('SELECT GET_LOCK(?, 10)', [self::LOCK]) !== 1) {
            throw new \RuntimeException('Could not lock the audit log.');
        }

        try {
            $prev = (string) ($this->db->fetchValue('SELECT row_hash FROM audit_log ORDER BY id DESC LIMIT 1') ?? self::GENESIS);
            $row = [
                'occurred_at' => $occurredAt,
                'actor_type' => $actor->type,
                'actor_user_id' => $actor->userId,
                'actor_label' => $actor->label,
                'ip' => $actor->ip,
                'user_agent' => $actor->userAgent,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'details' => $detailsJson,
            ];
            $hash = self::hashRow($prev, $row);

            $this->db->execute(
                'INSERT INTO audit_log (occurred_at, actor_type, actor_user_id, actor_label, ip, user_agent, action,
                    subject_type, subject_id, details, prev_hash, row_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...array_values($row), $prev, $hash],
            );
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
    }

    /**
     * Walks the whole chain. Returns the number of rows checked and the first
     * problem found, if any.
     *
     * Reads the database, so two calls may return different results.
     *
     * @phpstan-impure
     * @return array{rows: int, ok: bool, problem: ?string}
     */
    public function verify(): array
    {
        $statement = $this->db->pdo()->query(
            'SELECT id, occurred_at, actor_type, actor_user_id, actor_label, ip, user_agent, action, subject_type, subject_id,
                    details, prev_hash, row_hash
             FROM audit_log ORDER BY id',
        );
        if ($statement === false) {
            throw new \RuntimeException('Could not read the audit log.');
        }

        $rows = 0;
        $expectedPrev = null;
        while (($r = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $rows++;
            if ($expectedPrev !== null && !hash_equals($expectedPrev, (string) $r['prev_hash'])) {
                return ['rows' => $rows, 'ok' => false, 'problem' => "Row {$r['id']}: chain broken (a row before it was changed or deleted)."];
            }

            $row = [
                'occurred_at' => self::microTime((string) $r['occurred_at']),
                'actor_type' => $r['actor_type'],
                'actor_user_id' => $r['actor_user_id'] === null ? null : (int) $r['actor_user_id'],
                'actor_label' => $r['actor_label'],
                'ip' => $r['ip'],
                'user_agent' => $r['user_agent'],
                'action' => $r['action'],
                'subject_type' => $r['subject_type'],
                'subject_id' => $r['subject_id'],
                'details' => $r['details'],
            ];
            if (!hash_equals(self::hashRow((string) $r['prev_hash'], $row), (string) $r['row_hash'])) {
                return ['rows' => $rows, 'ok' => false, 'problem' => "Row {$r['id']}: content does not match its hash (the row was changed)."];
            }
            $expectedPrev = (string) $r['row_hash'];
        }

        return ['rows' => $rows, 'ok' => true, 'problem' => null];
    }

    /**
     * Searches the log, newest first.
     *
     * @param array{action?: string, actor?: string, subject?: string, from?: string, to?: string} $filters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $limit = 50, int $offset = 0): array
    {
        [$where, $params] = self::filterSql($filters);
        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM audit_log {$where}", $params);
        $rows = $this->db->fetchAll(
            "SELECT id, occurred_at, actor_type, actor_user_id, actor_label, ip, action, subject_type, subject_id, details
             FROM audit_log {$where} ORDER BY id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params,
        );

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Every matching row, oldest first, for export.
     *
     * @param array{action?: string, actor?: string, subject?: string, from?: string, to?: string} $filters
     * @return \Generator<int, array<string, mixed>>
     */
    public function export(array $filters): \Generator
    {
        [$where, $params] = self::filterSql($filters);
        $statement = $this->db->query(
            "SELECT id, occurred_at, actor_type, actor_user_id, actor_label, ip, user_agent, action, subject_type, subject_id,
                    details, prev_hash, row_hash
             FROM audit_log {$where} ORDER BY id",
            $params,
        );
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            yield $row;
        }
    }

    /** Deletes rows older than $days. Run by cron, as the configured retention. */
    public function purgeOlderThan(int $days): int
    {
        if ($days < 30) {
            throw new \InvalidArgumentException('Audit retention must be at least 30 days.');
        }

        return $this->db->execute('DELETE FROM audit_log WHERE occurred_at < UTC_TIMESTAMP() - INTERVAL ? DAY', [$days]);
    }

    /** @param array<string, mixed> $row */
    public static function hashRow(string $prevHash, array $row): string
    {
        return hash('sha3-256', $prevHash . json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** MariaDB returns DATETIME(6) as 'Y-m-d H:i:s.uuuuuu'; normalize in case microseconds are dropped. */
    private static function microTime(string $value): string
    {
        return str_contains($value, '.') ? str_pad($value, 26, '0') : $value . '.000000';
    }

    /**
     * @param array{action?: string, actor?: string, subject?: string, from?: string, to?: string} $filters
     * @return array{0: string, 1: list<string>}
     */
    private static function filterSql(array $filters): array
    {
        $clauses = [];
        $params = [];
        if (($filters['action'] ?? '') !== '') {
            $clauses[] = 'action LIKE ?';
            $params[] = self::likePrefix((string) $filters['action']);
        }
        if (($filters['actor'] ?? '') !== '') {
            $clauses[] = 'actor_label LIKE ?';
            $params[] = '%' . addcslashes((string) $filters['actor'], '%_\\') . '%';
        }
        if (($filters['subject'] ?? '') !== '') {
            $clauses[] = 'subject_id = ?';
            $params[] = (string) $filters['subject'];
        }
        if (($filters['from'] ?? '') !== '') {
            $clauses[] = 'occurred_at >= ?';
            $params[] = (string) $filters['from'] . ' 00:00:00';
        }
        if (($filters['to'] ?? '') !== '') {
            $clauses[] = 'occurred_at <= ?';
            $params[] = (string) $filters['to'] . ' 23:59:59.999999';
        }

        return [$clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses), $params];
    }

    private static function likePrefix(string $value): string
    {
        return addcslashes($value, '%_\\') . '%';
    }
}
