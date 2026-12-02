<?php
declare(strict_types=1);

namespace App\Repositories;

final class PointRepository extends BaseRepository
{
    public function allWithMaterialCount(): array
    {
        return $this->all(
            'SELECT p.id, p.name, p.address, p.city, p.opening_hours, COUNT(cpm.material_type_id) AS material_count
             FROM collection_points p
             LEFT JOIN collection_point_materials cpm ON cpm.point_id = p.id
             WHERE p.is_active = 1
             GROUP BY p.id ORDER BY p.name'
        );
    }

    public function existingIds(array $ids): array
    {
        if (!$ids) { return []; }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return array_map('intval', array_column($this->all("SELECT id FROM collection_points WHERE id IN ($in)", array_values($ids)), 'id'));
    }

    public function exists(int $id): bool
    {
        return $this->one('SELECT id FROM collection_points WHERE id = ? AND is_active = 1', [$id]) !== null;
    }
}
