<?php
declare(strict_types=1);

namespace App\Repositories;

final class CategoryRepository extends BaseRepository
{
    public function allWithCounts(): array
    {
        return $this->all(
            'SELECT rc.id, rc.name, rc.slug, rc.description, COUNT(m.id) AS material_count
             FROM recycling_categories rc
             LEFT JOIN material_types m ON m.category_id = rc.id AND m.is_active = 1
             GROUP BY rc.id ORDER BY rc.name'
        );
    }

    public function exists(int $id): bool
    {
        return $this->one('SELECT id FROM recycling_categories WHERE id = ?', [$id]) !== null;
    }
}
