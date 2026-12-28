<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun 7140 dan kategori pengeluaran komisi_platform berganti nama menjadi
 * "Komisi KalyanaMitta". Isinya memang hanya komisi: biaya layanan dan biaya
 * pembayaran ditanggung umat, jadi kata "Biaya Platform" menyesatkan. Kode
 * akun, kode kategori, jurnal, dan nominal tidak berubah. Nama yang sudah
 * diubah pengguna tidak ditimpa.
 */
return new class extends Migration
{
    private const AKUN_LAMA = 'Biaya Platform / Komisi KalyanaMitta';

    private const KATEGORI_LAMA = 'Biaya Platform / Komisi KM';

    private const BARU = 'Komisi KalyanaMitta';

    public function up(): void
    {
        $this->ganti(self::AKUN_LAMA, self::BARU, self::KATEGORI_LAMA, self::BARU);
    }

    public function down(): void
    {
        $this->ganti(self::BARU, self::AKUN_LAMA, self::BARU, self::KATEGORI_LAMA);
    }

    private function ganti(string $akunDari, string $akunKe, string $kategoriDari, string $kategoriKe): void
    {
        DB::table('accounts')->where('code', '7140')->where('name', $akunDari)
            ->update(['name' => $akunKe, 'updated_at' => now()]);

        DB::table('transaction_categories')->where('type', 'pengeluaran')
            ->where('code', 'komisi_platform')->where('name', $kategoriDari)
            ->update(['name' => $kategoriKe, 'updated_at' => now()]);
    }
};
