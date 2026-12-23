<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BankStatementLine;
use App\Models\KmSettlement;
use App\Models\Penerimaan;
use App\Models\ReconciliationRun;
use App\Models\Vihara;
use App\Models\ViharaBankAccount;
use App\Services\BankReconMatchingService;
use App\Services\KmRekonNotifier;
use App\Services\KmSettlementPosting;
use App\Services\BankStatementImportService;
use App\Services\ContohRekeningKoran;
use App\Services\PeriodLockService;
use App\Services\RekeningJurnal;
use App\Services\RekonPosting;
use App\Services\TransferKm;
use App\Services\ViharaScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Rekonsiliasi — 3 area sesuai mockup:
 * 1. Rekonsiliasi Bank per rekening fisik (run per rekening per bulan,
 *    statement lines manual/import, auto-matcher, complete).
 * 2. Piutang KalyanaMitta 1160 (read-only; per-donasi dari
 *    km_donations / km_settlements — webhook KM Finance, lihat
 *    KmWebhookController). Settlement KM baru settled saat transfernya
 *    dicocokkan di rekonsiliasi bank (area 1) dan pasangannya di-approve.
 * 3. Suspense 2310 (daftar donasi belum teridentifikasi; reklasifikasi ada
 *    di PenerimaanController::reklasifikasi).
 */
class ReconciliationController extends Controller
{
    // ------------------------------------------------------------------
    // 1. Rekonsiliasi Bank
    // ------------------------------------------------------------------

