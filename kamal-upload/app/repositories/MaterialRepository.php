<?php
declare(strict_types=1);

namespace App\Repositories;

final class MaterialRepository extends BaseRepository
{
    /**
     * Directory search: keyword, category, accepting collection point.
     * JOIN categories, LEFT JOIN points (aggregated) so each material appears once.
     */
    public function search(?string $q, ?int $categoryId, ?int $pointId, bool $includeInactive, int $limit, int $offset): array
    {
        $where = ['1 = 1'];
        $p = [];
        if (!$includeInactive) { $where[] = 'm.is_active = 1'; }
        if ($q !== null && $q !== '') {
            $where[] = '(m.name LIKE ? OR m.description LIKE ? OR rc.name LIKE ?)';
            $like = '%' . $q . '%';
            array_push($p, $like, $like, $like);
        }
        if ($categoryId) { $where[] = 'm.category_id = ?'; $p[] = $categoryId; }
        if ($pointId) {
            $where[] = 'EXISTS (SELECT 1 FROM collection_point_materials x WHERE x.material_type_id = m.id AND x.point_id = ?)';
            $p[] = $pointId;
        }
        $w = implode(' AND ', $where);

        $total = (int)$this->one(
            "SELECT COUNT(*) AS n FROM material_types m JOIN recycling_categories rc ON rc.id = m.category_id WHERE $w", $p
        )['n'];

        $rows = $this->all(
            "SELECT m.id, m.name, m.unit, m.description, m.handling_notes, m.min_pickup_qty, m.is_active,
                    rc.id AS category_id, rc.name AS category_name, rc.slug AS category_slug,
                    COUNT(cpm.point_id) AS point_count
             FROM material_types m
             JOIN recycling_categories rc ON rc.id = m.category_id
             LEFT JOIN collection_point_materials cpm ON cpm.material_type_id = m.id
             WHERE $w
             GROUP BY m.id
             ORDER BY rc.name, m.name
             LIMIT $limit OFFSET $offset",
            $p
        );
        return ['total' => $total, 'items' => $rows];
    }

    public function find(int $id): ?array
    {
        return $this->one(
            'SELECT m.*, rc.name AS category_name, rc.slug AS category_slug
             FROM material_types m JOIN recycling_categories rc ON rc.id = m.category_id
             WHERE m.id = ?',
            [$id]
        );
    }

    public function acceptingPoints(int $materialId): array
    {
        return $this->all(
            'SELECT p.id, p.name, p.address, p.city, p.opening_hours
             FROM collection_point_materials cpm
             JOIN collection_points p ON p.id = cpm.point_id
             WHERE cpm.material_type_id = ? AND p.is_active = 1
             ORDER BY p.name',
            [$materialId]
        );
    }

    /** Admin-only statistics: requests by status and total confirmed quantity. */
    public function stats(int $materialId): array
    {
        $row = $this->one(
            "SELECT COUNT(r.id) AS total_requests,
                    SUM(r.status = 'pending')   AS pending,
                    SUM(r.status = 'scheduled') AS scheduled,
                    SUM(r.status = 'collected') AS collected,
                    COALESCE(SUM(c.collected_qty), 0) AS confirmed_qty
             FROM material_types m
             LEFT JOIN pickup_requests r ON r.material_type_id = m.id
             LEFT JOIN collections c ON c.request_id = r.id
             WHERE m.id = ?",
            [$materialId]
        );
        return array_map(fn($v) => $v === null ? 0 : (float)$v, $row ?? []);
    }

    public function nameExists(string $name, int $exceptId = 0): bool
    {
        return $this->one('SELECT id FROM material_types WHERE name = ? AND id <> ?', [$name, $exceptId]) !== null;
    }

    public function create(array $d): int
    {
        $this->exec(
            'INSERT INTO material_types (category_id, name, unit, description, handling_notes, min_pickup_qty, is_active)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$d['category_id'], $d['name'], $d['unit'], $d['description'], $d['handling_notes'], $d['min_pickup_qty'], $d['is_active']]
        );
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, array $d): void
    {
        $this->exec(
            'UPDATE material_types SET category_id = ?, name = ?, unit = ?, description = ?, handling_notes = ?,
                    min_pickup_qty = ?, is_active = ? WHERE id = ?',
            [$d['category_id'], $d['name'], $d['unit'], $d['description'], $d['handling_notes'], $d['min_pickup_qty'], $d['is_active'], $id]
        );
    }

    public function setPoints(int $id, array $pointIds): void
    {
        $this->exec('DELETE FROM collection_point_materials WHERE material_type_id = ?', [$id]);
        $st = $this->db->prepare('INSERT INTO collection_point_materials (point_id, material_type_id) VALUES (?, ?)');
        foreach (array_unique($pointIds) as $pid) {
            $st->execute([(int)$pid, $id]);
        }
    }

    public function hasRequests(int $id): bool
    {
        return $this->one('SELECT id FROM pickup_requests WHERE material_type_id = ? LIMIT 1', [$id]) !== null;
    }

    public function delete(int $id): void
    {
        $this->exec('DELETE FROM material_types WHERE id = ?', [$id]);
    }
}
