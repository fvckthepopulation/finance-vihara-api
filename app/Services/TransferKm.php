<?php

namespace App\Services;

use App\Models\KmSettlement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Posisi uang donasi KalyanaMitta per satu tanggal — satu-satunya sumber
 * angka "masih di KM" dan "sudah ditransfer, belum dicocokkan" untuk Dana
 * Umat, Piutang KalyanaMitta, dan semua laporan, supaya tidak berbeda antar
 * halaman.
 *
 * Hanya keterangan: jurnal dan total laporan tidak dihitung dari sini. Saldo
 * 1160 = di_km + ditransfer (gross) + lainnya (jurnal manual).
 *
 * Transfer dianggap dicocokkan sejak tanggal mutasinya di rekening koran —
 * tanggal yang sama dengan jurnal bank & komisinya (KmSettlementPosting) —
 * jadi laporan bulan lampau tetap menampilkan posisi pada akhir bulan itu.
 */
class TransferKm
{
    /** Tanggal transfer tercatat di rekening koran; null = belum dicocokkan. */
    private const TGL_KORAN = "CASE WHEN s.status = 'settled' THEN COALESCE(l.date, je.entry_date, CAST(s.reconciled_at AS date), CAST(s.settled_at AS date)) END";

    /**
     * @param  array<int, int>|null  $viharaIds  null = semua organisasi
     * @return array{di_km: float, ditransfer: float, komisi: float, neto: float}
     */
    public static function posisi(string $sampai, ?array $viharaIds, ?int $entityId = null): array
    {
        $akhirHari = self::akhirHari($sampai);
        $belumCocok = '('.self::TGL_KORAN.') IS NULL OR ('.self::TGL_KORAN.') > ?';

        $donasi = self::batasi(DB::table('km_donations as d'), 'd.vihara_id', $viharaIds, $entityId)
            ->join('penerimaan as p', 'p.id', '=', 'd.penerimaan_id')
            ->leftJoin('km_settlements as s', 's.id', '=', 'd.settlement_id')
            ->leftJoin('bank_statement_lines as l', 'l.id', '=', 's.bank_statement_line_id')
            ->leftJoin('journal_entries as je', 'je.id', '=', 's.journal_entry_id')
            ->where('p.status', 'posted')
            ->where('p.date', '<=', $sampai)
            ->selectRaw('COALESCE(SUM(CASE WHEN s.id IS NULL OR s.settled_at > ? THEN d.amount ELSE 0 END), 0) AS di_km', [$akhirHari])
            ->selectRaw("COALESCE(SUM(CASE WHEN s.settled_at <= ? AND ({$belumCocok}) THEN d.amount ELSE 0 END), 0) AS ditransfer", [$akhirHari, $sampai])
            ->first();

        $transfer = self::dasar($viharaIds, $entityId)
            ->where('s.settled_at', '<=', $akhirHari)
            ->whereRaw("({$belumCocok})", [$sampai])
            ->selectRaw('COALESCE(SUM(s.komisi), 0) AS komisi, COALESCE(SUM(s.net), 0) AS neto')
            ->first();

        return [
            'di_km' => (float) $donasi->di_km,
            'ditransfer' => (float) $donasi->ditransfer,
            'komisi' => (float) $transfer->komisi,
            'neto' => (float) $transfer->neto,
        ];
    }

