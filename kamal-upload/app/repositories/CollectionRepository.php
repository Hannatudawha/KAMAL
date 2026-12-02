<?php
declare(strict_types=1);

namespace App\Repositories;

final class CollectionRepository extends BaseRepository
{
    public function insert(int $requestId, int $officerId, float $qty, ?string $remarks): int
    {
        $this->exec(
            'INSERT INTO collections (request_id, officer_id, collected_qty, remarks) VALUES (?, ?, ?, ?)',
            [$requestId, $officerId, $qty, $remarks]
        );
        return (int)$this->db->lastInsertId();
    }

    public function find(int $id, bool $forUpdate = false): ?array
    {
        return $this->one(
            'SELECT c.*, r.contributor_id, r.reference FROM collections c JOIN pickup_requests r ON r.id = c.request_id WHERE c.id = ?'
            . ($forUpdate ? ' FOR UPDATE' : ''),
            [$id]
        );
    }

    public function updateQty(int $id, float $qty, ?string $remarks): void
    {
        $this->exec('UPDATE collections SET collected_qty = ?, remarks = ? WHERE id = ?', [$qty, $remarks, $id]);
    }
}
