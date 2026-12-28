<?php

namespace Tests\Feature;

use App\Models\Pembayaran;
use App\Models\User;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Akun 7140 dan kategori komisi_platform tampil dengan satu nama:
 * "Komisi KalyanaMitta".
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class NamaKomisiKmTest extends TestCase
{
    use RefreshDatabase;

    private const NAMA = 'Komisi KalyanaMitta';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([BaselineEntityCoaSeeder::class, ViharaSeeder::class, RbacSeeder::class]);
    }

    private function namaAkun(string $nama): void
    {
        DB::table('accounts')->where('code', '7140')->update(['name' => $nama]);
    }

    private function namaKategori(string $nama): void
    {
        DB::table('transaction_categories')->where('code', 'komisi_platform')->update(['name' => $nama]);
    }

    /** @return array{akun: string, kategori: string} */
    private function tersimpan(): array
    {
        return [
            'akun' => DB::table('accounts')->where('code', '7140')->value('name'),
            'kategori' => DB::table('transaction_categories')->where('code', 'komisi_platform')->value('name'),
        ];
    }

    private function migrasi(): object
    {
        return require database_path('migrations/2026_12_28_100000_nama_komisi_kalyanamitta.php');
    }

    public function test_pemasangan_baru_langsung_memakai_nama_baru(): void
    {
        $this->assertSame(['akun' => self::NAMA, 'kategori' => self::NAMA], $this->tersimpan());
        $this->assertSame(self::NAMA, Pembayaran::CATEGORIES['komisi_platform']['label']);
    }

    public function test_laporan_keuangan_memakai_nama_baru(): void
    {
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());

        $baris = $this->getJson('/api/laporan/isak35?mode=ytd&year=2026')->assertOk()->json('penghasilan.beban.rows');
        $this->assertSame(
            'Beban Fundraising (Komisi KalyanaMitta)',
            array_column($baris, 'label', 'group')['fundraising'],
        );
    }

    public function test_migrasi_mengganti_nama_lama_yang_tersimpan(): void
    {
        $this->namaAkun('Biaya Platform / Komisi KalyanaMitta');
        $this->namaKategori('Biaya Platform / Komisi KM');
        $lain = DB::table('accounts')->where('code', '!=', '7140')->orderBy('code')->pluck('name', 'code')->all();

        $this->migrasi()->up();

        $this->assertSame(['akun' => self::NAMA, 'kategori' => self::NAMA], $this->tersimpan());
        $this->assertSame($lain, DB::table('accounts')->where('code', '!=', '7140')->orderBy('code')->pluck('name', 'code')->all());

        $this->migrasi()->down();
        $this->assertSame([
            'akun' => 'Biaya Platform / Komisi KalyanaMitta', 'kategori' => 'Biaya Platform / Komisi KM',
        ], $this->tersimpan());
    }

    public function test_migrasi_tidak_menimpa_nama_yang_diganti_pengurus(): void
    {
        $this->namaAkun('Potongan KM');
        $this->namaKategori('Potongan dari KM');

        $this->migrasi()->up();

        $this->assertSame(['akun' => 'Potongan KM', 'kategori' => 'Potongan dari KM'], $this->tersimpan());
    }
}
