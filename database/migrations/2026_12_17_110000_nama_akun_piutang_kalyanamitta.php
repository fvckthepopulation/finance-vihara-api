<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun 1160 berganti nama: "Payment Gateway Clearing (KM)" → "Piutang
 * KalyanaMitta". Dari sisi organisasi uang donasi tertahan di KalyanaMitta
 * (bukan payment gateway) sampai ditransfer. Kode akun, jurnal, dan saldo
 * tidak berubah. Nama yang sudah diubah pengguna tidak ditimpa.
 */
return new class extends Migration
{
    private const LAMA = 'Payment Gateway Clearing (KM)';

    private const BARU = 'Piutang KalyanaMitta';

    public function up(): void
    {
        DB::table('accounts')->where('code', '1160')->where('name', self::LAMA)
            ->update(['name' => self::BARU, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('accounts')->where('code', '1160')->where('name', self::BARU)
            ->update(['name' => self::LAMA, 'updated_at' => now()]);
    }
};
