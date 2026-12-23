<?php

namespace App\Services;

use App\Models\KmDonation;
use App\Models\KmSettlement;
use App\Models\Pembayaran;
use App\Models\Penerimaan;

/**
 * Transaksi yang lahir dari KalyanaMitta: penerimaan donasi (webhook) dan
 * pembayaran komisi (saat transfer KM di-approve di rekonsiliasi).
 *
 * Keduanya tidak boleh dibatalkan sendiri-sendiri dari daftar transaksi.
 * Status donasi, settlement, dan kabar ke KM tidak ikut berubah, sehingga
 * piutang KalyanaMitta (1160) tidak lagi cocok dan bisa minus. Pembatalan
 * yang benar ada di rekonsiliasi (KmSettlementPosting::batalkan), yang
 * memanggil VoidService langsung dan karena itu tidak terkena larangan ini.
 */
class TransaksiKm
{
    public const TOLAK_DONASI = 'Donasi KalyanaMitta tidak bisa dibatalkan di sini. '
        . 'Kalau salah mencocokkan transfernya, batalkan dari menu Rekonsiliasi. Kalau donasinya yang salah, hubungi Finance KM.';

    public const TOLAK_KOMISI = 'Komisi KalyanaMitta tidak bisa dibatalkan di sini. '
        . 'Batalkan approve transfernya dari menu Rekonsiliasi, komisinya ikut dibatalkan.';

    /** Hentikan pembatalan dari daftar transaksi bila barisnya dikelola KM. */
    public static function tolakPembatalan(Penerimaan|Pembayaran $transaksi): void
    {
        if ($transaksi instanceof Penerimaan) {
            abort_if(self::penerimaanIds([$transaksi->id]) !== [], 422, self::TOLAK_DONASI);

            return;
        }
        abort_if(self::pembayaranIds([$transaksi->id]) !== [], 422, self::TOLAK_KOMISI);
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, int> id penerimaan yang berasal dari donasi KM
     */
    public static function penerimaanIds(array $ids): array
    {
        return $ids === [] ? [] : KmDonation::query()->whereIn('penerimaan_id', $ids)
            ->pluck('penerimaan_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, int> id pembayaran komisi settlement KM
     */
    public static function pembayaranIds(array $ids): array
    {
        return $ids === [] ? [] : KmSettlement::query()->whereIn('komisi_pembayaran_id', $ids)
            ->pluck('komisi_pembayaran_id')->map(fn ($id) => (int) $id)->all();
    }
}
