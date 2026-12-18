<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mutasi rekening yang hanya tercatat di jurnal — tanpa dokumen penerimaan,
 * pembayaran, atau kas kecil: transfer antar rekening, jurnal manual ke akun
 * bank, setoran kas tunai, dan jurnal penyesuaian dari rekonsiliasi.
 * Rekeningnya ada di journal_lines.bank_account_id.
 *
 * Sumber tunggal untuk saldo & mutasi per rekening (Kas & Bank, kartu
 * Rekonsiliasi Bank) dan untuk baris sistem rekonsiliasi.
 */
class RekeningJurnal
{
    public const TRANSFER = 'transfer_rekening';
    public const MANUAL = 'manual';
    public const SETORAN_TUNAI = 'setoran_tunai';
    public const PENYESUAIAN = 'penyesuaian_rekon';

    public const SUMBER = [self::TRANSFER, self::MANUAL, self::SETORAN_TUNAI, self::PENYESUAIAN];

    /** Label tampilan per jenis sumber. */
    public const LABEL = [
        self::TRANSFER => 'Transfer antar rekening',
        self::MANUAL => 'Jurnal manual',
        self::SETORAN_TUNAI => 'Setoran kas tunai',
        self::PENYESUAIAN => 'Penyesuaian rekonsiliasi',
    ];

    /**
     * Baris jurnal posted ber-rekening dari sumber di atas. Kolom: id
     * (journal_lines.id), journal_entry_id, bank_account_id, vihara_id,
     * date, description, reference_type, saldo_awal, masuk, keluar.
     *
     * @param  array<int, string>|null  $sumber  batasi jenis sumber
     */
    public static function baris(?array $sumber = null): Builder
    {
        return self::dasar($sumber)
            ->select([
                'jl.id', 'jl.journal_entry_id', 'jl.bank_account_id', 'je.vihara_id',
                'je.entry_date as date', 'je.description', 'je.reference_type', 'je.saldo_awal',
                'jl.debit as masuk', 'jl.credit as keluar',
            ]);
    }

    /** Query baris jurnal ber-rekening tanpa kolom terpilih. */
    private static function dasar(?array $sumber = null): Builder
    {
        return DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.status', 'posted')
            // Jurnal yang sudah dibalik (batal approve rekonsiliasi) tidak
            // dihitung; pembaliknya pun tidak (reference_type *_void).
            ->whereNull('je.voided_at')
            ->whereNotNull('jl.bank_account_id')
            ->whereIn('je.reference_type', $sumber ?? self::SUMBER);
    }

    /**
     * Saldo buku per rekening (bank_account_id => saldo): penerimaan −
     * pembayaran − pengisian kas kecil + settlement KM yang sudah
     * direkonsiliasi + mutasi jurnal ber-rekening (transfer, jurnal manual
     * termasuk saldo awal, setoran tunai). Dipakai Kas & Bank dan kartu
     * Rekonsiliasi Bank supaya angkanya selalu sama.
     *
     * @param  string|null  $sampai  'Y-m-d' — saldo per akhir tanggal itu
     *                               (null = semua transaksi)
     * @return array<int, float>
     */
    public static function saldoPerRekening(?string $sampai = null): array
    {
        $per = fn (string $kolom) => fn ($q) => $q->when($sampai !== null, fn ($w) => $w->where($kolom, '<=', $sampai));

        $sumber = DB::table('penerimaan')->where('status', 'posted')->whereNotNull('bank_account_id')
            ->tap($per('date'))
            ->selectRaw('bank_account_id, amount AS nilai')
            ->unionAll(DB::table('pembayaran')->where('status', 'posted')->whereNotNull('bank_account_id')
                ->tap($per('date'))
                ->selectRaw('bank_account_id, -amount AS nilai'))
            ->unionAll(DB::table('petty_cash_movements')->where('status', 'posted')
                ->where('subtype', 'topup')->whereNotNull('source_bank_account_id')
                ->tap($per('movement_date'))
                ->selectRaw('source_bank_account_id AS bank_account_id, -amount AS nilai'))
            // Hanya settlement yang transfernya sudah direkonsiliasi (berjurnal);
            // tanggalnya = tanggal jurnal uang masuknya.
            ->unionAll(DB::table('km_settlements as ks')->where('ks.status', 'settled')->whereNotNull('ks.bank_account_id')
                ->leftJoin('journal_entries as kje', 'kje.id', '=', 'ks.journal_entry_id')
                ->tap($per('kje.entry_date'))
                ->selectRaw('ks.bank_account_id, ks.net AS nilai'))
            ->unionAll(self::dasar()->tap($per('je.entry_date'))->selectRaw('jl.bank_account_id, jl.debit - jl.credit AS nilai'));

        return DB::query()->fromSub($sumber, 'm')
            ->groupBy('bank_account_id')
            ->selectRaw('bank_account_id, SUM(nilai) AS saldo')
            ->pluck('saldo', 'bank_account_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** Nama baris untuk daftar mutasi / rekonsiliasi. */
    public static function nama(object $r): string
    {
        $label = self::LABEL[$r->reference_type] ?? 'Jurnal';
        $desc = trim((string) $r->description);
        if ($desc === '' || str_starts_with(mb_strtolower($desc), mb_strtolower($label))) {
            return $desc !== '' ? $desc : $label;
        }

        return "{$label} — {$desc}";
    }
}
