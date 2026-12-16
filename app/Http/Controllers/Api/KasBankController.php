<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PettyCashPic;
use App\Models\Vihara;
use App\Models\ViharaBankAccount;
use App\Services\RekeningJurnal;
use App\Services\ViharaScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Kas & Bank — posisi saldo per rekening bank vihara, kas kecil per PIC,
 * kas tunai, plus mutasi bank terakhir. Semua angka dari dokumen posted.
 */
class KasBankController extends Controller
{
    /** Kas Penerimaan Langsung — uang tunai yang belum disetor ke bank. */
    private const AKUN_KAS_TUNAI = '1115';

    /** Jumlah baris mutasi kas tunai / kas kecil yang dikirim. */
    private const BATAS_MUTASI = 100;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'vihara_id' => ['sometimes', 'integer', 'exists:viharas,id'],
            'bank_account_id' => ['sometimes', 'integer', 'exists:vihara_bank_accounts,id'],
        ]);

        $viharaIds = ViharaScopeService::readFilterIds($request);
        $bankAccountId = $request->integer('bank_account_id') ?: null;

        return response()->json([
            'bank_accounts' => $this->bankAccounts(
                $viharaIds,
                $request->user()->canSeeYayasanLevel(),
            ),
            'kas_kecil' => $this->kasKecil($viharaIds),
            'kas_tunai' => $this->kasTunai($viharaIds),
            'mutasi' => $this->mutasi($viharaIds, $bankAccountId),
            // Mutasi kartu Kas Tunai & Kas Kecil — dari sumber yang sama
            // dengan saldo kartunya, supaya daftarnya selalu cocok.
            'mutasi_kas_tunai' => $this->mutasiKasTunai($viharaIds),
            'mutasi_kas_kecil' => $this->mutasiKasKecil($viharaIds),
        ]);
    }

    /**
     * Saldo per rekening = penerimaan − pembayaran − topup kas kecil (posted)
     * + net settlement KM + mutasi jurnal ber-rekening (transfer antar
     * rekening, jurnal manual termasuk saldo awal, setoran tunai) — lihat
     * RekeningJurnal::saldoPerRekening.
     *
     * Rekening milik yayasan dan dipakai bersama (FV-36), jadi ada DUA angka:
     *   - `saldo`: saldo utuh rekening, yang harus cocok dengan rekening
     *     koran. Ditampilkan untuk user tingkat yayasan/global.
     *   - `porsi`: masuk − keluar milik tiap vihara di rekening itu. User
     *     berjangkauan vihara hanya berhak atas porsinya sendiri — saldo utuh
     *     memuat dana vihara lain.
     * Porsi boleh minus: vihara bisa memakai dana rekening bersama melebihi
     * yang masuk untuknya. Itu ditandai, bukan disembunyikan.
     */
    private function bankAccounts(?array $viharaIds, bool $tingkatYayasan): array
    {
        $accounts = ViharaBankAccount::query()
            ->with(['entity:id,legal_name', 'viharas:id,name'])
            ->where('active', true)
            ->when($viharaIds !== null, fn ($q) => $q->where(
                fn ($w) => $w->whereDoesntHave('viharas')
                    ->orWhereHas('viharas', fn ($p) => $p->whereIn('viharas.id', $viharaIds)),
            ))
            ->orderBy('bank_name')
            ->orderBy('id')
            ->get();

        $porsi = $this->porsiPerVihara();

        $saldoBuku = RekeningJurnal::saldoPerRekening();

        return $accounts->map(function (ViharaBankAccount $a) use ($saldoBuku, $porsi, $viharaIds, $tingkatYayasan) {
            $saldo = $saldoBuku[$a->id] ?? 0.0;

            $rincian = collect($porsi[$a->id] ?? [])
                ->when($viharaIds !== null, fn ($c) => $c->filter(
                    fn ($r, $viharaId) => in_array((int) $viharaId, $viharaIds, true),
                ))
                ->map(fn ($nilai, $viharaId) => [
                    'vihara_id' => (int) $viharaId,
                    'vihara_name' => $nilai['nama'],
                    'porsi' => number_format($nilai['porsi'], 2, '.', ''),
                ])
                ->values()
                ->all();

            $porsiSaya = array_sum(array_map(fn ($r) => (float) $r['porsi'], $rincian));

            return [
                'id' => $a->id,
                'entity_id' => $a->entity_id,
                'entity_name' => $a->entity?->legal_name,
                // Kosong = dipakai seluruh vihara di yayasan itu.
                'vihara_names' => $a->viharas->pluck('name')->all(),
                'bank_name' => $a->bank_name,
                'account_number' => $a->account_number,
                'account_name' => $a->account_name,
                // Saldo utuh hanya untuk yang berhak melihat seluruh isinya.
                'saldo' => $tingkatYayasan ? number_format($saldo, 2, '.', '') : null,
                'saldo_penuh_tersedia' => $tingkatYayasan,
                'porsi' => number_format($porsiSaya, 2, '.', ''),
                'porsi_per_vihara' => $tingkatYayasan ? $rincian : [],
            ];
        })->values()->all();
    }

    /**
     * Masuk − keluar per (rekening, vihara). Dipakai menghitung porsi tiap
     * vihara pada rekening bersama.
     *
     * @return array<int, array<int, array{nama: string, porsi: float}>>
     */
    private function porsiPerVihara(): array
    {
        $baris = DB::query()->fromSub(
            DB::table('penerimaan')->where('status', 'posted')->whereNotNull('bank_account_id')
                ->selectRaw('bank_account_id, vihara_id, amount AS nilai')
                ->unionAll(
                    DB::table('pembayaran')->where('status', 'posted')->whereNotNull('bank_account_id')
                        ->selectRaw('bank_account_id, vihara_id, -amount AS nilai'),
                )
                ->unionAll(
                    DB::table('petty_cash_movements')->where('status', 'posted')
                        ->where('subtype', 'topup')->whereNotNull('source_bank_account_id')
                        ->selectRaw('source_bank_account_id AS bank_account_id, vihara_id, -amount AS nilai'),
                )
                ->unionAll(
                    DB::table('km_settlements')->where('status', 'settled')->whereNotNull('bank_account_id')
                        ->selectRaw('bank_account_id, vihara_id, net AS nilai'),
                )
                ->unionAll(
                    DB::query()->fromSub(RekeningJurnal::baris(), 'j')
                        ->selectRaw('bank_account_id, vihara_id, masuk - keluar AS nilai'),
                ),
            'm',
        )
            ->selectRaw('bank_account_id, vihara_id, SUM(nilai) AS porsi')
            ->whereNotNull('vihara_id')
            ->groupBy('bank_account_id', 'vihara_id')
            ->get();

        $nama = Vihara::query()->pluck('name', 'id');

        $out = [];
        foreach ($baris as $r) {
            $out[(int) $r->bank_account_id][(int) $r->vihara_id] = [
                'nama' => $nama[$r->vihara_id] ?? '—',
                'porsi' => (float) $r->porsi,
            ];
        }

        return $out;
    }

    /** Saldo kas kecil per PIC (posted topup − posted usage). */
    private function kasKecil(?array $viharaIds): array
    {
        $pics = PettyCashPic::query()
            ->where('active', true)
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->orderBy('name')
            ->get(['id', 'name']);

        $agg = DB::table('petty_cash_movements')
            ->where('status', 'posted')
            ->whereNotNull('pic_id')
            ->groupBy('pic_id')
            ->selectRaw("pic_id, COALESCE(SUM(CASE WHEN subtype = 'topup' THEN amount ELSE -amount END), 0) AS saldo")
            ->pluck('saldo', 'pic_id');

        $total = 0.0;
        $rows = $pics->map(function ($pic) use ($agg, &$total) {
            $saldo = (float) ($agg[$pic->id] ?? 0);
            $total += $saldo;

            return [
                'id' => $pic->id,
                'name' => $pic->name,
                'saldo' => number_format($saldo, 2, '.', ''),
            ];
        })->values()->all();

        // Akun COA kas kecil, dibaca dari bagan akun supaya kartu ikut
        // berubah bila nama akunnya diubah (FV-73). Mutasi kas kecil selalu
        // memakai 1110 (PettyCashController).
        $akun = \App\Models\Account::query()->where('code', '1110')->first(['code', 'name']);

        return [
            'pics' => $rows,
            'total' => number_format($total, 2, '.', ''),
            'akun' => $akun ? ['code' => $akun->code, 'name' => $akun->name] : null,
        ];
    }

    /** Kas tunai = penerimaan tunai − pembayaran tunai − topup kas kecil dari kas tunai (posted). */
    /**
     * Kas tunai (1115 Kas Penerimaan Langsung) — kartu tersendiri (FV-52).
     *
     * Dihitung dari BUKU BESAR, bukan dari dokumen. Dulu dihitung ulang dari
     * penerimaan tunai − pembayaran tunai − topup kas kecil, dan hitungan
     * seperti itu pasti menyimpang begitu ada jurnal lain yang menyentuh 1115
     * — mis. setoran tunai ke bank yang dicatat saat rekonsiliasi. Dengan
     * membaca jurnalnya, angka di Kas & Bank dijamin sama dengan saldo akun
     * 1115 di Laporan Posisi Keuangan (FV-52 poin 8).
     *
     * Uang tunai dipegang masing-masing vihara, jadi selain totalnya
     * dikirim juga rinciannya per vihara.
     *
     * @return array{total: string, per_vihara: list<array{vihara_id: int|null, vihara: string, saldo: string}>}
     */
    private function kasTunai(?array $viharaIds): array
    {
        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->leftJoin('viharas as v', 'v.id', '=', 'je.vihara_id')
            ->where('jl.account_code', self::AKUN_KAS_TUNAI)
            // Jurnal TERPOSTING, sama dengan Laporan Posisi Keuangan. Jangan
            // menyaring status = posted: jurnal manual yang dibatalkan
            // berstatus cancelled tetapi pembaliknya posted, sehingga saldo
            // kurang sebesar nilai jurnal yang dibatalkan.
            ->whereNotNull('je.posted_at')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('je.vihara_id', $viharaIds))
            ->groupBy('je.vihara_id', 'v.name')
            ->selectRaw('je.vihara_id, v.name as vihara, SUM(jl.debit - jl.credit) as saldo')
            ->orderBy('v.name')
            ->get();

        $total = 0.0;
        $perVihara = [];
        foreach ($rows as $r) {
            $saldo = (float) $r->saldo;
            $total += $saldo;
            $perVihara[] = [
                'vihara_id' => $r->vihara_id !== null ? (int) $r->vihara_id : null,
                'vihara' => $r->vihara ?? 'Tingkat yayasan',
                'saldo' => number_format($saldo, 2, '.', ''),
            ];
        }

        return [
            'total' => number_format($total, 2, '.', ''),
            'per_vihara' => $perVihara,
        ];
    }

    /**
     * Mutasi Kas Tunai (1115) terbaru, dari buku besar — sumber yang sama
     * dengan saldo kartunya. Jurnal yang dibatalkan tetap tampil bersama
     * pembaliknya (keduanya bertanda), karena keduanya ada di buku besar.
     *
     * @return list<array<string, mixed>>
     */
    private function mutasiKasTunai(?array $viharaIds): array
    {
        $rows = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->leftJoin('viharas as v', 'v.id', '=', 'je.vihara_id')
            ->leftJoin('penerimaan as pn', function ($j) {
                $j->on('pn.id', '=', 'je.reference_id')->whereIn('je.reference_type', ['penerimaan', 'penerimaan_void']);
            })
            ->leftJoin('pembayaran as pb', function ($j) {
                $j->on('pb.id', '=', 'je.reference_id')->whereIn('je.reference_type', ['pembayaran', 'pembayaran_void']);
            })
            ->where('jl.account_code', self::AKUN_KAS_TUNAI)
            ->whereNotNull('je.posted_at')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('je.vihara_id', $viharaIds))
            ->orderByDesc('je.entry_date')
            ->orderByDesc('je.id')
            ->limit(self::BATAS_MUTASI)
            ->get([
                'je.id as je_id', 'je.entry_date', 'je.description', 'je.reference_type', 'je.status',
                'v.name as vihara', 'jl.debit', 'jl.credit',
                DB::raw('COALESCE(pn.code, pb.code) as kode'),
            ]);

        return $rows->map(fn ($r) => [
            'date' => substr((string) $r->entry_date, 0, 10),
            'name' => $r->description,
            'je_id' => (int) $r->je_id,
            'kode' => $r->kode,
            'sumber' => $r->reference_type,
            'vihara' => $r->vihara ?? 'Tingkat yayasan',
            'dibatalkan' => $r->status === 'cancelled',
            'pembalik' => str_ends_with((string) $r->reference_type, '_void'),
            'masuk' => (float) $r->debit > 0 ? number_format((float) $r->debit, 2, '.', '') : null,
            'keluar' => (float) $r->credit > 0 ? number_format((float) $r->credit, 2, '.', '') : null,
        ])->all();
    }

    /**
     * Mutasi Kas Kecil terbaru per PIC — dokumen kas kecil posted milik PIC
     * aktif, persis rumus saldo kartu Kas Kecil (topup masuk, sisanya keluar).
     *
     * @return list<array<string, mixed>>
     */
    private function mutasiKasKecil(?array $viharaIds): array
    {
        $rows = DB::table('petty_cash_movements as m')
            ->join('petty_cash_pics as p', 'p.id', '=', 'm.pic_id')
            ->leftJoin('viharas as v', 'v.id', '=', 'm.vihara_id')
            ->where('m.status', 'posted')
            ->where('p.active', true)
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('p.vihara_id', $viharaIds))
            ->orderByDesc('m.movement_date')
            ->orderByDesc('m.id')
            ->limit(self::BATAS_MUTASI)
            ->get([
                'm.id', 'm.movement_date', 'm.subtype', 'm.amount', 'm.name as nama', 'm.description', 'm.notes',
                'm.category', 'm.reference', 'p.name as pic', 'v.name as vihara',
            ]);

        return $rows->map(function ($r) {
            $topup = $r->subtype === 'topup';
            // Penggunaan: Nama Pengeluaran dari master (FV-82); mutasi lama
            // memakai keterangan keperluannya.
            $ket = $topup
                ? 'Pengisian kas kecil'.($r->notes ? ' — '.$r->notes : '')
                : ($r->nama ?: ($r->description ?: 'Pemakaian kas kecil'));

            return [
                'id' => (int) $r->id,
                'date' => substr((string) $r->movement_date, 0, 10),
                'name' => $ket,
                'jenis' => $topup ? 'Pengisian' : 'Pemakaian',
                'pic' => $r->pic,
                'vihara' => $r->vihara,
                'reference' => $r->reference,
                'masuk' => $topup ? number_format((float) $r->amount, 2, '.', '') : null,
                'keluar' => $topup ? null : number_format((float) $r->amount, 2, '.', ''),
            ];
        })->all();
    }

    /**
     * Mutasi bank terakhir (cap 50): penerimaan/pembayaran posted yang lewat
     * rekening + pengisian kas kecil bersumber rekening.
     */
    private function mutasi(?array $viharaIds, ?int $bankAccountId): array
    {
        $scope = function ($q, string $bankColumn) use ($viharaIds, $bankAccountId) {
            $q->where('status', 'posted')->whereNotNull($bankColumn);
            if ($viharaIds !== null) {
                $q->whereIn('vihara_id', $viharaIds);
            }
            if ($bankAccountId) {
                $q->where($bankColumn, $bankAccountId);
            }

            return $q;
        };

        $penerimaan = $scope(DB::table('penerimaan'), 'bank_account_id')->selectRaw(
            "id, date, COALESCE(name, code) AS name, 'Penerimaan' AS tipe, "
            . 'bank_account_id, amount AS masuk, NULL::numeric AS keluar',
        );
        $pembayaran = $scope(DB::table('pembayaran'), 'bank_account_id')->selectRaw(
            "id, date, COALESCE(name, code) AS name, 'Pengeluaran' AS tipe, "
            . 'bank_account_id, NULL::numeric AS masuk, amount AS keluar',
        );
        $topup = $scope(DB::table('petty_cash_movements')->where('subtype', 'topup'), 'source_bank_account_id')
            ->selectRaw(
                "id, movement_date AS date, 'Pengisian Kas Kecil — ' || COALESCE(recipient, '-') AS name, "
                . "'Pengeluaran' AS tipe, source_bank_account_id AS bank_account_id, "
                . 'NULL::numeric AS masuk, amount AS keluar',
            );

        // Payout settlement KM masuk rekening (net) — tidak lewat penerimaan.
        $settlement = DB::table('km_settlements')
            ->where('status', 'settled')
            ->whereNotNull('bank_account_id')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->selectRaw(
                "id, COALESCE((SELECT b.date FROM bank_statement_lines b WHERE b.id = km_settlements.bank_statement_line_id), settled_at::date) AS date, "
                . "'Settlement KM ' || ref AS name, "
                . "'Penerimaan' AS tipe, bank_account_id, net AS masuk, NULL::numeric AS keluar",
            );

        // Transfer antar rekening, jurnal manual, setoran tunai: tanpa dokumen,
        // rekeningnya di baris jurnal (RekeningJurnal).
        $jurnal = DB::query()->fromSub(RekeningJurnal::baris(), 'j')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->when($bankAccountId, fn ($q) => $q->where('bank_account_id', $bankAccountId))
            ->selectRaw(
                "id, date, CASE reference_type WHEN 'transfer_rekening' THEN 'Transfer antar rekening — ' "
                . "WHEN 'setoran_tunai' THEN '' WHEN 'penyesuaian_rekon' THEN '' ELSE 'Jurnal manual — ' END || COALESCE(description, '') AS name, "
                . "CASE WHEN masuk > 0 THEN 'Penerimaan' ELSE 'Pengeluaran' END AS tipe, bank_account_id, "
                . 'NULLIF(masuk, 0) AS masuk, NULLIF(keluar, 0) AS keluar',
            );

        $rows = DB::query()
            ->fromSub($penerimaan->unionAll($pembayaran)->unionAll($topup)->unionAll($settlement)->unionAll($jurnal), 'm')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $labels = ViharaBankAccount::query()
            ->get(['id', 'bank_name', 'account_number'])
            ->mapWithKeys(fn ($a) => [$a->id => $a->label()]);

        return $rows->map(fn ($r) => [
            'date' => $r->date instanceof \DateTimeInterface ? $r->date->format('Y-m-d') : substr((string) $r->date, 0, 10),
            'name' => $r->name,
            'tipe' => $r->tipe,
            'bank_account_id' => (int) $r->bank_account_id,
            'bank_label' => $labels[(int) $r->bank_account_id] ?? null,
            'masuk' => $r->masuk !== null ? number_format((float) $r->masuk, 2, '.', '') : null,
            'keluar' => $r->keluar !== null ? number_format((float) $r->keluar, 2, '.', '') : null,
        ])->all();
    }
}