    public function index(Request $request): JsonResponse
    {
        $viharaIds = ViharaScopeService::readFilterIds($request);

        $runs = ReconciliationRun::query()
            ->with('bankAccount:id,bank_name,account_number')
            ->withCount([
                'bankLines as statement_count',
                'bankLines as matched_count' => fn ($q) => $q->whereNotNull('matched_type'),
            ])
            // Rekonsiliasi baru tingkat yayasan (vihara_id NULL, FV-36);
            // yang lama masih menunjuk viharanya masing-masing.
            // Rekonsiliasi tingkat yayasan hanya milik yayasan user: tabel ini
            // tidak punya kolom yayasan, jadi dilihat dari pemilik rekeningnya
            // (FV-62).
            ->when($viharaIds !== null, fn ($q) => $q->where(
                fn ($w) => $w->whereIn('vihara_id', $viharaIds)
                    ->when(
                        $request->user()->canSeeYayasanLevel(),
                        fn ($y) => $y->orWhere(fn ($z) => $z->whereNull('vihara_id')
                            ->when(
                                ! $request->user()->isGlobalScope(),
                                fn ($e) => $e->whereIn(
                                    'bank_account_id',
                                    \App\Models\ViharaBankAccount::query()
                                        ->select('id')
                                        ->where('entity_id', $request->user()->entity_id ?? -1),
                                ),
                            )),
                    ),
            ))
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ReconciliationRun $run) => [
                'id' => $run->id,
                'code' => $run->code,
                'bank_account_id' => $run->bank_account_id,
                'bank_label' => $run->bankAccount?->label(),
                'period_month' => $run->period_month,
                'status' => $run->status,
                'statement_count' => (int) $run->statement_count,
                'matched_count' => (int) $run->matched_count,
                'system_count' => count(BankReconMatchingService::systemRows($run)),
                'bank_closing_balance' => $run->bank_closing_balance,
                'completed_at' => $run->completed_at?->toIso8601String(),
            ])
            ->values();

        return response()->json([
            'runs' => $runs,
            'banks' => $this->bankSummaries($viharaIds),
        ]);
    }

    /** Saldo buku per rekening (rumus sama dengan /api/kas-bank) + run terakhir. */
    private function bankSummaries(?array $viharaIds): array
    {
        // Rekening milik yayasan: yang relevan adalah rekening yang boleh
        // dipakai salah satu vihara dalam jangkauan user (FV-36).
        $accounts = ViharaBankAccount::query()
            ->where('active', true)
            ->when($viharaIds !== null, fn ($q) => $q->where(
                fn ($w) => $w->whereDoesntHave('viharas')
                    ->orWhereHas('viharas', fn ($p) => $p->whereIn('viharas.id', $viharaIds)),
            ))
            ->orderBy('bank_name')
            ->orderBy('id')
            ->get();

        $saldoBuku = \App\Services\RekeningJurnal::saldoPerRekening();

        $lastRuns = ReconciliationRun::query()
            ->whereIn('bank_account_id', $accounts->pluck('id'))
            ->orderBy('period_month')->orderBy('id')
            ->get(['id', 'bank_account_id', 'period_month', 'status'])
            ->groupBy('bank_account_id');

        return $accounts->map(function (ViharaBankAccount $a) use ($saldoBuku, $lastRuns) {
            $saldo = $saldoBuku[$a->id] ?? 0.0;
            $runs = $lastRuns->get($a->id);
            $last = $runs?->last();

            return [
                'bank_account_id' => $a->id,
                'bank_label' => $a->label(),
                'saldo_buku' => number_format($saldo, 2, '.', ''),
                'last_completed_month' => $runs?->where('status', 'completed')->max('period_month'),
                'last_run_id' => $last?->id,
                'last_run_status' => $last?->status,
            ];
        })->values()->all();
    }

    /** Bikin run baru: satu rekening fisik × satu bulan. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bank_account_id' => ['required', 'integer', 'exists:vihara_bank_accounts,id'],
            'period_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'notes' => ['nullable', 'string'],
        ]);

        $bank = ViharaBankAccount::findOrFail($data['bank_account_id']);
        // Rekening milik yayasan (FV-36): yang dijaga yayasannya, dan
        // rekonsiliasinya tingkat yayasan — rekening korannya memuat mutasi
        // seluruh vihara pemakai rekening itu.
        ViharaScopeService::guardEntity($request, $bank->entity_id);
        ViharaScopeService::guardYayasanLevel($request);

        $existing = ReconciliationRun::query()
            ->where('bank_account_id', $bank->id)
            ->where('period_month', $data['period_month'])
            ->first();
        if ($existing !== null) {
            return response()->json([
                'message' => "Rekonsiliasi {$bank->label()} periode {$data['period_month']} sudah pernah dibuat.",
                'run_id' => $existing->id,
                'run_status' => $existing->status,
            ], 422);
        }

        $start = Carbon::parse($data['period_month'] . '-01')->startOfMonth();

        $run = ReconciliationRun::create([
            'code' => $this->nextCode($data['period_month']),
            'vihara_id' => null,
            'bank_account_id' => $bank->id,
            'account_code' => $bank->coa_account_code,
            'period_month' => $data['period_month'],
            'period_start' => $start->toDateString(),
            'period_end' => (clone $start)->endOfMonth()->toDateString(),
            'status' => 'in_progress',
            'started_by' => $request->user()?->id,
            'started_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json($this->runArray($run->fresh()->load('bankAccount')), 201);
    }

    public function show(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);

        $lines = $reconciliation->bankLines()->orderBy('date')->orderBy('id')->get();
        $systemRows = BankReconMatchingService::systemRows($reconciliation);
        $preview = BankReconMatchingService::preview($reconciliation, $systemRows);

        // Total sistem = mutasi buku periode ini; dokumen yang terbawa dari
        // periode sebelumnya sudah dihitung di periodenya sendiri.
        $periodeIni = BankReconMatchingService::dalamPeriode($systemRows);
        $sistemMasuk = array_sum(array_map(
            fn ($r) => $r['direction'] === 'masuk' ? (float) $r['amount'] : 0,
            $periodeIni,
        ));
        $sistemKeluar = array_sum(array_map(
            fn ($r) => $r['direction'] === 'keluar' ? (float) $r['amount'] : 0,
            $periodeIni,
        ));
        // Baris bertanda setoran tunai / penyesuaian menjadi jurnal saat run
        // selesai, jadi ikut dihitung sebagai mutasi buku periode ini.
        $tanda = $lines->whereIn('matched_type', BankStatementLine::TIPE_TANDA);
        $sistemMasuk += (float) $tanda->sum('debit');
        $sistemKeluar += (float) $tanda->sum('credit');

        $reconciliation->load('bankAccount');

        return response()->json([
            'run' => $this->runArray($reconciliation),
            'statement_lines' => $lines->map(fn ($l) => BankReconMatchingService::lineArray($l))->values(),
            'system_rows' => $systemRows,
            'preview' => $preview,
            // Pilihan untuk menandai baris koran tanpa dokumen (setoran tunai,
            // jurnal penyesuaian).
            'organisasi' => $this->organisasiRekening($request, $reconciliation),
            'akun_lawan' => $this->akunLawan($reconciliation)
                ->map(fn ($a) => ['code' => $a->code, 'name' => $a->name, 'type' => $a->type])
                ->values(),
            // Bahan cek saldo akhir sebelum rekonsiliasi diselesaikan.
            'posisi_saldo' => $reconciliation->status === 'in_progress'
                ? $this->posisiSaldo($reconciliation, $systemRows) + [
                    'saran_belum_diterapkan' => count($preview['matched'] ?? []),
                ]
                : null,
            'totals' => [
                'koran_masuk' => number_format((float) $lines->sum('debit'), 2, '.', ''),
                'koran_keluar' => number_format((float) $lines->sum('credit'), 2, '.', ''),
                'sistem_masuk' => number_format($sistemMasuk, 2, '.', ''),
                'sistem_keluar' => number_format($sistemKeluar, 2, '.', ''),
            ],
        ]);
    }

    /** Tambah baris koran manual. */
    public function storeLine(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:500'],
            'direction' => ['required', 'in:masuk,keluar'],
            'amount' => ['required', 'numeric', 'gt:0'],
        ]);

        $date = Carbon::parse($data['date'])->toDateString();
        if ($date < $reconciliation->period_start->toDateString()
            || $date > $reconciliation->period_end->toDateString()) {
            return response()->json([
                'message' => "Tanggal di luar periode rekonsiliasi ({$reconciliation->period_month}).",
            ], 422);
        }

        $debit = $data['direction'] === 'masuk' ? (float) $data['amount'] : 0.0;
        $credit = $data['direction'] === 'keluar' ? (float) $data['amount'] : 0.0;
        $signature = BankStatementLine::makeSignature($date, $data['description'], $debit, $credit);

        if ($reconciliation->bankLines()->where('signature', $signature)->exists()) {
            return response()->json(['message' => 'Item duplikat'], 422);
        }

        $line = BankStatementLine::create([
            'reconciliation_run_id' => $reconciliation->id,
            'date' => $date,
            'description' => $data['description'],
            'debit' => $debit,
            'credit' => $credit,
            'status' => 'unmatched',
            'source' => 'manual',
            'signature' => $signature,
        ]);

        return response()->json(BankReconMatchingService::lineArray($line), 201);
    }

    /** Hapus baris koran (hanya yang belum matched). */
    public function destroyLine(Request $request, ReconciliationRun $reconciliation, BankStatementLine $line): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);
        $this->assertLineInRun($reconciliation, $line);

        if ($line->matched_type !== null) {
            return response()->json(['message' => 'Baris sudah matched — unmatch dulu sebelum menghapus.'], 422);
        }
        $line->delete();

        return response()->json(['message' => 'deleted']);
    }

    /**
     * GET .../{id}/contoh-koran?jenis=cocok|tidak_cocok — mode latihan: unduh
     * contoh rekening koran untuk run ini. Hanya membuat file; tidak ada data
     * yang berubah sampai file itu diunggah lewat import().
     */
    public function contohKoran(Request $request, ReconciliationRun $reconciliation): StreamedResponse
    {
        abort_unless(ContohRekeningKoran::aktif(), 403, 'Mode latihan tidak aktif di server ini.');
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);
        $data = $request->validate([
            'jenis' => ['required', 'in:'.ContohRekeningKoran::COCOK.','.ContohRekeningKoran::TIDAK_COCOK],
        ]);

        $csv = ContohRekeningKoran::csv($reconciliation, $data['jenis']);
        $nama = 'CONTOH-koran-'.BankStatementImportService::digit($reconciliation->bankAccount?->account_number)
            .'-'.$reconciliation->period_start->format('Y-m').'-'.str_replace('_', '-', $data['jenis']).'.csv';

        return response()->streamDownload(fn () => print($csv), $nama, ['Content-Type' => 'text/csv']);
    }

    /** Import CSV/XLSX rekening koran (deteksi format dari isi file). */
    public function import(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        try {
            $baca = BankStatementImportService::baca($request->file('file'));
            $items = $baca['items'];
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'File tidak bisa dibaca. Gunakan CSV/XLSX rekening koran (BCA/Mandiri) atau format generic date,description,debit,credit.',
            ], 422);
        }
        if ($items === []) {
            return response()->json([
                'message' => 'Tidak ada baris mutasi yang dikenali dalam file. Pastikan ada baris header (Tanggal/Keterangan/...).',
            ], 422);
        }

        if ($baca['contoh'] && ! ContohRekeningKoran::aktif()) {
            return response()->json([
                'message' => 'Ini file contoh untuk latihan, bukan rekening koran dari bank. Unggah file yang diunduh dari internet banking.',
            ], 422);
        }

        // Nomor rekening di kepala file (bila ada) harus rekening run ini —
        // salah file berarti salah saldo dan salah pasangan.
        $rekening = $reconciliation->bankAccount;
        $nomorRun = BankStatementImportService::digit($rekening?->account_number);
        if ($baca['rekening'] !== null && $nomorRun !== '' && $baca['rekening'] !== $nomorRun) {
            return response()->json([
                'message' => "File ini rekening koran nomor {$baca['rekening']}, bukan rekening "
                    .($rekening?->label() ?? $nomorRun).' yang sedang direkonsiliasi.',
            ], 422);
        }

        $imported = 0;
        $skippedDuplicates = 0;
        $skippedOutOfPeriod = 0;

        DB::transaction(function () use ($reconciliation, $items, &$imported, &$skippedDuplicates, &$skippedOutOfPeriod) {
            $start = $reconciliation->period_start->toDateString();
            $end = $reconciliation->period_end->toDateString();
            $existing = $reconciliation->bankLines()->lockForUpdate()
                ->whereNotNull('signature')->pluck('signature')
                ->flip()->all();

            foreach ($items as $item) {
                if ($item['masuk'] == 0.0 && $item['keluar'] == 0.0) {
                    continue; // nominal 0 — skip
                }
                if ($item['date'] < $start || $item['date'] > $end) {
                    $skippedOutOfPeriod++;
                    continue;
                }
                $signature = BankStatementLine::makeSignature(
                    $item['date'], $item['description'], $item['masuk'], $item['keluar'],
                );
                if (isset($existing[$signature])) {
                    $skippedDuplicates++;
                    continue;
                }
                $existing[$signature] = true;

                BankStatementLine::create([
                    'reconciliation_run_id' => $reconciliation->id,
                    'date' => $item['date'],
                    'description' => $item['description'],
                    'debit' => $item['masuk'],
                    'credit' => $item['keluar'],
                    'status' => 'unmatched',
                    'source' => 'import',
                    'signature' => $signature,
                ]);
                $imported++;
            }
        });

        // Saldo akhir rekening koran diambil dari file (tidak diketik). File
        // yang lebih baru / lebih lengkap menggantikan saldo sebelumnya.
        $saldo = BankStatementImportService::saldoKoran(
            $baca,
            $reconciliation->period_start->toDateString(),
            $reconciliation->period_end->toDateString(),
        );
        $peringatan = $saldo['peringatan'];
        $tersimpan = $reconciliation->bank_balance_date?->toDateString();
        if ($saldo['akhir'] !== null && ($tersimpan === null || $saldo['tanggal'] >= $tersimpan)) {
            $reconciliation->update([
                'bank_closing_balance' => $saldo['akhir'],
                'bank_balance_date' => $saldo['tanggal'],
                'bank_balance_file' => mb_substr((string) $request->file('file')->getClientOriginalName(), 0, 255),
            ] + ($saldo['awal'] !== null ? ['bank_opening_balance' => $saldo['awal']] : []));
        } elseif ($saldo['akhir'] === null && $tersimpan === null) {
            $peringatan ??= 'File ini tidak memuat saldo (kolom Saldo atau baris Saldo Akhir). '
                .'Saldo akhir rekening koran diperlukan untuk menyelesaikan rekonsiliasi — unggah file yang memuat saldo.';
        }

        $run = $reconciliation->fresh();

        return response()->json([
            'imported' => $imported,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_out_of_period' => $skippedOutOfPeriod,
            'saldo_koran' => [
                'saldo_akhir' => $run->bank_closing_balance,
                'tanggal' => $run->bank_balance_date?->toDateString(),
                'file' => $run->bank_balance_file,
            ],
            'peringatan' => $peringatan,
        ]);
    }

    /** Match manual: baris koran ↔ dokumen sistem. */
    public function match(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'matched_type' => ['required', 'in:' . implode(',', BankStatementLine::MATCHED_TYPES)],
            'matched_id' => ['required', 'integer'],
        ]);

        $line = $reconciliation->bankLines()->findOrFail($data['line_id']);
        if ($line->matched_type !== null) {
            return response()->json(['message' => 'Baris koran ini sudah matched.'], 422);
        }
        $this->pasangkan($reconciliation, $line, $data['matched_type'], (int) $data['matched_id']);

        return response()->json(['message' => 'matched', 'line' => BankReconMatchingService::lineArray($line->fresh())]);
    }

    /**
     * Validasi lalu simpan pasangan baris koran ↔ dokumen sistem. Gagal → 422
     * (abort), supaya bisa dipakai di dalam transaksi approve.
     */
    private function pasangkan(ReconciliationRun $reconciliation, BankStatementLine $line, string $type, int $id): void
    {
        $row = BankReconMatchingService::findSystemRow($reconciliation, $type, $id);
        if ($row === null) {
            abort(response()->json([
                'message' => 'Dokumen sistem tidak ditemukan di rekening/periode run ini (harus posted, lewat rekening yang sama, dalam periode).',
            ], 422));
        }
        if ($row['matched']) {
            abort(response()->json(['message' => 'Dokumen sistem tersebut sudah matched ke baris koran lain.'], 422));
        }

        $lineDirection = $line->debit > 0 ? 'masuk' : 'keluar';
        if ($lineDirection !== $row['direction']) {
            abort(response()->json([
                'message' => 'Arah dana tidak sesuai (uang masuk hanya bisa di-match ke penerimaan, uang keluar ke pengeluaran).',
            ], 422));
        }

        // Settlement KM dijurnal sebesar net-nya, jadi transfer di rekening
        // koran harus persis sama — selisih berarti transfer lain / salah group.
        if ($type === BankStatementLine::TIPE_KM_SETTLEMENT
            && abs((float) $line->debit - (float) $row['amount']) > 1.0) {
            abort(response()->json([
                'message' => 'Nominal transfer di rekening koran tidak sama dengan net settlement KM ('
                    . number_format((float) $row['amount'], 0, ',', '.') . ').',
            ], 422));
        }

        $line->update([
            'matched_type' => $type,
            'matched_id' => $id,
            'status' => 'matched',
        ]);
    }

    /**
     * POST /reconciliation/{id}/approve — konfirmasi pasangan terpilih.
     * Tiap item: baris koran yang sudah berpasangan ({line_id}) atau saran
     * yang belum disimpan ({line_id, matched_type, matched_id}). Jurnal yang
     * lahir dari rekonsiliasi diposting saat itu juga (RekonPosting).
     * Satu gagal → semuanya batal.
     */
    public function approve(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate([
            'pairs' => ['required', 'array', 'min:1', 'max:500'],
            'pairs.*.line_id' => ['required', 'integer'],
            'pairs.*.matched_type' => ['nullable', 'in:' . implode(',', BankStatementLine::MATCHED_TYPES)],
            'pairs.*.matched_id' => ['nullable', 'integer', 'required_with:pairs.*.matched_type'],
        ], [
            'pairs.required' => 'Pilih minimal satu pasangan.',
        ]);

        $n = 0;
        DB::transaction(function () use ($reconciliation, $request, $data, &$n) {
            foreach ($data['pairs'] as $pair) {
                $line = $reconciliation->bankLines()->lockForUpdate()->findOrFail($pair['line_id']);
                if ($line->approved_at !== null) {
                    continue;
                }
                if ($line->matched_type === null) {
                    if (empty($pair['matched_type'])) {
                        abort(response()->json(['message' => 'Baris koran ini belum punya pasangan.'], 422));
                    }
                    $this->pasangkan($reconciliation, $line, $pair['matched_type'], (int) $pair['matched_id']);
                } elseif (! empty($pair['matched_type'])
                    && ($line->matched_type !== $pair['matched_type'] || (int) $line->matched_id !== (int) $pair['matched_id'])) {
                    abort(response()->json(['message' => 'Pasangan baris koran ini sudah berubah. Muat ulang halaman.'], 409));
                }
                RekonPosting::approve($reconciliation, $line->fresh(), $request->user());
                $n++;
            }
        });

        $this->kirimKabarKm();

        return response()->json(['approved' => $n]);
    }

    /**
     * POST /reconciliation/{id}/batal-approve — batalkan approve satu
     * pasangan: jurnal yang lahir dari rekonsiliasi dibalik, status di tempat
     * lain dikembalikan (settlement & donasi KM, kabar ke KM). Pasangannya
     * kembali "tersimpan".
     */
    public function batalApprove(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'alasan' => ['required', 'string', 'min:3', 'max:255'],
        ], [
            'alasan.required' => 'Alasan pembatalan wajib diisi.',
            'alasan.min' => 'Alasan pembatalan terlalu singkat.',
        ]);

        $line = $reconciliation->bankLines()->findOrFail($data['line_id']);
        RekonPosting::batalkan($reconciliation, $line, $request->user(), trim($data['alasan']));

        $this->kirimKabarKm();

        return response()->json(['message' => 'dibatalkan', 'line' => BankReconMatchingService::lineArray($line->fresh())]);
    }

    /** POST /reconciliation/{id}/tolak-saran — lepas saran otomatis supaya tidak disarankan lagi. */
    public function tolakSaran(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'matched_type' => ['required', 'in:' . implode(',', BankStatementLine::MATCHED_TYPES)],
            'matched_id' => ['required', 'integer'],
        ]);
        $line = $reconciliation->bankLines()->findOrFail($data['line_id']);
        BankReconMatchingService::tolak($line, $data['matched_type'], (int) $data['matched_id'], $request->user()?->id);

        return response()->json(['message' => 'ditolak']);
    }

    /** Kabar rekon ke KM. Gagal kirim tidak menggagalkan apa pun — dikirim ulang terjadwal. */
    private function kirimKabarKm(): void
    {
        try {
            KmRekonNotifier::kirimTertunda();
        } catch (\Throwable $e) {
            Log::warning('Kabar rekon ke KM gagal', ['error' => $e->getMessage()]);
        }
    }

    public function unmatch(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate(['line_id' => ['required', 'integer']]);
        $line = $reconciliation->bankLines()->findOrFail($data['line_id']);
        $this->assertBelumApprove($line);

        // Pasangan dokumen yang dilepas tidak disarankan lagi.
        if (in_array($line->matched_type, BankStatementLine::MATCHED_TYPES, true) && $line->matched_id !== null) {
            BankReconMatchingService::tolak($line, $line->matched_type, (int) $line->matched_id, $request->user()?->id);
        }

        // Penanda setoran tunai / penyesuaian ikut dilepas; jurnalnya belum
        // ada selama run masih berjalan.
        $line->update([
            'matched_type' => null,
            'matched_id' => null,
            'matched_journal_line_id' => null,
            'setoran_vihara_id' => null,
            'penyesuaian_account_code' => null,
            'penyesuaian_vihara_id' => null,
            'status' => 'unmatched',
        ]);

        return response()->json(['message' => 'unmatched']);
    }

    /** Persist preview auto-matcher saat ini. Idempotent. */
    /**
     * Tandai satu baris rekening koran sebagai SETORAN KAS TUNAI (FV-52).
     *
     * Belum membuat jurnal apa pun: selama belum di-approve,
     * penandaan masih bisa diubah atau dibatalkan tanpa meninggalkan jejak di
     * buku besar (poin 4). Jurnalnya dibuat saat di-approve (RekonPosting).
     */
    public function tandaiSetoranTunai(
        Request $request,
        ReconciliationRun $reconciliation,
        BankStatementLine $line,
    ): JsonResponse {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);
        abort_unless($line->reconciliation_run_id === $reconciliation->id, 404);

        $data = $request->validate([
            'vihara_id' => ['required', 'integer', 'exists:viharas,id'],
        ]);

        // Vihara asal uang harus dalam jangkauan akses penandanya.
        ViharaScopeService::guardRecord($request, $data['vihara_id']);

        if ($line->matched_type !== null && $line->matched_type !== BankStatementLine::TIPE_SETORAN_TUNAI) {
            return response()->json(['message' => 'Baris koran ini sudah dicocokkan ke dokumen lain.'], 422);
        }

        // Setoran menambah saldo rekening, jadi barisnya harus uang MASUK.
        $nominal = (float) $line->debit;
        if ($nominal <= 0) {
            return response()->json([
                'message' => 'Hanya baris uang masuk yang bisa ditandai sebagai setoran kas tunai.',
            ], 422);
        }

        // Tidak boleh melebihi kas tunai vihara itu (poin 7). Saldo dibaca
        // dari buku besar, sama dengan yang tampil di Kas & Bank.
        $saldoTunai = $this->saldoKasTunai((int) $data['vihara_id']);
        $sudahDitandai = (float) $reconciliation->bankLines()
            ->where('matched_type', BankStatementLine::TIPE_SETORAN_TUNAI)
            ->where('setoran_vihara_id', $data['vihara_id'])
            ->whereKeyNot($line->id)
            ->sum('debit');

        if ($nominal + $sudahDitandai > $saldoTunai + 0.005) {
            return response()->json([
                'message' => 'Setoran melebihi kas tunai organisasi itu. Saldo kas tunai '
                    . number_format($saldoTunai, 0, ',', '.')
                    . ($sudahDitandai > 0
                        ? ', dan ' . number_format($sudahDitandai, 0, ',', '.') . ' di antaranya sudah ditandai di baris lain.'
                        : '.'),
            ], 422);
        }

        $line->update([
            'matched_type' => BankStatementLine::TIPE_SETORAN_TUNAI,
            'matched_id' => null,
            'setoran_vihara_id' => $data['vihara_id'],
            'status' => 'matched',
        ]);

        return response()->json($line->fresh());
    }

    /** Batalkan penandaan setoran kas tunai (selama belum di-approve). */
    public function batalkanSetoranTunai(
        Request $request,
        ReconciliationRun $reconciliation,
        BankStatementLine $line,
    ): JsonResponse {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);
        abort_unless($line->reconciliation_run_id === $reconciliation->id, 404);

        if ($line->matched_type !== BankStatementLine::TIPE_SETORAN_TUNAI) {
            return response()->json(['message' => 'Baris ini bukan setoran kas tunai.'], 422);
        }
        $this->assertBelumApprove($line);

        $line->update([
            'matched_type' => null,
            'setoran_vihara_id' => null,
            'status' => 'unmatched',
        ]);

        return response()->json($line->fresh());
    }

    /**
     * Tandai baris koran yang tidak punya dokumen di aplikasi (biaya admin,
     * bunga, tarik tunai) dengan akun lawannya. Jurnalnya dibuat saat
     * pasangannya di-approve (lihat RekonPosting): uang masuk
     * Dr rekening / Kr akun lawan, uang keluar Dr akun lawan / Kr rekening.
     */
    public function tandaiPenyesuaian(
        Request $request,
        ReconciliationRun $reconciliation,
        BankStatementLine $line,
    ): JsonResponse {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);
        $this->assertLineInRun($reconciliation, $line);

        $data = $request->validate([
            'vihara_id' => ['required', 'integer', 'exists:viharas,id'],
            'account_code' => ['required', 'string', 'max:10'],
        ]);
        ViharaScopeService::guardRecord($request, $data['vihara_id']);

        if ($line->matched_type !== null && $line->matched_type !== BankStatementLine::TIPE_PENYESUAIAN) {
            return response()->json(['message' => 'Baris koran ini sudah dicocokkan ke dokumen lain.'], 422);
        }

        $rekening = $reconciliation->bankAccount;
        if (! $rekening?->coa_account_code) {
            return response()->json(['message' => 'Rekening rekonsiliasi belum punya akun COA, jadi penyesuaian tidak bisa dijurnal.'], 422);
        }
        if (! in_array((int) $data['vihara_id'], BankReconMatchingService::viharaPenggunaRekening($rekening), true)) {
            return response()->json(['message' => 'Organisasi itu tidak memakai rekening ini.'], 422);
        }

        $masuk = (float) $line->debit > 0;
        $akun = $this->akunLawan($reconciliation)->firstWhere('code', $data['account_code']);
        if ($akun === null) {
            return response()->json([
                'message' => 'Akun lawan tidak bisa dipakai: harus akun aktif (bukan induk) dan bukan akun rekening bank. '
                    .'Untuk pindah dana antar rekening gunakan Transfer antar rekening.',
            ], 422);
        }
        if ($masuk && $akun->code === '1115') {
            return response()->json(['message' => 'Uang masuk dari kas tunai ditandai lewat tombol Setoran tunai.'], 422);
        }

        PeriodLockService::guard($rekening->entity_id, $line->date->toDateString(), 'date');

        $line->update([
            'matched_type' => BankStatementLine::TIPE_PENYESUAIAN,
            'matched_id' => null,
            'penyesuaian_account_code' => $akun->code,
            'penyesuaian_vihara_id' => $data['vihara_id'],
            'status' => 'matched',
        ]);

        return response()->json(BankReconMatchingService::lineArray($line->fresh()));
    }

    /** Batalkan penandaan penyesuaian (selama belum di-approve). */
    public function batalkanPenyesuaian(
        Request $request,
        ReconciliationRun $reconciliation,
        BankStatementLine $line,
    ): JsonResponse {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);
        $this->assertLineInRun($reconciliation, $line);

        if ($line->matched_type !== BankStatementLine::TIPE_PENYESUAIAN) {
            return response()->json(['message' => 'Baris ini bukan jurnal penyesuaian.'], 422);
        }
        $this->assertBelumApprove($line);

        $line->update([
            'matched_type' => null,
            'penyesuaian_account_code' => null,
            'penyesuaian_vihara_id' => null,
            'status' => 'unmatched',
        ]);

        return response()->json(BankReconMatchingService::lineArray($line->fresh()));
    }

    /**
     * Akun yang boleh jadi lawan penyesuaian: aktif, bukan induk, milik
     * semua yayasan atau yayasan rekening ini, dan bukan akun rekening bank
     * (perpindahan antar rekening lewat Transfer antar rekening).
     *
     * @return \Illuminate\Support\Collection<int, Account>
     */
    private function akunLawan(ReconciliationRun $reconciliation): \Illuminate\Support\Collection
    {
        $entityId = $reconciliation->bankAccount?->entity_id;
        $akunBank = ViharaBankAccount::query()->whereNotNull('coa_account_code')
            ->distinct()->pluck('coa_account_code');

        return Account::query()
            ->where('active', true)
            ->where('is_header', false)
            ->where(fn ($q) => $q->whereNull('entity_id')->when($entityId, fn ($w) => $w->orWhere('entity_id', $entityId)))
            ->whereNotIn('code', $akunBank)
            ->orderBy('code')
            ->get(['code', 'name', 'type']);
    }

    /** Organisasi pemakai rekening run yang masuk jangkauan user. */
    private function organisasiRekening(Request $request, ReconciliationRun $reconciliation): array
    {
        $rekening = $reconciliation->bankAccount;
        if ($rekening === null) {
            return [];
        }
        $ids = BankReconMatchingService::viharaPenggunaRekening($rekening);
        $boleh = $request->user()->allowedViharaIds();
        if ($boleh !== null) {
            $ids = array_values(array_intersect($ids, $boleh));
        }

        return Vihara::query()->whereIn('id', $ids)->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn ($v) => ['id' => $v->id, 'code' => $v->code, 'name' => $v->name])
            ->all();
    }

    /** Saldo akun 1115 satu vihara, dari buku besar. */
    private function saldoKasTunai(int $viharaId): float
    {
        return (float) DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('jl.account_code', '1115')
            // Jurnal terposting (posted_at), sama dengan Kas & Bank dan
            // laporan. Status posted saja akan melewatkan jurnal manual yang
            // dibatalkan sementara pembaliknya terhitung.
            ->whereNotNull('je.posted_at')
            ->where('je.vihara_id', $viharaId)
            ->sum(DB::raw('jl.debit - jl.credit'));
    }

    public function applyMatches(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        return response()->json([
            'applied' => BankReconMatchingService::applyMatches($reconciliation),
        ]);
    }

    /** Top-3 kandidat sistem untuk satu baris koran. */
    public function suggestions(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);

        $data = $request->validate(['line_id' => ['required', 'integer']]);
        $line = $reconciliation->bankLines()->findOrFail($data['line_id']);

        return response()->json([
            'candidates' => BankReconMatchingService::suggestions($reconciliation, $line),
        ]);
    }

    /**
     * Selesaikan run. Boleh dengan item unmatched (tetap terlihat di detail).
     * system_balance = mutasi sistem masuk − keluar selama periode.
     */
    public function complete(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);
        $this->assertInProgress($reconciliation);

        $data = $request->validate([
            'konfirmasi_selisih' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        // Saldo akhir rekening koran berasal dari file yang diunggah, bukan
        // ketikan — tanpa itu rekonsiliasi tidak bisa diselesaikan.
        if ($reconciliation->bank_closing_balance === null) {
            $pesan = 'Saldo akhir rekening koran belum ada. Unggah file rekening koran yang memuat saldo (kolom Saldo atau baris Saldo Akhir).';

            return response()->json(['message' => $pesan, 'errors' => ['bank_closing_balance' => [$pesan]]], 422);
        }

        // Kontrol akhir: saldo koran (disesuaikan dengan transaksi aplikasi
        // yang belum muncul di bank) harus sama dengan saldo buku rekening per
        // akhir periode. Dihitung SEBELUM jurnal dibuat — jurnal yang lahir
        // saat selesai sudah ikut diproyeksikan.
        $posisi = $this->posisiSaldo($reconciliation, BankReconMatchingService::systemRows($reconciliation));
        $koran = (float) $reconciliation->bank_closing_balance;
        $koranDisesuaikan = $koran + $posisi['belum_di_koran_masuk'] - $posisi['belum_di_koran_keluar'];
        $selisih = round($koranDisesuaikan - $posisi['saldo_buku_akhir'], 2);
        $catatan = trim((string) ($data['notes'] ?? ''));
        if (abs($selisih) >= 1 && (! ($data['konfirmasi_selisih'] ?? false) || $catatan === '')) {
            $rp = fn (float $v) => 'Rp ' . number_format($v, 0, ',', '.');
            $pesan = "Saldo rekening koran setelah disesuaikan ({$rp($koranDisesuaikan)}) berbeda {$rp(abs($selisih))} "
                . "dari saldo buku per {$reconciliation->period_end->format('d-m-Y')} ({$rp($posisi['saldo_buku_akhir'])}). "
                . 'Periksa mutasi yang belum dicocokkan, atau isi catatan alasannya dan konfirmasi untuk tetap menyelesaikan.';

            return response()->json([
                'message' => $pesan,
                'errors' => ['bank_closing_balance' => [$pesan]],
                'selisih' => $selisih,
            ], 422);
        }
        $systemBalance = $posisi['saldo_buku_akhir'];

        // Tutup bulan: pasangan tersimpan yang belum di-approve ikut
        // di-approve (jurnal settlement KM / setoran / penyesuaian diposting),
        // semuanya atau tidak sama sekali.
        DB::transaction(function () use ($reconciliation, $request, $systemBalance, $koran, $koranDisesuaikan, $catatan) {
            $belum = $reconciliation->bankLines()
                ->whereNotNull('matched_type')
                ->whereNull('approved_at')
                ->orderBy('date')->orderBy('id')
                ->get();
            foreach ($belum as $line) {
                RekonPosting::approve($reconciliation, $line, $request->user());
            }

            $reconciliation->update([
                'status' => 'completed',
                'system_balance' => $systemBalance,
                'bank_closing_balance' => $koran,
                'adjusted_balance' => $koranDisesuaikan,
                'notes' => $catatan !== '' ? $catatan : $reconciliation->notes,
                'completed_by' => $request->user()?->id,
                'completed_at' => now(),
            ]);
        });

        // Kabar "sudah direkon" ke KM. Gagal kirim tidak menggagalkan rekon:
        // barisnya tetap pending dan dikirim ulang oleh km:kirim-kabar-rekon.
        $this->kirimKabarKm();

        return response()->json($this->runArray($reconciliation->fresh()->load('bankAccount')));
    }

    public function destroy(Request $request, ReconciliationRun $reconciliation): JsonResponse
    {
        ViharaScopeService::guardRecord($request, $reconciliation->vihara_id);

        if ($reconciliation->status !== 'in_progress') {
            return response()->json(['message' => 'Hanya run in_progress yang bisa dihapus.'], 422);
        }
        if ($reconciliation->bankLines()->whereNotNull('approved_at')->exists()) {
            return response()->json([
                'message' => 'Rekonsiliasi ini sudah punya pasangan yang di-approve. Batalkan approve-nya dulu sebelum menghapus.',
            ], 422);
        }
        $reconciliation->delete();

        return response()->json(['message' => 'deleted']);
    }

    // ------------------------------------------------------------------
    // 2. Piutang KalyanaMitta (1160) — read-only
    // ------------------------------------------------------------------

    public function pgClearing(Request $request): JsonResponse
    {
        $request->validate([
            'mode' => ['sometimes', 'in:ytd,bulan'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'month' => ['sometimes', 'integer', 'min:1', 'max:12'],
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
        ]);

        $viharaIds = ViharaScopeService::readFilterIds($request);
        $mode = $request->string('mode')->toString() ?: 'ytd';
        $year = $request->integer('year') ?: now()->year;
        $month = $request->integer('month') ?: now()->month;

        if ($mode === 'bulan') {
            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = (clone $start)->endOfMonth();
        } else {
            $start = Carbon::create($year, 1, 1);
            $end = $year < now()->year ? Carbon::create($year, 12, 31) : now();
        }
        [$startD, $endD] = [$start->toDateString(), $end->toDateString()];

        $scope = fn ($q) => $q->when($viharaIds !== null, fn ($qq) => $qq->whereIn('vihara_id', $viharaIds));

        $grossQ = $scope(DB::table('penerimaan'))
            ->where('status', 'posted')->where('method', 'auto_credit')
            ->whereBetween('date', [$startD, $endD]);
        $gross = (clone $grossQ)->selectRaw('COALESCE(SUM(amount),0) AS total, COUNT(*) AS n')->first();

        $komisi = $scope(DB::table('pembayaran'))
            ->where('status', 'posted')->where('category', 'komisi_platform')
            ->whereBetween('date', [$startD, $endD])
            ->selectRaw('COALESCE(SUM(amount),0) AS total, COUNT(*) AS n')->first();

        // Settled real — km_donations yang sudah dicairkan KM dalam periode
        // (by settled_at); total = jumlah gross donasi-donasinya.
        $settled = $scope(DB::table('km_donations'))
            ->where('status', 'settled')
            ->whereBetween('settled_at', ["{$startD} 00:00:00", "{$endD} 23:59:59"])
            ->selectRaw('COALESCE(SUM(amount),0) AS total, COUNT(*) AS n')->first();

        // Pending Escrow — penerimaan auto_credit periode ini yang belum
        // dicairkan: tanpa km_donation (data legacy/manual) atau km_donation
        // masih paid. Yang settled hilang dari daftar.
        $pending = Penerimaan::query()
            ->with('kmDonation:id,penerimaan_id,ref,status,settlement_id', 'kmDonation.settlement:id,ref')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->where('status', 'posted')->where('method', 'auto_credit')
            ->whereBetween('date', [$startD, $endD])
            ->whereDoesntHave('kmDonation', fn ($q) => $q->where('status', 'settled'))
            ->orderByDesc('date')->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Penerimaan $p) => [
                'id' => $p->id,
                'date' => $p->date->toDateString(),
                'reference' => $p->reference,
                'donor' => $p->source_name,
                'name' => $p->name ?? $p->code,
                'category_label' => Penerimaan::CATEGORIES[$p->category]['label'] ?? $p->category,
                'amount' => $p->amount,
                'status' => \App\Models\KmDonation::STATUS_LABELS[$p->kmDonation?->status ?? 'paid'] ?? 'Di KalyanaMitta',
                'status_key' => $p->kmDonation?->status ?? 'paid',
                'km_ref' => $p->kmDonation?->ref,
                'settlement_ref' => $p->kmDonation?->settlement?->ref,
            ])
            ->values();

        // Saldo 1160 sesungguhnya — jurnal posted akun 1160 (all time s/d
        // akhir periode, scoped vihara), bukan lagi gross − komisi.
        $saldo = (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_code', '1160')
            // Jurnal TERPOSTING (posted_at), sama dengan laporan keuangan.
            // Bukan status = posted: jurnal manual yang dibatalkan berstatus
            // cancelled sementara pembaliknya posted — saldo jadi kurang
            // sebesar jurnal yang dibatalkan.
            ->whereNotNull('journal_entries.posted_at')
            ->where('journal_entries.entry_date', '<=', $endD)
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('journal_entries.vihara_id', $viharaIds))
            ->selectRaw('COALESCE(SUM(journal_lines.debit - journal_lines.credit),0) AS saldo')
            ->value('saldo');

        // Riwayat settlement KM dalam periode (terbaru dulu, cap 20).
        $settlements = KmSettlement::query()
            ->with('bankAccount:id,bank_name,account_number')
            ->withCount('donations')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->whereBetween('settled_at', ["{$startD} 00:00:00", "{$endD} 23:59:59"])
            ->orderByDesc('settled_at')->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (KmSettlement $s) => [
                'id' => $s->id,
                'ref' => $s->ref,
                'date' => $s->settled_at->setTimezone(config('app.timezone'))->toDateString(),
                'gross' => $s->gross,
                'komisi' => $s->komisi,
                'net' => $s->net,
                'bank_label' => $s->bankAccount?->label(),
                'donation_count' => $s->donations_count,
                'status' => $s->status,
                'status_label' => $s->status === KmSettlement::STATUS_SETTLED ? 'Settled' : 'Menunggu rekon',
                'reconciled_at' => $s->reconciled_at?->setTimezone(config('app.timezone'))->toDateString(),
            ])
            ->values();

        return response()->json([
            'period' => [
                'mode' => $mode,
                'year' => $year,
                'month' => $mode === 'bulan' ? $month : null,
                'start' => $startD,
                'end' => $endD,
            ],
            'gross' => ['total' => number_format((float) $gross->total, 2, '.', ''), 'count' => (int) $gross->n],
            'komisi' => ['total' => number_format((float) $komisi->total, 2, '.', ''), 'count' => (int) $komisi->n],
            'settled' => [
                'total' => number_format((float) $settled->total, 2, '.', ''),
                // Yang benar-benar masuk rekening: donasi dikurangi komisi.
                'neto' => TransferKm::fmt(TransferKm::netoMasuk($startD, $endD, $viharaIds)),
                'count' => (int) $settled->n,
            ],
            'saldo_1160' => number_format($saldo, 2, '.', ''),
            'rincian_1160' => TransferKm::rincian(TransferKm::posisi($endD, $viharaIds), $saldo),
            'pending' => $pending,
            'settlements' => $settlements,
        ]);
    }

    // ------------------------------------------------------------------
    // 3. Suspense (2310)
    // ------------------------------------------------------------------

    public function suspense(Request $request): JsonResponse
    {
        $request->validate([
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
        ]);
        $viharaIds = ViharaScopeService::readFilterIds($request);

        $items = Penerimaan::query()
            ->with('bankAccount:id,bank_name,account_number')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->where('status', 'posted')
            ->where('category', 'donasi_belum_teridentifikasi')
            ->orderByDesc('date')->orderByDesc('id')
            ->get()
            ->map(fn (Penerimaan $p) => [
                'id' => $p->id,
                'date' => $p->date->toDateString(),
                'amount' => $p->amount,
                'reference' => $p->reference,
                'description' => $p->description,
                'bank_label' => $p->bankAccount?->label(),
                'method' => $p->method,
            ])
            ->values();

        return response()->json([
            'items' => $items,
            'total' => number_format((float) $items->sum(fn ($i) => (float) $i['amount']), 2, '.', ''),
            'count' => $items->count(),
        ]);
    }

    // ------------------------------------------------------------------

    private function runArray(ReconciliationRun $run): array
    {
        return [
            'id' => $run->id,
            'code' => $run->code,
            'vihara_id' => $run->vihara_id,
            'bank_account_id' => $run->bank_account_id,
            'bank_label' => $run->bankAccount?->label(),
            'account_code' => $run->account_code,
            'period_month' => $run->period_month,
            'period_start' => $run->period_start->toDateString(),
            'period_end' => $run->period_end->toDateString(),
            'status' => $run->status,
            'bank_opening_balance' => $run->bank_opening_balance,
            'bank_closing_balance' => $run->bank_closing_balance,
            // Sumber saldo akhir koran: tanggal mutasi terakhir & nama file.
            'bank_balance_date' => $run->bank_balance_date?->toDateString(),
            'bank_balance_file' => $run->bank_balance_file,
            'system_balance' => $run->system_balance,
            'adjusted_balance' => $run->adjusted_balance,
            'notes' => $run->notes,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
        ];
    }

    /**
     * Posisi saldo untuk kontrol akhir rekonsiliasi:
     * - saldo_buku_akhir: saldo buku rekening per akhir periode (rumus
     *   RekeningJurnal), ditambah jurnal yang baru dibuat saat run selesai
     *   (settlement KM, setoran tunai, penyesuaian yang sudah dipasangkan).
     * - belum_di_koran_masuk/keluar: transaksi aplikasi s.d. akhir periode
     *   yang belum dipasangkan dengan rekening koran (selisih waktu).
     * Saldo koran + masuk − keluar harus sama dengan saldo_buku_akhir.
     *
     * @param  array<int, array<string, mixed>>  $systemRows
     * @return array{saldo_buku_akhir: float, jurnal_saat_selesai: float, belum_di_koran_masuk: float, belum_di_koran_keluar: float}
     */
    private function posisiSaldo(ReconciliationRun $run, array $systemRows): array
    {
        $akhir = $run->period_end->toDateString();
        $buku = RekeningJurnal::saldoPerRekening($akhir)[$run->bank_account_id] ?? 0.0;

        $tertunda = 0.0;
        foreach ($run->bankLines()->whereNotNull('matched_type')->get() as $line) {
            $mutasi = (float) $line->debit - (float) $line->credit;
            if ($line->matched_type === BankStatementLine::TIPE_KM_SETTLEMENT) {
                $settlement = KmSettlement::find($line->matched_id);
                if ($settlement && $settlement->status !== KmSettlement::STATUS_SETTLED) {
                    $tertunda += (float) $settlement->net;
                }
            } elseif ($line->matched_type === BankStatementLine::TIPE_SETORAN_TUNAI && $line->setoran_journal_entry_id === null) {
                $tertunda += $mutasi;
            } elseif ($line->matched_type === BankStatementLine::TIPE_PENYESUAIAN && $line->penyesuaian_journal_entry_id === null) {
                $tertunda += $mutasi;
            }
        }

        $masuk = 0.0;
        $keluar = 0.0;
        foreach ($systemRows as $r) {
            if (($r['matched'] ?? false) || $r['date'] > $akhir) {
                continue;
            }
            if ($r['direction'] === 'masuk') {
                $masuk += (float) $r['amount'];
            } else {
                $keluar += (float) $r['amount'];
            }
        }

        return [
            'saldo_buku_akhir' => round($buku + $tertunda, 2),
            'jurnal_saat_selesai' => round($tertunda, 2),
            'belum_di_koran_masuk' => round($masuk, 2),
            'belum_di_koran_keluar' => round($keluar, 2),
        ];
    }

    private function assertInProgress(ReconciliationRun $run): void
    {
        if ($run->status !== 'in_progress') {
            abort(response()->json([
                'message' => "Run berstatus {$run->status} — sudah tidak bisa dimodifikasi.",
            ], 422));
        }
    }

    private function assertBelumApprove(BankStatementLine $line): void
    {
        if ($line->approved_at !== null) {
            abort(response()->json([
                'message' => 'Pasangan ini sudah di-approve dan jurnalnya sudah diposting. Batalkan approve-nya dulu.',
            ], 422));
        }
    }

    private function assertLineInRun(ReconciliationRun $run, BankStatementLine $line): void
    {
        if ((int) $line->reconciliation_run_id !== (int) $run->id) {
            abort(404, 'Baris koran tidak ditemukan pada run ini.');
        }
    }

    private function nextCode(string $periodMonth): string
    {
        $ym = str_replace('-', '', $periodMonth);
        $prefix = "REC-{$ym}";
        $latest = ReconciliationRun::where('code', 'like', "{$prefix}%")
            ->orderByDesc('code')->value('code');
        $next = $latest ? ((int) substr($latest, -3) + 1) : 1;

        return $prefix . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }
}
