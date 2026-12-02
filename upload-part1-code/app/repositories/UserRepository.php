<?php
declare(strict_types=1);

namespace App\Repositories;

final class UserRepository extends BaseRepository
{
    public function findById(int $id): ?array
    {
        return $this->one('SELECT id, full_name, email, role, phone, is_active, created_at FROM users WHERE id = ?', [$id]);
    }

    public function findByEmailWithHash(string $email): ?array
    {
        return $this->one('SELECT * FROM users WHERE email = ?', [$email]);
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        $row = $this->one('SELECT id FROM users WHERE email = ? AND id <> ?', [$email, $exceptId ?? 0]);
        return $row !== null;
    }

    public function create(string $name, string $email, string $hash, string $role, ?string $phone): int
    {
        $this->exec(
            'INSERT INTO users (full_name, email, password_hash, role, phone) VALUES (?, ?, ?, ?, ?)',
            [$name, $email, $hash, $role, $phone]
        );
        return (int)$this->db->lastInsertId();
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $this->exec('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $id]);
    }

    /** Admin listing with activity counts (LEFT JOINs). */
    public function listWithStats(?string $role, ?string $q): array
    {
        $sql = 'SELECT u.id, u.full_name, u.email, u.role, u.phone, u.is_active, u.created_at,
                       COUNT(DISTINCT r.id) AS request_count,
                       COUNT(DISTINCT c.id) AS confirmations_recorded
                FROM users u
                LEFT JOIN pickup_requests r ON r.contributor_id = u.id
                LEFT JOIN collections c     ON c.officer_id = u.id
                WHERE 1 = 1';
        $p = [];
        if ($role) { $sql .= ' AND u.role = ?'; $p[] = $role; }
        if ($q)    { $sql .= ' AND (u.full_name LIKE ? OR u.email LIKE ?)'; $p[] = "%$q%"; $p[] = "%$q%"; }
        $sql .= ' GROUP BY u.id ORDER BY u.role, u.full_name';
        return $this->all($sql, $p);
    }

    public function updateRoleAndStatus(int $id, string $role, int $active): void
    {
        $this->exec('UPDATE users SET role = ?, is_active = ? WHERE id = ?', [$role, $active, $id]);
    }

    public function officers(): array
    {
        return $this->all("SELECT id, full_name FROM users WHERE role = 'officer' AND is_active = 1 ORDER BY full_name");
    }
}
