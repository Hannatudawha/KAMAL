<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\MaterialRepository;
use App\Repositories\PickupRequestRepository;
use App\Repositories\SlotRepository;

/**
 * Pickup-request workflow: creation, record-level authorization and the
 * status state machine.
 *
 *   pending ──schedule──▶ scheduled ──confirm (CollectionService)──▶ collected
 *     │  ▲                   │  │
 *     │  └──── reschedule ───┘  └──cancel / reject──▶ cancelled / rejected
 *     └──cancel / reject──▶ cancelled / rejected
 */
final class RequestService
{
    public const TRANSITIONS = [
        'pending'   => ['scheduled', 'cancelled', 'rejected'],
        'scheduled' => ['scheduled', 'collected', 'cancelled', 'rejected'],
        'collected' => [],
        'cancelled' => [],
        'rejected'  => [],
    ];

    public function __construct(
        private PickupRequestRepository $requests = new PickupRequestRepository(),
        private MaterialRepository $materials = new MaterialRepository(),
        private SlotRepository $slots = new SlotRepository(),
    ) {}

    // ---------------------------------------------------------------- access
    public static function canView(array $user, array $req): bool
    {
        return in_array($user['role'], ['officer', 'admin'], true)
            || (int)$req['contributor_id'] === (int)$user['id'];
    }

    /** Load a request and enforce record-level access. 404 (not 403) for other people's records to avoid disclosure. */
    public function getAuthorized(array $user, int $id): array
    {
        $req = $this->requests->find($id);
        if (!$req || !self::canView($user, $req)) {
            throw HttpException::notFound('Pickup request');
        }
        return $req;
    }

    /** Shape a request for the current viewer (privacy filtering). */
    public static function present(array $user, array $r): array
    {
        $out = [
            'id'             => (int)$r['id'],
            'reference'      => $r['reference'],
            'status'         => $r['status'],
            'material'       => ['id' => (int)$r['material_type_id'], 'name' => $r['material_name'], 'unit' => $r['unit'], 'category' => $r['category_name']],
            'estimated_qty'  => (float)$r['estimated_qty'],
            'pickup_address' => $r['pickup_address'],
            'preferred_date' => $r['preferred_date'],
            'notes'          => $r['notes'],
            'rejection_reason' => $r['rejection_reason'],
            'created_at'     => $r['created_at'],
            'updated_at'     => $r['updated_at'],
            'contributor'    => ['id' => (int)$r['contributor_id'], 'name' => $r['contributor_name']],
            'slot'           => $r['slot_id'] ? [
                'id' => (int)$r['slot_id'], 'date' => $r['slot_date'],
                'start' => substr((string)$r['start_time'], 0, 5), 'end' => substr((string)$r['end_time'], 0, 5),
                'officer' => $r['slot_officer_name'], 'officer_id' => (int)$r['slot_officer_id'], 'point' => $r['point_name'],
            ] : null,
            'collection'     => $r['collection_id'] ? [
                'id' => (int)$r['collection_id'], 'collected_qty' => (float)$r['collected_qty'],
                'confirmed_at' => $r['confirmed_at'], 'confirmed_by' => $r['confirmed_by_name'],
                'remarks' => $r['collection_remarks'],
            ] : null,
        ];
        // contributor phone only for staff (needed to arrange pickup)
        if (in_array($user['role'], ['officer', 'admin'], true)) {
            $out['contributor']['phone'] = $r['contributor_phone'];
        }
        $out['allowed_actions'] = self::allowedActions($user, $r);
        return $out;
    }

    public static function allowedActions(array $user, array $r): array
    {
        $a = [];
        $owner = (int)$r['contributor_id'] === (int)$user['id'];
        $staff = in_array($user['role'], ['officer', 'admin'], true);
        $st = $r['status'];
        if ($owner && $st === 'pending') { $a[] = 'update'; }
        if (($owner || $user['role'] === 'admin') && in_array($st, ['pending', 'scheduled'], true)) { $a[] = 'cancel'; }
        if ($staff && in_array($st, ['pending', 'scheduled'], true)) { $a[] = 'schedule'; $a[] = 'reject'; }
        if ($staff && !$owner && $st === 'scheduled'
            && ($user['role'] === 'admin' || (int)$r['slot_officer_id'] === (int)$user['id'])) {
            $a[] = 'confirm';
        }
        return $a;
    }

