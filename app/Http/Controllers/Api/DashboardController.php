<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KmDonation;
use App\Models\Pembayaran;
use App\Models\Penerimaan;
use App\Models\PettyCashMovement;
use App\Models\TransactionCategory;
use App\Services\KategoriProgram;
use App\Services\TransferKm;
use App\Services\ViharaScopeService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard: tab Ringkasan (summary) dan tab Donasi (donasi).
 *
 * Ringkasan dihitung dari JURNAL, dengan aturan yang sama dengan Laporan
 * Keuangan (LaporanController::netByAccount): jurnal terposting, tanpa saldo
 * awal, asli dan pembaliknya saling meniadakan. Dulu dijumlahkan dari dokumen
 * penerimaan/pengeluaran, sehingga biaya & bunga bank dari Rekonsiliasi serta
 * jurnal manual tidak pernah ikut dan totalnya berbeda dari laporan.
 *
 * Donasi dihitung dari dokumen penerimaan, sama dengan Penerimaan Dana Umat.
 */
class DashboardController extends Controller
{
    /**
     * Label pendek kategori penerimaan untuk dashboard
     * (label COA di model menyertakan "(Tanpa/Dengan Pembatasan)" — terlalu panjang).
     */
    private const PENERIMAAN_LABELS = [
        'dana_operasional' => 'Dana Operasional',
        'dana_paramita'    => 'Dana Paramita',
        'dana_bhikkhu'     => 'Dana Bhikkhu',
        'dana_perayaan'    => 'Dana Perayaan',
    ];

    /** Pendapatan yang tidak punya dokumen penerimaan, jadi tidak punya kategori dana. */
    private const LABEL_JURNAL = 'Lainnya (jurnal & rekonsiliasi)';

    private const SUSPENSE = 'donasi_belum_teridentifikasi';

    /** Kanal penerimaan = digit ke-2 akun pendapatan (41 KM, 42 transfer, 43 tunai). */
    private const KANAL_AKUN = ['41' => 'platform', '42' => 'transfer', '43' => 'tunai'];

    /** Metode penerimaan → kunci asal donasi. */
    private const ASAL_METODE = ['auto_credit' => 'platform', 'transfer' => 'transfer', 'tunai' => 'tunai'];

    /** Nama yang berarti donatur tidak disebut. */
    private const NAMA_KOSONG = ['', '-', 'anonim', 'anonymous', 'nn', 'n.n', 'n.n.', 'tanpa nama'];

    /**
     * Jumlah jurnal, dengan pembalik dihitung −1 supaya transaksi yang
     * dibatalkan tidak ikut terhitung (sama seperti nominalnya).
     */
    private const JUMLAH_JURNAL = "COUNT(DISTINCT je.id) FILTER (WHERE COALESCE(je.reference_type, '') NOT LIKE '%void'"
        . " AND COALESCE(je.reference_type, '') <> '".KategoriProgram::REFERENSI."')"
        . " - COUNT(DISTINCT je.id) FILTER (WHERE je.reference_type LIKE '%void')";

    /** Beban komisi KalyanaMitta. */
    private const AKUN_KOMISI_KM = '7140';

    public function summary(Request $request): JsonResponse
    {
        [$periode, $range] = $this->periode($request);
        $user = $request->user();

        $penerimaan = $this->penerimaan($request, $range);
        $pengeluaran = $this->pengeluaran($request, $range);

        return response()->json([
            'period' => $periode,
            'penerimaan' => $penerimaan,
            'pengeluaran' => $pengeluaran,
            'selisih' => round($penerimaan['total'] - $pengeluaran['total'], 2),
            'tren' => $this->tren($request, $periode['year']),
            // Keadaan hari ini, tidak mengikuti periode. null = tidak berizin.
            'saldo_kas' => $user->can('cash.view') ? $this->saldoKas($request) : null,
            'perlu_dikerjakan' => $this->perluDikerjakan($request),
        ]);
    }

