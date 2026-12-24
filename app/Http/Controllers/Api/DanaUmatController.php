<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Penerimaan;
use App\Services\ViharaScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Penerimaan Dana Umat — rekap penerimaan posted per kategori dana
 * (donasi belum teridentifikasi tidak termasuk). Periode YTD/bulanan,
 * semantik sama dengan /api/dashboard.
 */
class DanaUmatController extends Controller
{
    /** Urutan kategori tetap sesuai mockup. */
    private const CATEGORY_ORDER = ['dana_perayaan', 'dana_operasional', 'dana_bhikkhu', 'dana_paramita'];

    private const LABELS = [
        'dana_perayaan'    => 'Dana Perayaan',
        'dana_operasional' => 'Dana Operasional',
        'dana_bhikkhu'     => 'Dana Bhikkhu',
        'dana_paramita'    => 'Dana Paramita',
    ];

    /**
     * Label program: kelompok program KM (alias g) untuk donasi KalyanaMitta,
     * Nama Penerimaan (master) untuk input manual. Dipakai juga Dashboard.
     */
    public const LABEL_PROGRAM = "COALESCE(g.name, penerimaan.name, CASE WHEN penerimaan.method = 'auto_credit' THEN '(tanpa nama program)' ELSE '(tanpa nama)' END)";

    /** Batas baris detail per kategori. */
    private const ROWS_CAP = 100;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'in:ytd,bulan'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required_if:mode,bulan', 'integer', 'min:1', 'max:12'],
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
            'source' => ['sometimes', 'nullable', 'in:km,manual'],
        ]);
        $source = $data['source'] ?? null;

        $viharaIds = ViharaScopeService::readFilterIds($request);

        $mode = $data['mode'] ?? 'ytd';
        $year = (int) ($data['year'] ?? now()->year);
        $month = $mode === 'bulan' ? (int) $data['month'] : null;

        $start = CarbonImmutable::create($year, $month ?? 1, 1);
        $end = $mode === 'bulan' ? $start->endOfMonth() : $start->endOfYear();
        $range = [$start->toDateString(), $end->toDateString()];

        $base = fn () => Penerimaan::query()
            ->where('penerimaan.status', 'posted')
            ->whereBetween('penerimaan.date', $range)
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('penerimaan.vihara_id', $viharaIds))
            ->when($source === 'km', fn ($q) => $q->where('penerimaan.method', 'auto_credit'))
            ->when($source === 'manual', fn ($q) => $q->where('penerimaan.method', '!=', 'auto_credit'));

        $programLabel = self::LABEL_PROGRAM;
        $withProgram = fn ($q) => $q
            ->leftJoin('km_donations as kd', 'kd.penerimaan_id', '=', 'penerimaan.id')
            ->leftJoin('km_program_groups as g', 'g.id', '=', 'kd.program_group_id');

        // Count + total dihitung atas seluruh set (bukan hanya baris yang di-cap).
        $agg = $base()
            ->whereIn('category', self::CATEGORY_ORDER)
            ->groupBy('category')
            ->select('category', DB::raw('COUNT(*) AS tx_count'), DB::raw('SUM(amount) AS tx_total'))
            ->get()
            ->keyBy('category');

        // Ringkasan per program untuk tiap kategori (atas seluruh set).
        $programs = $withProgram($base())
            ->whereIn('penerimaan.category', self::CATEGORY_ORDER)
            ->groupBy('penerimaan.category', DB::raw($programLabel))
            ->select([
                'penerimaan.category',
                DB::raw("{$programLabel} AS label"),
                DB::raw('COUNT(*) AS tx_count'),
                DB::raw('SUM(penerimaan.amount) AS tx_total'),
                DB::raw("SUM(CASE WHEN penerimaan.method = 'auto_credit' THEN 1 ELSE 0 END) AS km_count"),
            ])
            ->orderByDesc('tx_total')
            ->get()
            ->groupBy('category');

        $categories = [];
        foreach (self::CATEGORY_ORDER as $category) {
            $rows = $withProgram($base())
                ->where('penerimaan.category', $category)
                ->orderByDesc('penerimaan.date')->orderByDesc('penerimaan.id')
                ->limit(self::ROWS_CAP)
                ->get([
                    'penerimaan.id', 'penerimaan.date', 'penerimaan.name', 'penerimaan.source_name', 'penerimaan.source_phone',
                    'penerimaan.received_by', 'penerimaan.method', 'penerimaan.description', 'penerimaan.amount',
                    'g.name as program_name', 'kd.name as program_session',
                ])
                ->map(fn (Penerimaan $r) => [
                    'id' => $r->id,
                    'date' => $r->date->toDateString(),
                    'name' => $r->name,
                    'donor' => $r->source_name,
                    'donor_phone' => $r->source_phone,
                    'received_by' => $r->received_by,
                    'method' => $r->method,
                    'source' => $r->method === 'auto_credit' ? 'km' : 'manual',
                    'description' => $r->description,
                    'amount' => $r->amount,
                    'program' => $r->method === 'auto_credit'
                        ? ($r->program_name ?? $r->name ?? '(tanpa nama program)')
                        : ($r->name ?? null),
                    'program_session' => $r->method === 'auto_credit' ? $r->program_session : null,
                ])
                ->values();

            $categories[] = [
                'category' => $category,
                'label' => self::LABELS[$category],
                'count' => (int) ($agg[$category]->tx_count ?? 0),
                'total' => number_format((float) ($agg[$category]->tx_total ?? 0), 2, '.', ''),
                'programs' => ($programs[$category] ?? collect())->map(fn ($p) => [
                    'label' => $p->label,
                    'count' => (int) $p->tx_count,
                    'km_count' => (int) $p->km_count,
                    'total' => number_format((float) $p->tx_total, 2, '.', ''),
                ])->values(),
                'rows' => $rows,
            ];
        }

        return response()->json([
            'period' => ['mode' => $mode, 'year' => $year, 'month' => $month],
            'source' => $source,
            'categories' => $categories,
        ]);
    }
}