    /**
     * Yang masih menunggu per satu tanggal, beserta jumlahnya: donasi yang
     * masih di KM dan transfer yang belum dicocokkan, keduanya neto (sebesar
     * uang yang dicari di rekening koran). Nominalnya dari posisi().
     *
     * Bila ada donasi di KM yang potongannya belum diketahui, `komisi` null
     * dan `total` memakai nilai donasinya — jangan menebak netonya.
     *
     * @param  array<int, int>|null  $viharaIds
     * @return array{di_km: array{jumlah: int, total: float, donasi: float, komisi: ?float}, ditransfer: array{jumlah: int, total: float}}
     */
    public static function menunggu(string $tanggal, ?array $viharaIds): array
    {
        $posisi = self::posisi($tanggal, $viharaIds);
        $akhirHari = self::akhirHari($tanggal);

        $diKm = self::batasi(DB::table('km_donations as d'), 'd.vihara_id', $viharaIds, null)
            ->join('penerimaan as p', 'p.id', '=', 'd.penerimaan_id')
            ->leftJoin('km_settlements as s', 's.id', '=', 'd.settlement_id')
            ->where('p.status', 'posted')->where('p.date', '<=', $tanggal)
            ->where(fn ($q) => $q->whereNull('s.id')->orWhere('s.settled_at', '>', $akhirHari))
            ->selectRaw('COUNT(*) AS n, COUNT(d.komisi) AS diketahui, COALESCE(SUM(d.komisi), 0) AS komisi')
            ->first();
        $komisi = (int) $diKm->diketahui === (int) $diKm->n ? (float) $diKm->komisi : null;
        $transfer = self::dasar($viharaIds, null)
            ->where('s.settled_at', '<=', $akhirHari)
            ->whereRaw('(('.self::TGL_KORAN.') IS NULL OR ('.self::TGL_KORAN.') > ?)', [$tanggal])
            ->count();

        return [
            'di_km' => [
                'jumlah' => (int) $diKm->n,
                'total' => $posisi['di_km'] - ($komisi ?? 0.0),
                'donasi' => $posisi['di_km'],
                'komisi' => $komisi,
            ],
            'ditransfer' => ['jumlah' => $transfer, 'total' => $posisi['neto']],
        ];
    }

    /** Uang KM yang tercatat masuk rekening koran dalam rentang tanggal (neto). */
    public static function netoMasuk(string $dari, string $sampai, ?array $viharaIds): float
    {
        return (float) self::dasar($viharaIds, null)
            ->whereRaw('('.self::TGL_KORAN.') BETWEEN ? AND ?', [$dari, $sampai])
            ->sum('s.net');
    }

