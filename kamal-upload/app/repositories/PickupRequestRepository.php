<?php
declare(strict_types=1);

namespace App\Repositories;

final class PickupRequestRepository extends BaseRepository
{
    /** Five-way join used for every request view. */
    private const SELECT = 'SELECT r.id, r.reference, r.status, r.estimated_qty, r.pickup_address, r.preferred_date,
                                   r.notes, r.rejection_reason, r.created_at, r.updated_at,
                                   r.contributor_id, cu.full_name AS contributor_name, cu.phone AS contributor_phone,
                                   r.material_type_id, m.name AS material_name, m.unit, rc.name AS category_name,
                                   r.slot_id, s.slot_date, s.start_time, s.end_time, s.officer_id AS slot_officer_id,
                                   ou.full_name AS slot_officer_name, p.name AS point_name,
                                   c.id AS collection_id, c.collected_qty, c.confirmed_at, c.remarks AS collection_remarks,
                                   c.officer_id AS confirmed_by_id, cb.full_name AS confirmed_by_name
                            FROM pickup_requests r
                            JOIN users cu                ON cu.id = r.contributor_id
                            JOIN material_types m        ON m.id  = r.material_type_id
                            JOIN recycling_categories rc ON rc.id = m.category_id
                            LEFT JOIN collection_slots s  ON s.id  = r.slot_id
                            LEFT JOIN users ou            ON ou.id = s.officer_id
                            LEFT JOIN collection_points p ON p.id  = s.point_id
                            LEFT JOIN collections c       ON c.request_id = r.id
                            LEFT JOIN users cb            ON cb.id = c.officer_id';

    public function find(int $id): ?array
    {
        return $this->one(self::SELECT . ' WHERE r.id = ?', [$id]);
    }

    public function findForUpdate(int $id): ?array
    {
        return $this->one('SELECT * FROM pickup_requests WHERE id = ? FOR UPDATE', [$id]);
    }

    public function list(array $f, int $limit = 100): array
    {
        $where = ['1 = 1'];
        $p = [];
        if (!empty($f['contributor_id'])) { $where[] = 'r.contributor_id = ?'; $p[] = $f['contributor_id']; }
        if (!empty($f['status']))         { $where[] = 'r.status = ?';         $p[] = $f['status']; }
        if (!empty($f['slot_officer_id'])) { $where[] = 's.officer_id = ?';    $p[] = $f['slot_officer_id']; }
        if (!empty($f['q'])) {
            $where[] = '(r.reference LIKE ? OR cu.full_name LIKE ? OR m.name LIKE ?)';
            $like = '%' . $f['q'] . '%';
            array_push($p, $like, $like, $like);
        }
        $sql = self::SELECT . ' WHERE ' . implode(' AND ', $where)
             . " ORDER BY FIELD(r.status,'pending','scheduled','collected','rejected','cancelled'), r.preferred_date, r.id DESC LIMIT $limit";
        return $this->all($sql, $p);
    }

    public function create(array $d): int
    {
        $this->exec(
            'INSERT INTO pickup_requests (reference, contributor_id, material_type_id, estimated_qty, pickup_address, preferred_date, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            ['PR-TMP' . bin2hex(random_bytes(2)), $d['contributor_id'], $d['material_type_id'], $d['estimated_qty'],
             $d['pickup_address'], $d['preferred_date'], $d['notes']]
        );
        $id = (int)$this->db->lastInsertId();
        $this->exec('UPDATE pickup_requests SET reference = ? WHERE id = ?', [sprintf('PR-%06d', $id), $id]);
        return $id;
    }

    public function updateDetails(int $id, array $d): void
    {
        $this->exec(
            'UPDATE pickup_requests SET estimated_qty = ?, pickup_address = ?, preferred_date = ?, notes = ? WHERE id = ?',
            [$d['estimated_qty'], $d['pickup_address'], $d['preferred_date'], $d['notes'], $id]
        );
    }

    public function setStatus(int $id, string $status, ?int $slotId, ?string $reason = null): void
    {
        $this->exec(
            'UPDATE pickup_requests SET status = ?, slot_id = ?, rejection_reason = ? WHERE id = ?',
            [$status, $slotId, $reason, $id]
        );
    }

    public function addHistory(int $requestId, ?string $from, string $to, int $userId, ?string $note): void
    {
        $this->exec(
            'INSERT INTO request_status_history (request_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)',
            [$requestId, $from, $to, $userId, $note]
        );
    }

    public function history(int $requestId): array
    {
        return $this->all(
            'SELECT h.from_status, h.to_status, h.note, h.changed_at, u.full_name AS changed_by, u.role
             FROM request_status_history h JOIN users u ON u.id = h.changed_by
             WHERE h.request_id = ? ORDER BY h.changed_at, h.id',
            [$requestId]
        );
    }

    public function countByStatus(?int $contributorId): array
    {
        $sql = 'SELECT status, COUNT(*) AS n FROM pickup_requests' . ($contributorId ? ' WHERE contributor_id = ?' : '') . ' GROUP BY status';
        $rows = $this->all($sql, $contributorId ? [$contributorId] : []);
        $out = ['pending' => 0, 'scheduled' => 0, 'collected' => 0, 'cancelled' => 0, 'rejected' => 0];
        foreach ($rows as $r) { $out[$r['status']] = (int)$r['n']; }
        return $out;
    }
}
