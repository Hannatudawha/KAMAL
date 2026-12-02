<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Http;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\PointRepository;
use App\Repositories\SlotRepository;
use App\Repositories\SummaryRepository;
use App\Repositories\UserRepository;
use App\Services\CollectionService;
use App\Services\RequestService;

/** Collection slots, confirmations, summaries and user administration. */
final class OperationsController
{
    /** GET /api/collection-slots?upcoming=1&mine=1 (officer/admin) */
    public function slots(): void
    {
        $user = Auth::require('officer', 'admin');
        $mine = ($_GET['mine'] ?? '0') === '1' && $user['role'] === 'officer';
        $rows = (new SlotRepository())->list(($_GET['upcoming'] ?? '1') === '1', $mine ? (int)$user['id'] : null);
        Http::json(['data' => array_map([$this, 'presentSlot'], $rows)]);
    }

    private function presentSlot(array $s): array
    {
        return [
            'id' => (int)$s['id'], 'date' => $s['slot_date'],
            'start' => substr($s['start_time'], 0, 5), 'end' => substr($s['end_time'], 0, 5),
            'capacity' => (int)$s['capacity'], 'booked' => (int)$s['booked'],
            'point' => ['id' => (int)$s['point_id'], 'name' => $s['point_name']],
            'officer' => ['id' => (int)$s['officer_id'], 'name' => $s['officer_name']],
        ];
    }

    /** POST /api/collection-slots (officer creates own; admin may assign any officer) */
    public function createSlot(): void
    {
        $user = Auth::require('officer', 'admin');
        $in = Http::body();
        $d = Validator::validate($in, [
            'point_id'   => 'required|integer',
            'slot_date'  => 'required|date|after_or_today|before_days:90',
            'start_time' => 'required|time',
            'end_time'   => 'required|time',
            'capacity'   => 'required|integer',
            'officer_id' => 'integer',
        ]);
        $errors = [];
        if (!(new PointRepository())->exists($d['point_id']))   { $errors['point_id'] = 'Select a valid collection point.'; }
        if ($d['end_time'] <= $d['start_time'])                 { $errors['end_time'] = 'End time must be after the start time.'; }
        if ($d['capacity'] < 1 || $d['capacity'] > 50)          { $errors['capacity'] = 'Capacity must be between 1 and 50.'; }
        if ($user['role'] === 'officer') {
            $d['officer_id'] = (int)$user['id'];
        } else {
            $officer = $d['officer_id'] ? (new UserRepository())->findById($d['officer_id']) : null;
            if (!$officer || $officer['role'] !== 'officer') { $errors['officer_id'] = 'Choose an active collection officer.'; }
        }
        if ($errors) { throw HttpException::validation($errors); }
        try {
            $repo = new SlotRepository();
            $id = $repo->create($d);
        } catch (\PDOException $e) {
            if ($e->errorInfo[1] === 1062) {
                throw HttpException::conflict('This officer already has a slot starting at that date and time.');
            }
            throw $e;
        }
        Http::json(['data' => $this->presentSlot($repo->findDetailed($id))], 201);
    }

    /** POST /api/collections - officer confirmation (atomic transaction) */
    public function confirm(): void
    {
        $user = Auth::require();   // role is re-verified inside the transaction
        $in = Http::body();
        $d = Validator::validate($in, ['request_id' => 'required|integer']);
        $req = (new RequestService())->getAuthorized($user, $d['request_id']);
        if ($user['role'] === 'contributor') {
            throw HttpException::forbidden('Contributors cannot confirm collections, including their own pickups.');
        }
        $r = (new CollectionService())->confirm($user, (int)$req['id'], $in);
        Http::json(['data' => RequestService::present($user, $r)], 201);
    }

    /** PATCH /api/collections/{id} - correct a recorded quantity (recording officer / admin only) */
    public function correct(array $p): void
    {
        $user = Auth::require();
        $r = (new CollectionService())->correct($user, $p['id'], Http::body());
        Http::json(['data' => RequestService::present($user, $r)]);
    }

    /** GET /api/summary?scope=mine|all - confirmed collections only */
    public function summary(): void
    {
        $user = Auth::require();
        $scope = $_GET['scope'] ?? ($user['role'] === 'contributor' ? 'mine' : 'all');
        if ($scope !== 'mine' && $scope !== 'all') {
            throw HttpException::validation(['scope' => 'Scope must be "mine" or "all".']);
        }
        if ($scope === 'all' && $user['role'] === 'contributor') {
            throw HttpException::forbidden('Contributors can only view their own contribution summary.');
        }
        $cid = $scope === 'mine' ? (int)$user['id'] : null;
        $repo = new SummaryRepository();
        $out = [
            'scope'       => $scope,
            'basis'       => 'Officer-confirmed collections only; estimates, pending, cancelled and rejected requests are excluded.',
            'totals'      => $repo->totals($cid),
            'by_category' => $repo->byCategory($cid),
            'by_material' => $repo->byMaterial($cid),
            'recent'      => $repo->recent($cid),
        ];
        if ($scope === 'all') {
            $out['top_contributors'] = $repo->topContributors();
        }
        Http::json(['data' => $out]);
    }

    /** GET /api/users (admin) */
    public function users(): void
    {
        Auth::require('admin');
        $f = Validator::validate($_GET, ['role' => 'in:contributor,officer,admin', 'q' => 'string|max:60']);
        Http::json(['data' => (new UserRepository())->listWithStats($f['role'], $f['q'])]);
    }

    /** GET /api/officers (officer/admin) */
    public function officers(): void
    {
        Auth::require('officer', 'admin');
        Http::json(['data' => (new UserRepository())->officers()]);
    }

    /** PATCH /api/users/{id} (admin) - change role / activate / deactivate */
    public function updateUser(array $p): void
    {
        $admin = Auth::require('admin');
        $repo = new UserRepository();
        $u = $repo->findById($p['id']);
        if (!$u) { throw HttpException::notFound('User'); }
        $d = Validator::validate(Http::body(), ['role' => 'in:contributor,officer,admin', 'is_active' => 'in:0,1,true,false']);
        if ((int)$u['id'] === (int)$admin['id']) {
            throw HttpException::conflict('You cannot change your own role or status.');
        }
        $role = $d['role'] ?? $u['role'];
        $active = $d['is_active'] === null ? (int)$u['is_active'] : (int)in_array($d['is_active'], ['1', 'true'], true);
        $repo->updateRoleAndStatus((int)$u['id'], $role, $active);
        Http::json(['data' => $repo->findById((int)$u['id'])]);
    }
}
