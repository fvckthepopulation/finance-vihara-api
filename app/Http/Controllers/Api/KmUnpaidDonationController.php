<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vihara;
use App\Services\ViharaScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /api/km/donasi-belum-dibayar — donasi KalyanaMitta untuk vihara ini yang
 * BELUM lunas (belum dibayar / kedaluwarsa / dibatalkan).
 *
 * Hanya informasi: data dibaca langsung dari KM API
 * (GET {KM_API_URL}/api/v1/vihara-finance/donations) saat dibuka, tidak
 * disimpan, tidak menjadi penerimaan, dan tidak masuk jurnal/laporan.
 * Token KM tetap di server. Vihara dibatasi sesuai hak user.
 */
class KmUnpaidDonationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'in:ytd,bulan'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required_if:mode,bulan', 'integer', 'min:1', 'max:12'],
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
            'status' => ['sometimes', 'nullable', 'in:unpaid,expired,cancelled'],
            'program' => ['sometimes', 'nullable', 'string', 'max:255'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $viharaIds = ViharaScopeService::readFilterIds($request);
        $viharas = Vihara::query()
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('id', $viharaIds))
            ->whereNotNull('km_ulid')
            ->get(['id', 'name', 'km_ulid']);

        if ($viharas->isEmpty()) {
            return response()->json([
                'linked' => false,
                'data' => [],
                'summary' => ['count' => 0, 'total_amount' => 0, 'by_status' => []],
                'programs' => [],
                'meta' => ['page' => 1, 'per_page' => 25, 'total' => 0, 'last_page' => 1],
            ]);
        }

        $url = rtrim((string) config('services.km_api.url'), '/');
        $token = (string) config('services.km_api.token');
        if ($url === '' || $token === '') {
            return response()->json(['message' => 'Koneksi ke KalyanaMitta belum dikonfigurasi.'], 503);
        }

        $mode = $data['mode'] ?? 'ytd';
        $year = (int) ($data['year'] ?? now()->year);
        $start = CarbonImmutable::create($year, $mode === 'bulan' ? (int) $data['month'] : 1, 1);
        $end = $mode === 'bulan' ? $start->endOfMonth() : $start->endOfYear();

        $query = array_filter([
            'org_ulids' => $viharas->pluck('km_ulid')->values()->all(),
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'status' => $data['status'] ?? null,
            'program' => $data['program'] ?? null,
            'q' => $data['q'] ?? null,
            'page' => $data['page'] ?? null,
            'per_page' => 25,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $res = Http::withToken($token)->acceptJson()
                ->timeout((int) config('services.km_api.timeout', 10))
                ->get($url.'/api/v1/vihara-finance/donations', $query);
        } catch (Throwable $e) {
            Log::warning('Daftar donasi KM belum dibayar gagal dimuat', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'Data KalyanaMitta sedang tidak bisa dimuat.'], 502);
        }
        if (! $res->successful() || ! is_array($res->json('data'))) {
            Log::warning('Daftar donasi KM belum dibayar gagal dimuat', ['status' => $res->status()]);

            return response()->json(['message' => 'Data KalyanaMitta sedang tidak bisa dimuat.'], 502);
        }

        $names = $viharas->mapWithKeys(fn (Vihara $v) => [strtoupper($v->km_ulid) => $v->name]);
        $body = $res->json();
        $body['data'] = array_map(fn (array $r) => $r + [
            'vihara_name' => $names[strtoupper((string) ($r['org_ulid'] ?? ''))] ?? null,
        ], $body['data']);

        return response()->json(['linked' => true] + $body);
    }
}
