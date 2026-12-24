<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KmDonation;
use App\Models\KmProgramAlias;
use App\Models\KmProgramGroup;
use App\Models\KmProgramKategori;
use App\Models\TransactionName;
use App\Models\Vihara;
use App\Services\KategoriProgram;
use App\Services\KmProgramGrouper;
use App\Services\ViharaScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Donasi KalyanaMitta per kelompok program.
 *
 * Melihat: penerimaan.view, dibatasi jangkauan organisasi pengguna dan
 * periode (YTD/bulanan, sama dengan dashboard). Mengubah kelompok (ganti
 * nama, gabung) berlaku untuk semua organisasi, jadi khusus operator (km.map).
 */
class KmProgramController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $q = $this->scoped($request);

        $rows = (clone $q)
            ->leftJoin('km_program_groups as g', 'g.id', '=', 'km_donations.program_group_id')
            ->groupBy('km_donations.program_group_id', 'g.name')
            ->select([
                'km_donations.program_group_id as id',
                'g.name as name',
                DB::raw('COUNT(*) as donation_count'),
                DB::raw('SUM(km_donations.amount) as total'),
                DB::raw('COUNT(DISTINCT km_donations.name) as session_count'),
                DB::raw("STRING_AGG(DISTINCT km_donations.category, ',') as categories"),
                DB::raw("SUM(CASE WHEN km_donations.status = 'paid' THEN km_donations.amount ELSE 0 END) as total_paid"),
                DB::raw("SUM(CASE WHEN km_donations.status = 'ditransfer' THEN km_donations.amount ELSE 0 END) as total_ditransfer"),
                DB::raw("SUM(CASE WHEN km_donations.status = 'settled' THEN km_donations.amount ELSE 0 END) as total_settled"),
                DB::raw('MAX(p.date) as last_date'),
            ])
            ->orderByDesc('total')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id !== null ? (int) $r->id : 0,
                'name' => $r->name ?? '(tanpa nama program)',
                'donation_count' => (int) $r->donation_count,
                'session_count' => (int) $r->session_count,
                'total' => round((float) $r->total, 2),
                'categories' => array_values(array_filter(explode(',', (string) $r->categories))),
                'total_paid' => round((float) $r->total_paid, 2),
                'total_ditransfer' => round((float) $r->total_ditransfer, 2),
                'total_settled' => round((float) $r->total_settled, 2),
                'last_date' => $r->last_date,
            ]);

        // Ringkasan per status untuk kartu filter: ikut cari & kategori, tetapi
        // tidak ikut filter status itu sendiri (supaya kartu lain tetap terisi).
        $byStatus = $this->scoped($request, withStatus: false)
            ->groupBy('km_donations.status')
            ->selectRaw('km_donations.status, COUNT(*) as n, SUM(km_donations.amount) as s')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->status => ['count' => (int) $r->n, 'amount' => round((float) $r->s, 2)]]);
        $neto = $this->netoPerStatus($this->scoped($request, withStatus: false));
        $kosong = ['komisi' => null, 'neto' => null];

        return response()->json([
            'data' => $rows,
            'total' => round((float) $rows->sum('total'), 2),
            'donation_count' => (int) $rows->sum('donation_count'),
            'by_status' => collect(array_keys(KmDonation::STATUS_LABELS))
                ->mapWithKeys(fn ($k) => [$k => ($byStatus[$k] ?? ['count' => 0, 'amount' => 0.0]) + ($neto[$k] ?? $kosong)]),
        ]);
    }

    /** Rincian donasi satu kelompok; id 0 = donasi tanpa nama program. */
    public function donations(Request $request, int $group): JsonResponse
    {
        $q = $this->scoped($request)
            ->when($group === 0, fn ($w) => $w->whereNull('km_donations.program_group_id'))
            ->when($group !== 0, fn ($w) => $w->where('km_donations.program_group_id', $group))
            ->leftJoin('viharas as v', 'v.id', '=', 'km_donations.vihara_id')
            ->orderByDesc('p.date')->orderByDesc('km_donations.id')
            ->limit(500)
            ->get([
                'km_donations.id', 'km_donations.ref', 'km_donations.name as session', 'km_donations.category',
                'km_donations.donor_name', 'km_donations.donor_phone', 'km_donations.amount', 'km_donations.status',
                'p.date', 'p.code as penerimaan_code', 'p.id as penerimaan_id', 'v.code as vihara_code', 'v.name as vihara_name',
            ])
            ->map(fn ($r) => [
                'id' => $r->id,
                'ref' => $r->ref,
                'session' => $r->session,
                'category' => $r->category,
                'donor_name' => $r->donor_name,
                'donor_phone' => $r->donor_phone,
                'amount' => round((float) $r->amount, 2),
                'status' => $r->status,
                'status_label' => KmDonation::STATUS_LABELS[$r->status] ?? $r->status,
                'date' => $r->date,
                'penerimaan_id' => $r->penerimaan_id,
                'penerimaan_code' => $r->penerimaan_code,
                'vihara_code' => $r->vihara_code,
                'vihara_name' => $r->vihara_name,
            ]);

        return response()->json(['data' => $q]);
    }

    /** Ganti nama / tautkan ke master Nama Penerimaan. Khusus operator. */
    public function update(Request $request, KmProgramGroup $group): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'transaction_name_id' => ['sometimes', 'nullable', 'integer', 'exists:transaction_names,id'],
        ]);
        if (isset($data['transaction_name_id'])
            && TransactionName::whereKey($data['transaction_name_id'])->value('type') !== 'penerimaan') {
            throw ValidationException::withMessages(['transaction_name_id' => ['Pilih Nama Penerimaan, bukan nama pengeluaran.']]);
        }

        DB::transaction(function () use ($group, $data) {
            if (isset($data['name'])) {
                $data['name'] = trim($data['name']);
                // Nama baru juga dikenali sebagai penulisan program ini.
                $key = KmProgramGrouper::key($data['name']);
                $alias = KmProgramAlias::where('key', $key)->first();
                if ($alias && $alias->group_id !== $group->id) {
                    throw ValidationException::withMessages([
                        'name' => ['Nama ini sudah dipakai kelompok lain — gunakan Gabungkan.'],
                    ]);
                }
                if (! $alias && $key !== '') {
                    KmProgramAlias::create(['key' => $key, 'group_id' => $group->id]);
                }
            }
            $group->update($data);
            KmProgramGrouper::apply($group->donations()->get());
        });

        return response()->json($group->fresh());
    }

    /** Gabungkan kelompok ini ke kelompok lain. Khusus operator. */
    public function merge(Request $request, KmProgramGroup $group): JsonResponse
    {
        $data = $request->validate([
            'into_id' => ['required', 'integer', 'exists:km_program_groups,id'],
        ]);
        if ((int) $data['into_id'] === $group->id) {
            throw ValidationException::withMessages(['into_id' => ['Pilih kelompok lain.']]);
        }
        $into = KmProgramGroup::findOrFail($data['into_id']);

        $moved = DB::transaction(function () use ($group, $into) {
            KmProgramAlias::where('group_id', $group->id)->update(['group_id' => $into->id]);
            $ids = $group->donations()->pluck('id');
            KmDonation::whereIn('id', $ids)->update(['program_group_id' => $into->id]);
            if (! $into->transaction_name_id && $group->transaction_name_id) {
                $into->update(['transaction_name_id' => $group->transaction_name_id]);
            }
            KategoriProgram::gabung($group, $into);
            $group->delete();
            KmProgramGrouper::apply(KmDonation::whereIn('id', $ids)->get());

            return $ids->count();
        });

        Log::info('Kelompok program KM digabung', [
            'from' => $group->id, 'from_name' => $group->name, 'into' => $into->id,
            'donations' => $moved, 'user_id' => $request->user()->id,
        ]);

        return response()->json(['group' => $into->fresh(), 'moved' => $moved]);
    }

    /** Kategori dana program ini per organisasi, isi donasinya, dan riwayatnya. */
    public function kategori(Request $request, KmProgramGroup $group): JsonResponse
    {
        $viharaIds = $request->user()->allowedViharaIds();
        $jangkauan = fn ($q, string $kolom = 'vihara_id') => $q->when($viharaIds !== null, fn ($w) => $w->whereIn($kolom, $viharaIds));

        $donasi = KmDonation::query()
            ->join('penerimaan as p', 'p.id', '=', 'km_donations.penerimaan_id')
            ->where('p.status', 'posted')
            ->where('km_donations.program_group_id', $group->id)
            ->tap(fn ($q) => $jangkauan($q, 'km_donations.vihara_id'))
            ->leftJoin('accounting_periods as t', fn ($j) => $j->on('t.entity_id', '=', 'p.entity_id')
                ->whereRaw('t.year = EXTRACT(YEAR FROM p.date) AND t.month = EXTRACT(MONTH FROM p.date)')
                ->where('t.status', 'closed'))
            ->groupBy('km_donations.vihara_id', 'km_donations.category', 'km_donations.kategori_km')
            ->orderByDesc(DB::raw('SUM(km_donations.amount)'))
            ->selectRaw('km_donations.vihara_id, km_donations.category, km_donations.kategori_km, COUNT(*) as n, SUM(km_donations.amount) as s')
            ->selectRaw('COUNT(t.id) as n_tutup, COALESCE(SUM(km_donations.amount) FILTER (WHERE t.id IS NOT NULL), 0) as s_tutup')
            ->toBase()->get()->groupBy('vihara_id');
        $riwayat = KmProgramKategori::with('vihara:id,code,name', 'user:id,name')
            ->where('program_group_id', $group->id)->tap($jangkauan)->latest('id')->get();
        $berlaku = $riwayat->unique('vihara_id')->keyBy('vihara_id');

        $organisasi = Vihara::query()
            ->whereIn('id', $donasi->keys()->merge($berlaku->keys())->unique())
            ->orderBy('name')->get(['id', 'code', 'name']);

        return response()->json([
            'program' => ['id' => $group->id, 'name' => $group->name],
            'organisasi' => $organisasi->map(fn (Vihara $v) => [
                'vihara_id' => $v->id,
                'code' => $v->code,
                'name' => $v->name,
                'kategori' => $berlaku->get($v->id)?->kategori,
                'donasi' => ($donasi[$v->id] ?? collect())->map(fn ($r) => [
                    'category' => $r->category,
                    'kategori_km' => $r->kategori_km,
                    'count' => (int) $r->n,
                    'total' => round((float) $r->s, 2),
                    'terkunci' => (int) $r->n_tutup,
                    'total_terkunci' => round((float) $r->s_tutup, 2),
                ])->values(),
            ]),
            'riwayat' => $riwayat->take(20)->map(fn (KmProgramKategori $r) => [
                'id' => $r->id,
                'vihara_id' => $r->vihara_id,
                'vihara_name' => $r->vihara?->name,
                'kategori' => $r->kategori,
                'dipindahkan' => $r->dipindahkan,
                'total' => (float) $r->total,
                'oleh' => $r->user?->name,
                'pada' => $r->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** Atur kategori dana program ini di satu organisasi; kategori null = ikut KM. */
    public function aturKategori(Request $request, KmProgramGroup $group): JsonResponse
    {
        $data = $request->validate([
            'vihara_id' => ['required', 'integer', 'exists:viharas,id'],
            'kategori' => ['present', 'nullable', Rule::in(KategoriProgram::PILIHAN)],
            'pindahkan' => ['sometimes', 'boolean'],
        ]);
        ViharaScopeService::guardRecord($request, (int) $data['vihara_id']);

        return response()->json(KategoriProgram::atur(
            $group, Vihara::findOrFail($data['vihara_id']), $data['kategori'], (bool) ($data['pindahkan'] ?? false), $request->user(),
        ));
    }

    // ------------------------------------------------------------------

    /**
     * Potongan & neto KM atas donasi yang tersaring, per status.
     *
     * Yang sudah ditransfer memakai potongan transfernya, jadi hanya diisi
     * bila semua transfer yang tersentuh tampil utuh; kalau sebagian donasinya
     * tersaring (pencarian, kategori, periode), statusnya tidak dimasukkan.
     * Yang masih di KM memakai potongan per donasi, dan hanya diisi bila
     * potongan semua donasinya diketahui.
     *
     * @return array<string, array{komisi: float, neto: float}>
     */
    private function netoPerStatus($q): array
    {
        $baris = $q
            ->leftJoin('km_settlements as s', 's.id', '=', 'km_donations.settlement_id')
            ->groupBy('km_donations.status', 's.id', 's.komisi', 's.net')
            ->selectRaw('km_donations.status, s.id as sid, s.komisi, s.net, COUNT(*) as n')
            ->selectRaw('(SELECT COUNT(*) FROM km_donations x WHERE x.settlement_id = s.id) as semua')
            ->selectRaw('COUNT(km_donations.komisi) as diketahui, SUM(km_donations.komisi) as potongan, SUM(km_donations.amount) as donasi')
            ->toBase()->get();
        [$diKm, $transfer] = $baris->partition(fn ($r) => $r->status === KmDonation::STATUS_PAID);

        $hasil = $transfer->groupBy('status')
            ->filter(fn ($g) => $g->every(fn ($r) => $r->sid !== null && (int) $r->n === (int) $r->semua))
            ->map(fn ($g) => [
                'komisi' => round((float) $g->sum('komisi'), 2),
                'neto' => round((float) $g->sum('net'), 2),
            ])
            ->all();
        if ($diKm->isNotEmpty() && $diKm->every(fn ($r) => (int) $r->diketahui === (int) $r->n)) {
            $komisi = (float) $diKm->sum('potongan');
            $hasil[KmDonation::STATUS_PAID] = [
                'komisi' => round($komisi, 2),
                'neto' => round((float) $diKm->sum('donasi') - $komisi, 2),
            ];
        }

        return $hasil;
    }

    /**
     * km_donations dalam jangkauan & periode pengguna, join penerimaan posted.
     *
     * Filter opsional: `cari` (no. pesanan, kode penerimaan, donatur, no.
     * telepon, nama program), `kategori` (kategori dana), `status` (posisi
     * uang: paid / ditransfer / settled).
     */
    private function scoped(Request $request, bool $withStatus = true)
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'in:ytd,bulan'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required_if:mode,bulan', 'integer', 'min:1', 'max:12'],
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
            'cari' => ['sometimes', 'nullable', 'string', 'max:100'],
            'kategori' => ['sometimes', 'nullable', 'in:dana_operasional,dana_paramita,dana_bhikkhu,dana_perayaan'],
            'status' => ['sometimes', 'nullable', 'in:' . implode(',', array_keys(KmDonation::STATUS_LABELS))],
        ]);
        $cari = trim((string) ($data['cari'] ?? ''));
        $like = '%' . addcslashes($cari, '%_\\') . '%';
        $viharaIds = ViharaScopeService::readFilterIds($request);

        $mode = $data['mode'] ?? 'ytd';
        $year = (int) ($data['year'] ?? now()->year);
        $start = CarbonImmutable::create($year, $mode === 'bulan' ? (int) $data['month'] : 1, 1);
        $end = $mode === 'bulan' ? $start->endOfMonth() : $start->endOfYear();

        return KmDonation::query()
            ->join('penerimaan as p', 'p.id', '=', 'km_donations.penerimaan_id')
            ->where('p.status', 'posted')
            ->whereBetween('p.date', [$start->toDateString(), $end->toDateString()])
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('km_donations.vihara_id', $viharaIds))
            ->when(! empty($data['kategori']), fn ($q) => $q->where('km_donations.category', $data['kategori']))
            ->when($withStatus && ! empty($data['status']), fn ($q) => $q->where('km_donations.status', $data['status']))
            ->when($cari !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('km_donations.ref', 'ilike', $like)
                ->orWhere('p.code', 'ilike', $like)
                ->orWhere('km_donations.donor_name', 'ilike', $like)
                ->orWhere('km_donations.donor_phone', 'ilike', $like)
                ->orWhere('km_donations.name', 'ilike', $like)
                ->orWhereIn('km_donations.program_group_id', KmProgramGroup::query()
                    ->select('id')->where('name', 'ilike', $like))));
    }
}
