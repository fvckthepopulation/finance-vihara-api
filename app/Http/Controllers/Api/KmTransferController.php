<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KmSettlement;
use App\Services\TransferKm;
use App\Services\ViharaScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Transfer dari KalyanaMitta: donasi umat − potongan KM = yang masuk ke
 * rekening. Izinnya penerimaan.view, bukan reconcile.view, supaya Admin
 * Organisasi yang tidak memegang rekonsiliasi pun tahu selisihnya.
 */
class KmTransferController extends Controller
{
    /** GET /api/km-transfers?dari=&sampai=&vihara_id=&entity_id= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dari' => ['required', 'date_format:Y-m-d'],
            'sampai' => ['required', 'date_format:Y-m-d', 'after_or_equal:dari'],
            'vihara_id' => ['sometimes', 'nullable', 'integer', 'exists:viharas,id'],
            'entity_id' => ['sometimes', 'nullable', 'integer', 'exists:entities,id'],
        ]);

        $viharaIds = ViharaScopeService::readFilterIds($request);
        $entityId = isset($data['entity_id']) ? (int) $data['entity_id'] : null;
        // Periode berjalan: posisinya per hari ini, bukan per akhir tahun.
        $per = min($data['sampai'], now()->toDateString());

        return response()->json([
            'per' => $per,
            'ringkasan' => array_map(
                fn (float $n) => TransferKm::fmt($n),
                TransferKm::posisi($data['sampai'], $viharaIds, $entityId),
            ),
            'data' => TransferKm::daftar($data['dari'], $data['sampai'], $viharaIds, $entityId),
        ]);
    }

    /** GET /api/km-transfers/{settlement}/donations — isi satu group. */
    public function donations(Request $request, KmSettlement $settlement): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $settlement->vihara_id);

        return response()->json(['data' => TransferKm::donasi($settlement->id)]);
    }
}