    // ---------------------------------------------------------------- create
    public function create(array $user, array $input): array
    {
        if ($user['role'] !== 'contributor') {
            throw HttpException::forbidden('Only contributors can offer materials for pickup.');
        }
        $d = $this->validateDetails($input, true);
        $id = Database::transaction(function () use ($user, $d) {
            $id = $this->requests->create($d + ['contributor_id' => (int)$user['id']]);
            $this->requests->addHistory($id, null, 'pending', (int)$user['id'], 'Request created');
            return $id;
        });
        return $this->requests->find($id);
    }

    private function validateDetails(array $input, bool $withMaterial, ?array $existing = null): array
    {
        $rules = [
            'estimated_qty'  => 'required|numeric|gt:0|lte:10000',
            'pickup_address' => 'required|string|min:5|max:200|nohtml',
            'preferred_date' => 'required|date|after_or_today|before_days:60',
            'notes'          => 'string|max:500',
        ];
        if ($withMaterial) {
            $rules = ['material_type_id' => 'required|integer'] + $rules;
        }
        $d = Validator::validate($input, $rules);
        $materialId = $withMaterial ? $d['material_type_id'] : (int)$existing['material_type_id'];
        $material = $this->materials->find($materialId);
        if (!$material || (int)$material['is_active'] !== 1) {
            throw HttpException::validation(['material_type_id' => 'Select an active material type.']);
        }
        if ($d['estimated_qty'] < (float)$material['min_pickup_qty']) {
            throw HttpException::validation([
                'estimated_qty' => sprintf('Minimum pickup for %s is %s %s.', $material['name'], rtrim(rtrim($material['min_pickup_qty'], '0'), '.'), $material['unit']),
            ]);
        }
        if ($material['unit'] === 'item' && floor($d['estimated_qty']) != $d['estimated_qty']) {
            throw HttpException::validation(['estimated_qty' => 'Quantity must be a whole number of items.']);
        }
        return $d;
    }

    // ---------------------------------------------------------------- PATCH
    /**
     * Apply an action: update | cancel | schedule | reject | confirm.
     * Also accepts {"status": "..."} and maps it to the matching action.
     */
    public function patch(array $user, int $id, array $input): array
    {
        $action = $input['action'] ?? null;
        if (!$action && isset($input['status'])) {
            $action = ['cancelled' => 'cancel', 'scheduled' => 'schedule', 'rejected' => 'reject', 'collected' => 'confirm'][$input['status']] ?? 'invalid';
        }
        $action = $action ?? 'update';

        $req = $this->getAuthorized($user, $id);   // 404 for records the user may not see

        switch ($action) {
            case 'update':
                return $this->updateDetails($user, $req, $input);
            case 'cancel':
                return $this->cancel($user, $req, $input);
            case 'schedule':
                return $this->schedule($user, $req, $input);
            case 'reject':
                return $this->reject($user, $req, $input);
            case 'confirm':
                return (new CollectionService())->confirm($user, $id, $input);
            default:
                throw HttpException::validation(['action' => 'Action must be one of: update, cancel, schedule, reject, confirm.']);
        }
    }

