<?php
declare(strict_types=1);

namespace App\Repositories;

final class SlotRepository extends BaseRepository
{
    private const SELECT = 'SELECT s.id, s.slot_date, s.start_time, s.end_time, s.capacity, s.point_id, s.officer_id,
                                   p.name AS point_name, u.full_name AS officer_name,
                                   COUNT(r.id) AS booked
                            FROM collection_slots s
                            JOIN collection_points p ON p.id = s.point_id
                            JOIN users u ON u.id = s.officer_id
                            LEFT JOIN pickup_requests r ON r.slot_id = s.id AND r.status IN (\'scheduled\',\'collected\')';

    public function list(bool $upcomingOnly, ?int $officerId): array
    {
        $where = ['1 = 1'];
        $p = [];
        if ($upcomingOnly) { $where[] = 's.slot_date >= CURDATE()'; }
        if ($officerId)    { $where[] = 's.officer_id = ?'; $p[] = $officerId; }
        return $this->all(self::SELECT . ' WHERE ' . implode(' AND ', $where) . ' GROUP BY s.id ORDER BY s.slot_date, s.start_time', $p);
    }

    public function find(int $id, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT s.*, (SELECT COUNT(*) FROM pickup_requests r WHERE r.slot_id = s.id AND r.status IN (\'scheduled\',\'collected\')) AS booked
                FROM collection_slots s WHERE s.id = ?' . ($forUpdate ? ' FOR UPDATE' : '');
        return $this->one($sql, [$id]);
    }

    public function create(array $d): int
    {
        $this->exec(
            'INSERT INTO collection_slots (point_id, officer_id, slot_date, start_time, end_time, capacity) VALUES (?, ?, ?, ?, ?, ?)',
            [$d['point_id'], $d['officer_id'], $d['slot_date'], $d['start_time'], $d['end_time'], $d['capacity']]
        );
        return (int)$this->db->lastInsertId();
    }

    public function findDetailed(int $id): ?array
    {
        return $this->one(self::SELECT . ' WHERE s.id = ? GROUP BY s.id', [$id]);
    }
}
