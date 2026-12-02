<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Http;
use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\CategoryRepository;
use App\Repositories\MaterialRepository;
use App\Repositories\PointRepository;

final class MaterialController
{
    private MaterialRepository $repo;

    public function __construct()
    {
        $this->repo = new MaterialRepository();
    }

    /** GET /api/material-types?q=&category=&point=&page=&per_page=&include_inactive=1 */
    public function index(): void
    {
        $f = Validator::validate($_GET, [
            'q'        => 'string|max:80',
            'category' => 'integer',
            'point'    => 'integer',
            'page'     => 'integer',
            'per_page' => 'integer',
            'include_inactive' => 'in:0,1',
        ]);
        $page = max(1, $f['page'] ?? 1);
        $per  = min(50, max(1, $f['per_page'] ?? 20));
        $includeInactive = ($f['include_inactive'] ?? '0') === '1' && Auth::hasRole('admin');
        $res = $this->repo->search($f['q'], $f['category'], $f['point'], $includeInactive, $per, ($page - 1) * $per);
        $signedIn = Auth::check();
        $items = array_map(fn($m) => $this->present($m, $signedIn), $res['items']);
        Http::json(['data' => $items, 'meta' => ['total' => $res['total'], 'page' => $page, 'per_page' => $per]]);
    }

    /** GET /api/material-types/{id} - detail varies by role (guest < signed-in < admin). */
    public function show(array $p, int $status = 200): void
    {
        $m = $this->repo->find($p['id']);
        if (!$m || ((int)$m['is_active'] !== 1 && !Auth::hasRole('admin'))) {
            throw HttpException::notFound('Material type');
        }
        $out = $this->present($m, Auth::check());
        $out['accepted_at'] = $this->repo->acceptingPoints($p['id']);
        if (Auth::hasRole('admin')) {
            $out['stats'] = $this->repo->stats($p['id']);
        }
        Http::json(['data' => $out], $status);
    }

    private function present(array $m, bool $signedIn): array
    {
        $o = [
            'id'          => (int)$m['id'],
            'name'        => $m['name'],
            'unit'        => $m['unit'],
            'description' => $m['description'],
            'category'    => ['id' => (int)$m['category_id'], 'name' => $m['category_name'], 'slug' => $m['category_slug']],
            'is_active'   => (bool)$m['is_active'],
        ];
        if (isset($m['point_count'])) {
            $o['point_count'] = (int)$m['point_count'];
        }
        if ($signedIn) {   // operational detail only for registered users
            $o['handling_notes'] = $m['handling_notes'];
            $o['min_pickup_qty'] = (float)$m['min_pickup_qty'];
        }
        return $o;
    }

    private function validated(array $in, int $exceptId = 0): array
    {
        $d = Validator::validate($in, [
            'category_id'    => 'required|integer',
            'name'           => 'required|string|min:2|max:80|nohtml',
            'unit'           => 'required|in:kg,item',
            'description'    => 'string|max:500|nohtml',
            'handling_notes' => 'string|max:500|nohtml',
            'min_pickup_qty' => 'required|numeric|gt:0|lte:1000',
        ]);
        $d['is_active'] = isset($in['is_active']) ? (int)(bool)$in['is_active'] : 1;
        $errors = [];
        if (!(new CategoryRepository())->exists($d['category_id'])) { $errors['category_id'] = 'Select a valid category.'; }
        if ($this->repo->nameExists($d['name'], $exceptId))          { $errors['name'] = 'A material with this name already exists.'; }
        $points = array_map('intval', (array)($in['point_ids'] ?? []));
        if ($points && count((new PointRepository())->existingIds($points)) !== count(array_unique($points))) {
            $errors['point_ids'] = 'One or more collection points are invalid.';
        }
        if ($errors) { throw HttpException::validation($errors); }
        $d['point_ids'] = $points;
        return $d;
    }

    /** POST /api/material-types (admin) */
    public function store(): void
    {
        Auth::require('admin');
        $d = $this->validated(Http::body());
        $id = \App\Core\Database::transaction(function () use ($d) {
            $id = $this->repo->create($d);
            $this->repo->setPoints($id, $d['point_ids']);
            return $id;
        });
        $this->show(['id' => $id], 201);
    }

    /** PUT /api/material-types/{id} (admin) */
    public function update(array $p): void
    {
        Auth::require('admin');
        if (!$this->repo->find($p['id'])) { throw HttpException::notFound('Material type'); }
        $in = Http::body();
        $d = $this->validated($in, $p['id']);
        \App\Core\Database::transaction(function () use ($p, $d, $in) {
            $this->repo->update($p['id'], $d);
            if (array_key_exists('point_ids', $in)) { $this->repo->setPoints($p['id'], $d['point_ids']); }
        });
        $this->show($p);
    }

    /** DELETE /api/material-types/{id} (admin) - hard delete only if never requested, else deactivate */
    public function destroy(array $p): void
    {
        Auth::require('admin');
        $m = $this->repo->find($p['id']);
        if (!$m) { throw HttpException::notFound('Material type'); }
        if ($this->repo->hasRequests($p['id'])) {
            $m['is_active'] = 0;
            $this->repo->update($p['id'], $m);
            Http::json(['deleted' => false, 'deactivated' => true, 'message' => 'Material has pickup history, so it was deactivated instead of deleted.']);
            return;
        }
        $this->repo->delete($p['id']);
        Http::json(['deleted' => true]);
    }

    public function categories(): void
    {
        Http::json(['data' => (new CategoryRepository())->allWithCounts()]);
    }

    public function points(): void
    {
        Http::json(['data' => (new PointRepository())->allWithMaterialCount()]);
    }
}