    /**
     * Transfer KM dalam periode, ditambah transfer sebelum periode yang pada
     * akhir periode masih belum dicocokkan. Terbaru dulu.
     *
     * @param  array<int, int>|null  $viharaIds
     * @return list<array<string, mixed>>
     */
    public static function daftar(string $dari, string $sampai, ?array $viharaIds, ?int $entityId = null): array
    {
        $tgl = self::TGL_KORAN;

        return self::dasar($viharaIds, $entityId)
            ->leftJoin('viharas as v', 'v.id', '=', 's.vihara_id')
            ->leftJoin('vihara_bank_accounts as b', 'b.id', '=', 's.bank_account_id')
            ->where('s.settled_at', '<=', self::akhirHari($sampai))
            ->where(fn ($q) => $q
                ->where('s.settled_at', '>=', self::awalHari($dari))
                ->orWhereRaw("({$tgl}) IS NULL OR ({$tgl}) > ?", [$sampai]))
            ->orderByDesc('s.settled_at')->orderByDesc('s.id')
            ->limit(200)
            ->get([
                's.id', 's.ref', 's.settled_at', 's.gross', 's.komisi', 's.net', 's.status',
                's.bank_account_id', 'b.bank_name', 'b.account_number', 'v.name as vihara_name',
                DB::raw("({$tgl}) AS tanggal_koran"),
                DB::raw('(SELECT COUNT(*) FROM km_donations d WHERE d.settlement_id = s.id) AS jumlah_donasi'),
            ])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'ref' => $r->ref,
                'tanggal' => CarbonImmutable::parse($r->settled_at)->setTimezone(config('app.timezone'))->toDateString(),
                'jumlah_donasi' => (int) $r->jumlah_donasi,
                'gross' => self::fmt((float) $r->gross),
                'komisi' => self::fmt((float) $r->komisi),
                'neto' => self::fmt((float) $r->net),
                'bank_account_id' => $r->bank_account_id !== null ? (int) $r->bank_account_id : null,
                'rekening' => trim("{$r->bank_name} {$r->account_number}") ?: null,
                'vihara_name' => $r->vihara_name,
                'status' => $r->status === KmSettlement::STATUS_SETTLED
                    ? KmSettlement::STATUS_SETTLED : KmSettlement::STATUS_MENUNGGU_REKON,
                'tanggal_koran' => $r->tanggal_koran !== null ? substr((string) $r->tanggal_koran, 0, 10) : null,
            ])
            ->all();
    }

    /**
     * Donasi di dalam satu transfer (satu group KM), terlama dulu.
     *
     * @return list<array<string, mixed>>
     */
    public static function donasi(int $settlementId): array
    {
        return DB::table('km_donations as d')
            ->leftJoin('penerimaan as p', 'p.id', '=', 'd.penerimaan_id')
            ->leftJoin('km_program_groups as g', 'g.id', '=', 'd.program_group_id')
            ->where('d.settlement_id', $settlementId)
            ->orderBy('p.date')->orderBy('d.id')
            ->get([
                'd.id', 'd.ref', 'd.category', 'd.donor_name', 'd.donor_phone', 'd.amount', 'd.name as sesi',
                'g.name as program', 'p.date', 'p.code as penerimaan_code',
            ])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'ref' => $r->ref,
                'tanggal' => $r->date !== null ? substr((string) $r->date, 0, 10) : null,
                'donatur' => $r->donor_name,
                'telepon' => $r->donor_phone,
                'program' => $r->program ?? $r->sesi,
                'category' => $r->category,
                'penerimaan_code' => $r->penerimaan_code,
                'jumlah' => self::fmt((float) $r->amount),
            ])
            ->all();
    }

    /**
     * Rincian saldo 1160 siap tampil. `lainnya` = bagian saldo yang bukan
     * dari donasi KM (jurnal manual); 0 bila semuanya terjelaskan.
     *
     * @param  array{di_km: float, ditransfer: float, komisi: float, neto: float}  $posisi
     * @return array{di_km: string, ditransfer: string, komisi: string, neto: string, lainnya: string}
     */
    public static function rincian(array $posisi, float $saldo1160): array
    {
        return [
            'di_km' => self::fmt($posisi['di_km']),
            'ditransfer' => self::fmt($posisi['ditransfer']),
            'komisi' => self::fmt($posisi['komisi']),
            'neto' => self::fmt($posisi['neto']),
            'lainnya' => self::fmt($saldo1160 - $posisi['di_km'] - $posisi['ditransfer']),
        ];
    }

    public static function fmt(float $n): string
    {
        return number_format(round($n, 2) + 0.0, 2, '.', '');
    }

    private static function dasar(?array $viharaIds, ?int $entityId)
    {
        return self::batasi(DB::table('km_settlements as s'), 's.vihara_id', $viharaIds, $entityId)
            ->leftJoin('bank_statement_lines as l', 'l.id', '=', 's.bank_statement_line_id')
            ->leftJoin('journal_entries as je', 'je.id', '=', 's.journal_entry_id');
    }

    private static function batasi($query, string $kolom, ?array $viharaIds, ?int $entityId)
    {
        return $query
            ->when($viharaIds !== null, fn ($q) => $q->whereIn($kolom, $viharaIds))
            ->when($entityId !== null, fn ($q) => $q->whereIn($kolom, fn ($w) => $w
                ->select('id')->from('viharas')->where('entity_id', $entityId)));
    }

    private static function awalHari(string $tanggal): string
    {
        return CarbonImmutable::parse($tanggal, config('app.timezone'))->startOfDay()->format('Y-m-d H:i:sP');
    }

    private static function akhirHari(string $tanggal): string
    {
        return CarbonImmutable::parse($tanggal, config('app.timezone'))->endOfDay()->format('Y-m-d H:i:s.uP');
    }
}
