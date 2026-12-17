<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vihara;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Jurnal saldo awal yang tanggalnya jatuh DI DALAM periode laporan (organisasi
 * mulai memakai sistem di tengah tahun) disajikan sebagai saldo awal, bukan
 * sebagai kenaikan aset neto atau arus kas periode itu. Tanpa ini, baris
 * pendapatan − beban tidak sama dengan "kenaikan aset neto" dan saldo awal
 * kas terbaca sebagai uang masuk.
 *
 * Jalankan dengan DB tes: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class LaporanSaldoAwalTest extends TestCase
{
    use RefreshDatabase;

    private Vihara $vvg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            BaselineEntityCoaSeeder::class,
            ViharaSeeder::class,
            TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class,
            RbacSeeder::class,
        ]);
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
        $this->vvg = Vihara::where('code', 'VVG')->firstOrFail();

        // Mulai pakai sistem 1 Juli: saldo awal bank 5 jt.
        $this->jurnal('2026-07-01', '1120', '3100', 5000000, ['saldo_awal' => true, 'description' => 'Saldo awal Mandiri']);
        // Juli: donasi tunai 1 jt, beban operasional 300 rb.
        $this->jurnal('2026-07-10', '1120', '4310', 1000000);
        $this->jurnal('2026-07-15', '6100', '1120', 300000);
    }

    private function jurnal(string $tanggal, string $debit, string $kredit, float $nominal, array $extra = []): void
    {
        $this->postJson('/api/journal-entries', $extra + [
            'entity_id' => $this->vvg->entity_id,
            'vihara_id' => $this->vvg->id,
            'entry_date' => $tanggal,
            'description' => 'Uji jurnal manual',
            'posting' => true,
            'lines' => [
                ['account_code' => $debit, 'debit' => $nominal, 'credit' => 0],
                ['account_code' => $kredit, 'debit' => 0, 'credit' => $nominal],
            ],
        ])->assertStatus(201);
    }

    private function isak35(string $query): array
    {
        return $this->getJson("/api/laporan/isak35?{$query}&vihara_id={$this->vvg->id}")->assertOk()->json();
    }

    private function assertLaporanJuli(array $r): void
    {
        $this->assertSame('1000000.00', $r['penghasilan']['pendapatan']['total']);
        $this->assertSame('300000.00', $r['penghasilan']['beban']['total']);
        // Kenaikan = pendapatan − beban, tanpa saldo awal 5 jt di dalamnya.
        $this->assertSame('700000.00', $r['penghasilan']['kenaikan']['total']);

        $this->assertSame('5000000.00', $r['perubahan']['awal']['total']);
        $this->assertSame('700000.00', $r['perubahan']['kenaikan']['total']);
        $this->assertSame('5700000.00', $r['perubahan']['akhir']['total']);

        $this->assertSame('5700000.00', $r['posisi']['aset_neto']['total']);
        $this->assertTrue($r['posisi']['balance_ok']);

        // Saldo awal kas masuk "kas awal", bukan arus kas periode.
        $this->assertSame('5000000.00', $r['arus_kas']['kas_awal']);
        $this->assertSame('700000.00', $r['arus_kas']['operasi']['total']);
        $this->assertSame('5700000.00', $r['arus_kas']['kas_akhir']);
        $this->assertTrue($r['arus_kas']['check_kas_akhir_ok']);
    }

    public function test_saldo_awal_di_tengah_tahun_masuk_saldo_awal_bukan_kenaikan(): void
    {
        $this->assertLaporanJuli($this->isak35('mode=ytd&year=2026'));
        $this->assertLaporanJuli($this->isak35('mode=bulan&year=2026&month=7'));
    }

    public function test_bulan_berikutnya_tetap_membawa_saldo_awal(): void
    {
        $r = $this->isak35('mode=bulan&year=2026&month=8');
        $this->assertSame('5700000.00', $r['perubahan']['awal']['total']);
        $this->assertSame('0.00', $r['penghasilan']['kenaikan']['total']);
        $this->assertSame('5700000.00', $r['perubahan']['akhir']['total']);
        $this->assertSame('5700000.00', $r['arus_kas']['kas_awal']);
    }

    public function test_periode_sebelum_mulai_pakai_sistem_kosong(): void
    {
        $r = $this->isak35('mode=bulan&year=2026&month=6');
        $this->assertSame('0.00', $r['perubahan']['awal']['total']);
        $this->assertSame('0.00', $r['perubahan']['akhir']['total']);
        $this->assertSame('0.00', $r['arus_kas']['kas_awal']);
        $this->assertSame('0.00', $r['posisi']['total_aset']);
    }

    public function test_konsolidasi_memisahkan_saldo_awal_dari_kenaikan(): void
    {
        $r = $this->getJson('/api/laporan/konsolidasi?mode=ytd&year=2026')->assertOk()->json();
        $vvg = collect($r['per_yayasan'])
            ->flatMap(fn ($y) => $y['per_vihara'])
            ->firstWhere('vihara.code', 'VVG');

        $this->assertSame('700000.00', $vvg['kenaikan']['total']);
        $this->assertSame('5700000.00', $vvg['posisi']['aset_neto']['total']);
        $this->assertSame('700000.00', $vvg['arus_kas_bersih']);
    }
}
