<?php
declare(strict_types=1);

namespace App\Repositories;

/**
 * Contribution summaries. Built ONLY from the `collections` table (via the
 * v_confirmed_contributions view), never from pickup_requests.estimated_qty,
 * so unconfirmed / cancelled / rejected requests can never inflate totals.
 */
final class SummaryRepository extends BaseRepository
{
    private function scope(?int $contributorId): array
    {
        return $contributorId ? [' WHERE v.contributor_id = ?', [$contributorId]] : ['', []];
    }

    public function totals(?int $contributorId): array
    {
        [$w, $p] = $this->scope($contributorId);
        $row = $this->one(
            "SELECT COUNT(*) AS collections,
                    COALESCE(SUM(CASE WHEN v.unit = 'kg' THEN v.collected_qty END), 0) AS total_kg,
                    COALESCE(SUM(CASE WHEN v.unit = 'item' THEN v.collected_qty END), 0) AS total_items,
                    COUNT(DISTINCT v.contributor_id) AS contributors
             FROM v_confirmed_contributions v $w",
            $p
        );
        return [
            'collections'  => (int)$row['collections'],
            'total_kg'     => (float)$row['total_kg'],
            'total_items'  => (int)$row['total_items'],
            'contributors' => (int)$row['contributors'],
        ];
    }

    public function byCategory(?int $contributorId): array
    {
        [$w, $p] = $this->scope($contributorId);
        return $this->all(
            "SELECT v.category_name, v.unit, SUM(v.collected_qty) AS qty, COUNT(*) AS collections
             FROM v_confirmed_contributions v $w
             GROUP BY v.category_id, v.category_name, v.unit ORDER BY qty DESC",
            $p
        );
    }

    public function byMaterial(?int $contributorId): array
    {
        [$w, $p] = $this->scope($contributorId);
        return $this->all(
            "SELECT v.material_name, v.category_name, v.unit, SUM(v.collected_qty) AS qty, COUNT(*) AS collections
             FROM v_confirmed_contributions v $w
             GROUP BY v.material_type_id, v.material_name, v.category_name, v.unit ORDER BY v.category_name, qty DESC",
            $p
        );
    }

    public function topContributors(int $limit = 5): array
    {
        return $this->all(
            "SELECT v.contributor_name, SUM(CASE WHEN v.unit='kg' THEN v.collected_qty ELSE 0 END) AS kg, COUNT(*) AS collections
             FROM v_confirmed_contributions v GROUP BY v.contributor_id, v.contributor_name ORDER BY kg DESC LIMIT $limit"
        );
    }

    public function recent(?int $contributorId, int $limit = 10): array
    {
        [$w, $p] = $this->scope($contributorId);
        return $this->all(
            "SELECT v.reference, v.material_name, v.unit, v.collected_qty, v.confirmed_at, v.contributor_name
             FROM v_confirmed_contributions v $w ORDER BY v.confirmed_at DESC LIMIT $limit",
            $p
        );
    }
}
