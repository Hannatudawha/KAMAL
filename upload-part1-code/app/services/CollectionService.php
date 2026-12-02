<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\CollectionRepository;
use App\Repositories\PickupRequestRepository;
use App\Repositories\UserRepository;

/**
 * The protected core transaction:
 *   "Confirm a collection: verify officer authority, insert the collected
 *    quantity and complete the pickup request atomically."
 */
final class CollectionService
{
    public function __construct(
        private PickupRequestRepository $requests = new PickupRequestRepository(),
        private CollectionRepository $collections = new CollectionRepository(),
        private UserRepository $users = new UserRepository(),
    ) {}

    public function confirm(array $user, int $requestId, array $input): array
    {
        $d = Validator::validate($input, [
            'collected_qty' => 'required|numeric|gt:0|lte:10000',
            'remarks'       => 'string|max:255',
        ]);

        return Database::transaction(function (\PDO $pdo) use ($user, $requestId, $d) {
            // 1. verify officer authority from the database (not just the session), locking the row
            $st = $pdo->prepare('SELECT id, role, is_active FROM users WHERE id = ? LOCK IN SHARE MODE');
            $st->execute([(int)$user['id']]);
            $actor = $st->fetch();
            if (!$actor || (int)$actor['is_active'] !== 1 || !in_array($actor['role'], ['officer', 'admin'], true)) {
                throw HttpException::forbidden('Only an active collection officer can confirm a collection.');
            }

            // 2. lock the request so two confirmations cannot race
            $req = $this->requests->findForUpdate($requestId);
            if (!$req) {
                throw HttpException::notFound('Pickup request');
            }

            // 3. separation of duties: nobody confirms their own pickup
            if ((int)$req['contributor_id'] === (int)$actor['id']) {
                throw HttpException::forbidden('You cannot confirm a pickup you requested yourself.');
            }

            // 4. state check
            if ($req['status'] !== 'scheduled') {
                throw HttpException::conflict("Only scheduled pickups can be confirmed (this one is {$req['status']}).");
            }

            // 5. record-level authority: the slot's assigned officer (or an administrator)
            $slot = $pdo->prepare('SELECT officer_id FROM collection_slots WHERE id = ?');
            $slot->execute([(int)$req['slot_id']]);
            $slotOfficer = (int)($slot->fetchColumn() ?: 0);
            if ($actor['role'] !== 'admin' && $slotOfficer !== (int)$actor['id']) {
                throw HttpException::forbidden('Only the officer assigned to this collection slot can confirm it.');
            }

            // 6. insert the confirmed quantity + complete the request + audit, all-or-nothing
            $this->collections->insert($requestId, (int)$actor['id'], (float)$d['collected_qty'], $d['remarks']);
            $this->requests->setStatus($requestId, 'collected', (int)$req['slot_id']);
            $this->requests->addHistory($requestId, 'scheduled', 'collected', (int)$actor['id'],
                'Collected ' . rtrim(rtrim(number_format((float)$d['collected_qty'], 2, '.', ''), '0'), '.'));

            return $this->requests->find($requestId);
        });
    }

    /**
     * Correct an officer-recorded quantity. Contributors can never alter it;
     * only the recording officer or an administrator.
     */
    public function correct(array $user, int $collectionId, array $input): array
    {
        if (!in_array($user['role'], ['officer', 'admin'], true)) {
            throw HttpException::forbidden('Contributors cannot alter officer-recorded collection quantities.');
        }
        $d = Validator::validate($input, [
            'collected_qty' => 'required|numeric|gt:0|lte:10000',
            'remarks'       => 'required|string|min:5|max:255',
        ]);
        return Database::transaction(function () use ($user, $collectionId, $d) {
            $c = $this->collections->find($collectionId, true);
            if (!$c) {
                throw HttpException::notFound('Collection');
            }
            if ($user['role'] !== 'admin' && (int)$c['officer_id'] !== (int)$user['id']) {
                throw HttpException::forbidden('Only the officer who recorded this collection, or an administrator, can correct it.');
            }
            $this->collections->updateQty($collectionId, (float)$d['collected_qty'], $d['remarks']);
            $this->requests->addHistory((int)$c['request_id'], 'collected', 'collected', (int)$user['id'],
                mb_substr(sprintf('Quantity corrected %s → %s: %s', $c['collected_qty'], $d['collected_qty'], $d['remarks']), 0, 255));
            return $this->requests->find((int)$c['request_id']);
        });
    }
}
