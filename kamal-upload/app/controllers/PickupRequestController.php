<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Http;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\PickupRequestRepository;
use App\Services\RequestService;

final class PickupRequestController
{
    /** GET /api/pickup-requests?mine=1&status=&q= */
    public function index(): void
    {
        $user = Auth::require();
        $f = Validator::validate($_GET, [
            'mine'   => 'in:0,1',
            'status' => 'in:pending,scheduled,collected,cancelled,rejected',
            'q'      => 'string|max:60',
            'assigned' => 'in:0,1',
        ]);
        $filters = ['status' => $f['status'], 'q' => $f['q']];
        if ($user['role'] === 'contributor') {
            // contributors only ever see their own records, whatever they ask for
            $filters['contributor_id'] = (int)$user['id'];
        } elseif (($f['mine'] ?? '0') === '1') {
            $filters['contributor_id'] = (int)$user['id'];
        }
        if (($f['assigned'] ?? '0') === '1' && $user['role'] === 'officer') {
            $filters['slot_officer_id'] = (int)$user['id'];
        }
        $repo = new PickupRequestRepository();
        $rows = $repo->list($filters);
        Http::json([
            'data' => array_map(fn($r) => RequestService::present($user, $r), $rows),
            'meta' => ['count' => count($rows), 'status_counts' => $repo->countByStatus($user['role'] === 'contributor' ? (int)$user['id'] : null)],
        ]);
    }

    /** GET /api/pickup-requests/{id} */
    public function show(array $p): void
    {
        $user = Auth::require();
        $svc = new RequestService();
        $req = $svc->getAuthorized($user, $p['id']);
        $out = RequestService::present($user, $req);
        $out['history'] = (new PickupRequestRepository())->history($p['id']);
        Http::json(['data' => $out]);
    }

    /** POST /api/pickup-requests */
    public function store(): void
    {
        $user = Auth::require();
        $req = (new RequestService())->create($user, Http::body());
        header('Location: ' . url('api/pickup-requests/' . $req['id']));
        Http::json(['data' => RequestService::present($user, $req)], 201);
    }

    /** PATCH /api/pickup-requests/{id} */
    public function update(array $p): void
    {
        $user = Auth::require();
        $req = (new RequestService())->patch($user, $p['id'], Http::body());
        Http::json(['data' => RequestService::present($user, $req)]);
    }
}