    /** GET /api/dashboard/donasi — statistik donasi (KalyanaMitta + langsung). */
    public function donasi(Request $request): JsonResponse
    {
        [$periode, $range] = $this->periode($request);

        $semua = fn () => DB::table('penerimaan')
            ->where('penerimaan.status', 'posted')
            ->whereBetween('penerimaan.date', $range)
            ->tap(fn ($q) => ViharaScopeService::applyScope($q, $request, 'penerimaan.vihara_id'));
        $donasi = fn () => $semua()->where('penerimaan.category', '!=', self::SUSPENSE);
        $jumlahTotal = 'COUNT(*) AS n, COALESCE(SUM(penerimaan.amount), 0) AS s';

        $total = $donasi()->selectRaw($jumlahTotal)->first();
        $suspense = $semua()->where('penerimaan.category', self::SUSPENSE)->selectRaw($jumlahTotal)->first();
        $donatur = $this->donatur($donasi());

        $perMetode = $donasi()->groupBy('method')->selectRaw("method, {$jumlahTotal}")->get()->keyBy('method');
        $asal = [];
        foreach (self::ASAL_METODE as $metode => $key) {
            $asal[] = [
                'key' => $key,
                'count' => (int) ($perMetode[$metode]->n ?? 0),
                'total' => (float) ($perMetode[$metode]->s ?? 0),
            ];
        }

        $kategori = $donasi()->groupBy('category')->selectRaw("category, {$jumlahTotal}")->orderByDesc('s')->get()
            ->map(fn ($r) => [
                'key' => $r->category, 'label' => self::labelDana($r->category),
                'count' => (int) $r->n, 'total' => (float) $r->s,
            ]);

        $label = DanaUmatController::LABEL_PROGRAM;
        $denganProgram = fn () => $donasi()
            ->leftJoin('km_donations as kd', 'kd.penerimaan_id', '=', 'penerimaan.id')
            ->leftJoin('km_program_groups as g', 'g.id', '=', 'kd.program_group_id');
        $program = $denganProgram()->groupBy(DB::raw($label))
            ->selectRaw("{$label} AS label, {$jumlahTotal}")
            ->orderByDesc('s')->orderBy('label')->get();

        return response()->json([
            'period' => $periode,
            'total' => (float) $total->s,
            'jumlah' => (int) $total->n,
            'rata_rata' => $total->n > 0 ? round((float) $total->s / $total->n, 2) : 0.0,
            'donatur' => $donatur['orang'],
            'tanpa_nama' => $donatur['tanpa_nama'],
            'suspense' => ['total' => (float) $suspense->s, 'count' => (int) $suspense->n],
            'posisi_km' => $this->posisiKm($request, $range),
            'tren' => $this->trenDonasi($donasi(), $periode),
            'asal' => $asal,
            'kategori' => $kategori,
            'jumlah_program' => $program->count(),
            'program' => $program->take(5)->map(fn ($r) => [
                'label' => $r->label, 'count' => (int) $r->n, 'total' => (float) $r->s,
            ])->values(),
            'terbaru' => $denganProgram()
                ->orderByDesc('penerimaan.date')->orderByDesc('penerimaan.id')->limit(5)
                ->selectRaw("penerimaan.id, penerimaan.date, penerimaan.source_name, penerimaan.method, penerimaan.amount, {$label} AS program")
                ->get()
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'tanggal' => substr((string) $r->date, 0, 10),
                    'donatur' => $r->source_name,
                    'program' => $r->program,
                    'asal' => self::ASAL_METODE[$r->method] ?? $r->method,
                    'total' => (float) $r->amount,
                ]),
        ]);
    }

    /** @return array{0: array{mode: string, year: int, month: ?int}, 1: array{0: string, 1: string}} */
    private function periode(Request $request): array
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'in:ytd,bulan'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required_if:mode,bulan', 'integer', 'min:1', 'max:12'],
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
        ]);

        $mode = $data['mode'] ?? 'ytd';
        $year = (int) ($data['year'] ?? now()->year);
        $month = $mode === 'bulan' ? (int) $data['month'] : null;

        $start = CarbonImmutable::create($year, $month ?? 1, 1);
        $end = $mode === 'bulan' ? $start->endOfMonth() : $start->endOfYear();

        return [
            ['mode' => $mode, 'year' => $year, 'month' => $month],
            [$start->toDateString(), $end->toDateString()],
        ];
    }

    // ---------- Ringkasan (dari jurnal) ----------

    /** Baris jurnal terposting dalam jangkauan akun; baris tingkat yayasan ikut bila berhak. */
    private function jurnal(Request $request): Builder
    {
        return DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->whereNotNull('je.posted_at')
            ->tap(fn ($q) => ViharaScopeService::applyScope($q, $request, 'je.vihara_id', true));
    }

    /** Mutasi pendapatan (4) atau beban (5, 6, 7) dalam rentang tanggal, tanpa saldo awal. */
    private function mutasi(Request $request, array $range, array $prefix): Builder
    {
        return $this->jurnal($request)
            ->where('je.saldo_awal', false)
            ->whereBetween('je.entry_date', $range)
            ->whereIn(DB::raw('LEFT(jl.account_code, 1)'), $prefix);
    }

    private function penerimaan(Request $request, array $range): array
    {
        // Kategori dana dibaca dari dokumennya; akun pendapatan hanya
        // membedakan tanpa/dengan pembatasan.
        $rows = $this->mutasi($request, $range, ['4'])
            ->leftJoin('penerimaan as p', fn ($j) => $j->on('p.id', '=', 'je.reference_id')
                ->whereIn('je.reference_type', ['penerimaan', 'penerimaan_void', 'penerimaan_reklas', 'penerimaan_reklas_void', KategoriProgram::REFERENSI]))
            ->groupBy('p.category', DB::raw('LEFT(jl.account_code, 2)'))
            ->selectRaw('p.category, LEFT(jl.account_code, 2) AS kanal, SUM(jl.credit - jl.debit) AS total, '.self::JUMLAH_JURNAL.' AS jumlah')
            ->get();

        $channels = array_fill_keys(['platform', 'transfer', 'tunai', 'lainnya'], ['total' => 0.0, 'count' => 0]);
        $kategori = [];
        foreach ($rows as $r) {
            $kanal = self::KANAL_AKUN[$r->kanal] ?? 'lainnya';
            $channels[$kanal]['total'] += (float) $r->total;
            $channels[$kanal]['count'] += (int) $r->jumlah;

            $key = $r->category ?? 'jurnal';
            $kategori[$key] ??= [
                'category' => $key,
                'label' => $r->category !== null ? self::labelDana($r->category) : self::LABEL_JURNAL,
                'count' => 0, 'total' => 0.0,
            ];
            $kategori[$key]['count'] += (int) $r->jumlah;
            $kategori[$key]['total'] += (float) $r->total;
        }

        // Donasi belum teridentifikasi = kewajiban (2310), belum diakui pendapatan.
        $suspense = Penerimaan::query()
            ->where('status', 'posted')->where('category', self::SUSPENSE)
            ->whereBetween('date', $range)
            ->tap(fn ($q) => ViharaScopeService::applyScope($q, $request))
            ->toBase()->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS s')->first();

        return [
            'total' => round((float) $rows->sum('total'), 2),
            'count' => (int) $rows->sum('jumlah'),
            'by_channel' => $channels,
            'by_category' => self::urutkan($kategori),
            'suspense' => ['total' => (float) $suspense->s, 'count' => (int) $suspense->n],
        ];
    }

    private function pengeluaran(Request $request, array $range): array
    {
        // Kas kecil tetap satu baris sendiri supaya terlihat dari mana
        // angkanya datang (FV-61 poin 4); selebihnya per akun beban.
        $kasKecil = "COALESCE(je.reference_type, '') LIKE 'petty_cash%'";
        $rows = $this->mutasi($request, $range, ['5', '6', '7'])
            ->groupBy(DB::raw("CASE WHEN {$kasKecil} THEN 'kas_kecil' ELSE jl.account_code END"))
            ->selectRaw("CASE WHEN {$kasKecil} THEN 'kas_kecil' ELSE jl.account_code END AS kunci, "
                .'SUM(jl.debit - jl.credit) AS total, '.self::JUMLAH_JURNAL.' AS jumlah')
            ->get();
        $nama = DB::table('accounts')->whereIn('code', $rows->pluck('kunci'))->pluck('name', 'code');

        $baris = $rows->map(fn ($r) => [
            'dana' => $r->kunci === 'kas_kecil' ? 'Kas Kecil' : ($nama[$r->kunci] ?? $r->kunci),
            'count' => (int) $r->jumlah,
            'total' => (float) $r->total,
        ])->all();

        return [
            'total' => round((float) $rows->sum('total'), 2),
            'count' => (int) $rows->sum('jumlah'),
            // Bagian dari total di atas; disebut di kartu Total pengeluaran.
            'komisi_km' => round((float) $rows->where('kunci', self::AKUN_KOMISI_KM)->sum('total'), 2),
            'by_dana' => self::urutkan($baris),
        ];
    }

    /** Penerimaan & pengeluaran tiap bulan dalam satu tahun — selalu 12 baris. */
    private function tren(Request $request, int $year): array
    {
        $rows = $this->mutasi($request, ["{$year}-01-01", "{$year}-12-31"], ['4', '5', '6', '7'])
            ->groupBy(DB::raw('EXTRACT(MONTH FROM je.entry_date)'))
            ->selectRaw('EXTRACT(MONTH FROM je.entry_date)::int AS bulan')
            ->selectRaw("COALESCE(SUM(jl.credit - jl.debit) FILTER (WHERE jl.account_code LIKE '4%'), 0) AS masuk")
            ->selectRaw("COALESCE(SUM(jl.debit - jl.credit) FILTER (WHERE jl.account_code NOT LIKE '4%'), 0) AS keluar")
            ->get()->keyBy('bulan');

        return array_map(fn (int $b) => [
            'bulan' => $b,
            'masuk' => (float) ($rows[$b]->masuk ?? 0),
            'keluar' => (float) ($rows[$b]->keluar ?? 0),
        ], range(1, 12));
    }

    /** Kas & setara kas per hari ini: aset 11xx kecuali Piutang KalyanaMitta (sama dengan Posisi Keuangan). */
    private function saldoKas(Request $request): array
    {
        $hariIni = now()->toDateString();
        $kode = DB::table('accounts')->where('type', 'asset')->where('is_header', false)
            ->where('code', 'like', '11%')->where('code', '!=', '1160')->pluck('code');

        return [
            'total' => round((float) $this->jurnal($request)
                ->whereIn('jl.account_code', $kode)
                ->where('je.entry_date', '<=', $hariIni)
                ->sum(DB::raw('jl.debit - jl.credit')), 2),
            'per' => $hariIni,
        ];
    }

    /** Pekerjaan yang menunggu hari ini; bagian yang tidak diizinkan bernilai null. */
    private function perluDikerjakan(Request $request): array
    {
        $user = $request->user();
        $km = $user->can('penerimaan.view')
            ? TransferKm::menunggu(now()->toDateString(), ViharaScopeService::readFilterIds($request))
            : ['di_km' => null, 'ditransfer' => null];

        // Sama dengan isi menu Persetujuan: penerimaan & pengeluaran yang
        // diajukan, dan kas kecil yang belum diposting.
        $antrean = array_filter([
            $user->can('penerimaan.approve') ? Penerimaan::query()->where('status', 'submitted') : null,
            $user->can('pembayaran.approve') ? Pembayaran::query()->where('status', 'submitted') : null,
            $user->can('petty_cash.approve') ? PettyCashMovement::query()->where('status', 'draft') : null,
        ]);

        return $km + [
            'persetujuan' => $antrean === [] ? null : array_sum(array_map(
                fn ($q) => $q->tap(fn ($w) => ViharaScopeService::applyScope($w, $request))->count(),
                $antrean,
            )),
        ];
    }

    // ---------- Donasi (dari dokumen penerimaan) ----------

    /**
     * Jumlah donatur: nomor telepon (angka saja, 62/0 di depan disamakan),
     * atau nama bila nomornya kosong. Perkiraan — orang yang sama bisa
     * memakai nomor lain.
     *
     * @return array{orang: int, tanpa_nama: int}
     */
    private function donatur(Builder $donasi): array
    {
        $kosong = implode(',', array_fill(0, count(self::NAMA_KOSONG), '?'));
        $telepon = "NULLIF(REGEXP_REPLACE(REGEXP_REPLACE(COALESCE(penerimaan.source_phone, ''), '\\D', '', 'g'), '^(62|0)+', ''), '')";
        $nama = "LOWER(TRIM(COALESCE(payees.name, penerimaan.source_name, '')))";
        $kunci = "COALESCE('t' || {$telepon}, CASE WHEN {$nama} IN ({$kosong}) THEN NULL ELSE 'n' || {$nama} END)";

        $r = DB::query()->fromSub(
            $donasi->leftJoin('payees', 'payees.id', '=', 'penerimaan.source_payee_id')
                ->selectRaw("{$kunci} AS kunci", self::NAMA_KOSONG),
            'd',
        )->selectRaw('COUNT(DISTINCT kunci) AS orang, COUNT(*) FILTER (WHERE kunci IS NULL) AS tanpa_nama')->first();

        return ['orang' => (int) $r->orang, 'tanpa_nama' => (int) $r->tanpa_nama];
    }

    /** Posisi uang donasi KM dalam periode, sama dengan kartu di Penerimaan Dana Umat. */
    private function posisiKm(Request $request, array $range): array
    {
        $rows = DB::table('km_donations')
            ->join('penerimaan as p', 'p.id', '=', 'km_donations.penerimaan_id')
            ->where('p.status', 'posted')
            ->whereBetween('p.date', $range)
            ->tap(fn ($q) => ViharaScopeService::applyScope($q, $request, 'km_donations.vihara_id'))
            ->groupBy('km_donations.status')
            ->selectRaw('km_donations.status, COUNT(*) AS n, SUM(km_donations.amount) AS s')
            ->get()->keyBy('status');

        return array_map(
            fn (string $s) => ['jumlah' => (int) ($rows[$s]->n ?? 0), 'total' => (float) ($rows[$s]->s ?? 0)],
            array_combine(array_keys(KmDonation::STATUS_LABELS), array_keys(KmDonation::STATUS_LABELS)),
        );
    }

    /** Per bulan untuk satu tahun, per hari untuk satu bulan; periode kosong tetap ada dengan nilai 0. */
    private function trenDonasi(Builder $donasi, array $periode): array
    {
        $bagian = $periode['mode'] === 'bulan' ? 'DAY' : 'MONTH';
        $akhir = $periode['mode'] === 'bulan'
            ? CarbonImmutable::create($periode['year'], $periode['month'], 1)->daysInMonth : 12;
        $rows = $donasi->groupBy(DB::raw("EXTRACT({$bagian} FROM penerimaan.date)"))
            ->selectRaw("EXTRACT({$bagian} FROM penerimaan.date)::int AS ke, COUNT(*) AS n, SUM(penerimaan.amount) AS s")
            ->get()->keyBy('ke');

        return array_map(fn (int $i) => [
            'ke' => $i, 'total' => (float) ($rows[$i]->s ?? 0), 'jumlah' => (int) ($rows[$i]->n ?? 0),
        ], range(1, $akhir));
    }

    // ---------- pembantu ----------

    private static function labelDana(string $kategori): string
    {
        return self::PENERIMAAN_LABELS[$kategori] ?? TransactionCategory::labelPenerimaan($kategori) ?? $kategori;
    }

    /** Buang baris yang saling meniadakan, terbesar dulu. */
    private static function urutkan(array $baris): array
    {
        $baris = array_values(array_filter($baris, fn ($b) => abs($b['total']) >= 0.005));
        usort($baris, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $baris;
    }
}
