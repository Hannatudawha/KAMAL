<?php
declare(strict_types=1);

namespace App\Soap;

use App\Core\Auth;
use App\Core\HttpException;
use App\Services\RequestService;
use SoapFault;

/**
 * SOAP handler for GetPickupStatus(requestId).
 * Reuses RequestService::getAuthorized so the access restrictions are exactly
 * the same as the REST endpoint GET /api/pickup-requests/{id}.
 */
final class PickupStatusService
{
    public function GetPickupStatus($params): array
    {
        $id = is_object($params) ? ($params->requestId ?? null) : $params;
        if (!is_numeric($id) || (int)$id < 1) {
            throw new SoapFault('Client.InvalidArgument', 'requestId must be a positive integer.');
        }
        $user = Auth::user();
        if (!$user) {
            throw new SoapFault('Client.Unauthenticated', 'Please sign in to continue.');
        }
        try {
            $r = (new RequestService())->getAuthorized($user, (int)$id);
        } catch (HttpException $e) {
            throw new SoapFault('Client.NotFound', 'Pickup request not found.');
        }
        return [
            'requestId'       => (int)$r['id'],
            'reference'       => $r['reference'],
            'status'          => $r['status'],
            'material'        => $r['material_name'],
            'category'        => $r['category_name'],
            'unit'            => $r['unit'],
            'estimatedQty'    => number_format((float)$r['estimated_qty'], 2, '.', ''),
            'collectedQty'    => $r['collected_qty'] !== null ? number_format((float)$r['collected_qty'], 2, '.', '') : null,
            'scheduledDate'   => $r['slot_date'],
            'collectionPoint' => $r['point_name'],
            'lastUpdated'     => date('c', strtotime($r['updated_at'])),
        ];
    }
}