    private function assertTransition(string $from, string $to): void
    {
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw HttpException::conflict("A $from request cannot be changed to $to.");
        }
    }

    private function updateDetails(array $user, array $req, array $input): array
    {
        if ((int)$req['contributor_id'] !== (int)$user['id']) {
            throw HttpException::forbidden('Only the contributor who made this request can edit it.');
        }
        if ($req['status'] !== 'pending') {
            throw HttpException::conflict('Only pending requests can be edited.');
        }
        $merged = array_merge([
            'estimated_qty' => $req['estimated_qty'], 'pickup_address' => $req['pickup_address'],
            'preferred_date' => $req['preferred_date'], 'notes' => $req['notes'],
        ], array_intersect_key($input, array_flip(['estimated_qty', 'pickup_address', 'preferred_date', 'notes'])));
        $d = $this->validateDetails($merged, false, $req);
        $this->requests->updateDetails((int)$req['id'], $d);
        return $this->requests->find((int)$req['id']);
    }

    private function cancel(array $user, array $req, array $input): array
    {
        $owner = (int)$req['contributor_id'] === (int)$user['id'];
        if (!$owner && $user['role'] !== 'admin') {
            throw HttpException::forbidden('Only the requesting contributor or an administrator can cancel.');
        }
        return Database::transaction(function () use ($user, $req, $input) {
            $locked = $this->requests->findForUpdate((int)$req['id']);
            $this->assertTransition($locked['status'], 'cancelled');
            $this->requests->setStatus((int)$req['id'], 'cancelled', $locked['slot_id'] ? (int)$locked['slot_id'] : null);
            // free the slot place: a cancelled request no longer counts as booked (booked counts scheduled/collected only)
            $note = trim((string)($input['note'] ?? '')) ?: 'Cancelled';
            $this->requests->addHistory((int)$req['id'], $locked['status'], 'cancelled', (int)$user['id'], mb_substr($note, 0, 255));
            return $this->requests->find((int)$req['id']);
        });
    }

    private function reject(array $user, array $req, array $input): array
    {
        if (!in_array($user['role'], ['officer', 'admin'], true)) {
            throw HttpException::forbidden('Only collection officers or administrators can reject requests.');
        }
        $d = Validator::validate($input, ['reason' => 'required|string|min:5|max:255']);
        return Database::transaction(function () use ($user, $req, $d) {
            $locked = $this->requests->findForUpdate((int)$req['id']);
            $this->assertTransition($locked['status'], 'rejected');
            $this->requests->setStatus((int)$req['id'], 'rejected', $locked['slot_id'] ? (int)$locked['slot_id'] : null, $d['reason']);
            $this->requests->addHistory((int)$req['id'], $locked['status'], 'rejected', (int)$user['id'], mb_substr($d['reason'], 0, 255));
            return $this->requests->find((int)$req['id']);
        });
    }

    private function schedule(array $user, array $req, array $input): array
    {
        if (!in_array($user['role'], ['officer', 'admin'], true)) {
            throw HttpException::forbidden('Only collection officers or administrators can schedule pickups.');
        }
        $d = Validator::validate($input, ['slot_id' => 'required|integer']);

        return Database::transaction(function () use ($user, $req, $d) {
            $locked = $this->requests->findForUpdate((int)$req['id']);
            $this->assertTransition($locked['status'], 'scheduled');

            $slot = $this->slots->find($d['slot_id'], true);   // lock slot row to serialise capacity checks
            if (!$slot) {
                throw HttpException::validation(['slot_id' => 'Collection slot not found.']);
            }
            if ($user['role'] === 'officer' && (int)$slot['officer_id'] !== (int)$user['id']) {
                throw HttpException::forbidden('Officers can only schedule pickups into their own collection slots.');
            }
            if ($slot['slot_date'] < date('Y-m-d')) {
                throw HttpException::validation(['slot_id' => 'That collection slot is in the past.']);
            }
            $alreadyHere = (int)$locked['slot_id'] === (int)$slot['id'];
            if (!$alreadyHere && (int)$slot['booked'] >= (int)$slot['capacity']) {
                throw HttpException::conflict('That collection slot is full.');
            }
            $accepts = Database::pdo()->prepare('SELECT 1 FROM collection_point_materials WHERE point_id = ? AND material_type_id = ?');
            $accepts->execute([$slot['point_id'], $locked['material_type_id']]);
            if (!$accepts->fetch()) {
                throw HttpException::validation(['slot_id' => 'The depot for that slot does not accept this material.']);
            }
            $this->requests->setStatus((int)$req['id'], 'scheduled', (int)$slot['id']);
            $this->requests->addHistory((int)$req['id'], $locked['status'], 'scheduled', (int)$user['id'], 'Assigned to slot #' . $slot['id']);
            return $this->requests->find((int)$req['id']);
        });
    }
}
