<?php

declare(strict_types=1);

namespace Kneppetelt\Users;

use Kneppetelt\Core\Crypto;
use Kneppetelt\Core\Database;

/** Reads and writes `users` rows. No business rules: see {@see UserService}. */
final class UserRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function find(int $id): ?User
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE id = ?', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    public function findByUuid(string $uuid): ?User
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE uuid = ?', [$uuid]);

        return $row === null ? null : User::fromRow($row);
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE email = ?', [self::normalizeEmail($email)]);

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * @param array{q?: string, type?: string, status?: string} $filters
     * @return array{users: list<User>, total: int}
     */
    public function search(array $filters, int $limit = 50, int $offset = 0): array
    {
        $clauses = [];
        $params = [];
        if (($filters['q'] ?? '') !== '') {
            $like = '%' . addcslashes((string) $filters['q'], '%_\\') . '%';
            $clauses[] = '(email LIKE ? OR display_name LIKE ?)';
            array_push($params, $like, $like);
        }
        if (in_array($filters['type'] ?? '', User::TYPES, true)) {
            $clauses[] = 'user_type = ?';
            $params[] = $filters['type'];
        }
        if (in_array($filters['status'] ?? '', User::STATUSES, true)) {
            $clauses[] = 'status = ?';
            $params[] = $filters['status'];
        }
        $where = $clauses === [] ? '' : 'WHERE ' . implode(' AND ', $clauses);

        $total = (int) $this->db->fetchValue("SELECT COUNT(*) FROM users {$where}", $params);
        $rows = $this->db->fetchAll(
            "SELECT * FROM users {$where} ORDER BY email LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params,
        );

        return ['users' => array_map(User::fromRow(...), $rows), 'total' => $total];
    }

    public function insert(string $email, ?string $displayName, string $type, string $status, bool $breakGlass = false): User
    {
        $this->db->execute(
            'INSERT INTO users (uuid, email, display_name, user_type, status, break_glass, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [Crypto::uuid(), self::normalizeEmail($email), $displayName, $type, $status, (int) $breakGlass],
        );

        return $this->find((int) $this->db->pdo()->lastInsertId()) ?? throw new \RuntimeException('User insert failed.');
    }

    /**
     * Updates the given columns. Only whitelisted columns can be changed.
     *
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $allowed = [
            'email', 'display_name', 'user_type', 'status', 'password_hash', 'password_changed_at', 'mfa_required',
            'break_glass', 'sponsor_group_id', 'theme', 'timezone', 'locale', 'last_login_at', 'failed_login_count', 'locked_until',
        ];
        $sets = [];
        $params = [];
        foreach ($values as $column => $value) {
            if (!in_array($column, $allowed, true)) {
                throw new \InvalidArgumentException("Column {$column} cannot be updated.");
            }
            $sets[] = "{$column} = ?";
            $params[] = is_bool($value) ? (int) $value : $value;
        }
        if ($sets === []) {
            return;
        }
        $params[] = $id;
        $this->db->execute('UPDATE users SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?', $params);
    }

    /** Counts a failed login and returns the new count. */
    public function recordFailedLogin(int $id): int
    {
        $this->db->execute('UPDATE users SET failed_login_count = failed_login_count + 1 WHERE id = ?', [$id]);

        return (int) $this->db->fetchValue('SELECT failed_login_count FROM users WHERE id = ?', [$id]);
    }

    /** @return array{admin: int, staff: int, guest: int} active and invited users per type */
    public function countByType(): array
    {
        $counts = ['admin' => 0, 'staff' => 0, 'guest' => 0];
        foreach ($this->db->fetchAll("SELECT user_type, COUNT(*) AS n FROM users WHERE status <> 'disabled' GROUP BY user_type") as $row) {
            $type = (string) $row['user_type'];
            if ($type === 'admin' || $type === 'staff' || $type === 'guest') {
                $counts[$type] = (int) $row['n'];
            }
        }

        return $counts;
    }

    public function countActiveAdmins(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE user_type = 'admin' AND status = 'active'");
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
