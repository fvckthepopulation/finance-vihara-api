<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\KmDonation;
use App\Models\KmPendingEvent;
use App\Models\Penerimaan;
use App\Models\User;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Potongan KM per donasi (donation.komisi): kartu "Di KalyanaMitta" memakai
 * neto seperti kartu transfer. Hanya tampilan; jurnal & 1160 tetap penuh.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class NetoDiKalyanaMittaTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    private const JULI = 'mode=bulan&year=2026&month=7';

    /** Nominal dan potongan empat donasi: 680.000 − 14.000 = 666.000. */
    private const CONTOH = [1 => [100000, 5000], 2 => [50000, 2500], 3 => [30000, 1500], 4 => [500000, 5000]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.km.webhook_token' => self::TOKEN, 'services.km_api.recon_feedback_enabled' => false]);
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
        $this->travelTo('2026-07-20 10:00:00');
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
    }

    private function kirim(int $id, float $nominal, array $lain = []): TestResponse
    {
        return $this->postJson('/api/webhooks/km/donations/paid', ['donation' => $lain + [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG',
            'category' => 'dana_operasional', 'name' => 'Puja Bakti', 'donor_name' => "Umat {$id}",
            'amount' => $nominal, 'paid_at' => '2026-07-15T08:00:00+07:00',
        ]], ['Authorization' => 'Bearer '.self::TOKEN]);
    }

    private function kirimContoh(): void
    {
        foreach (self::CONTOH as $id => [$nominal, $komisi]) {
            $this->kirim($id, $nominal, ['komisi' => $komisi])->assertStatus(201);
        }
    }

    private function kartu(string $filter = ''): array
    {
        return $this->getJson('/api/km-programs?'.self::JULI.$filter)->assertOk()->json('by_status.paid');
    }

    private function diKm(): array
    {
        return $this->getJson('/api/dashboard')->assertOk()->json('perlu_dikerjakan.di_km');
    }

    private function komisi(int $id): ?float
    {
        $k = KmDonation::where('km_donation_id', $id)->firstOrFail()->komisi;

        return $k === null ? null : (float) $k;
    }

    public function test_kedua_kartu_menampilkan_neto(): void
    {
        $this->kirimContoh();

        $this->assertEquals(['count' => 4, 'amount' => 680000, 'komisi' => 14000, 'neto' => 666000], $this->kartu());
        $this->assertEquals(['jumlah' => 4, 'total' => 666000, 'donasi' => 680000, 'komisi' => 14000], $this->diKm());
    }

    public function test_neto_mengikuti_pencarian(): void
    {
        $this->kirimContoh();

        $this->assertEquals(['count' => 1, 'amount' => 500000, 'komisi' => 5000, 'neto' => 495000], $this->kartu('&cari=KM-DON-4'));
    }

    public function test_jurnal_dan_piutang_tetap_nilai_penuh(): void
    {
        $this->kirimContoh();

        $this->assertEquals(680000, DB::table('journal_lines')->where('account_code', '1160')->sum(DB::raw('debit - credit')));
        $rincian = $this->getJson('/api/laporan/isak35?'.self::JULI)->assertOk()->json('posisi.pg_rincian');
        $this->assertSame(['680000.00', '0.00'], [$rincian['di_km'], $rincian['lainnya']]);
        $this->assertEquals(680000, $this->getJson('/api/dashboard/donasi?'.self::JULI)->json('posisi_km.paid.total'));
    }

    public function test_satu_donasi_tanpa_potongan_membuat_kartu_memakai_nilai_donasi(): void
    {
        $this->kirimContoh();
        $this->kirim(5, 20000)->assertStatus(201);

        $this->assertNull($this->komisi(5));
        $this->assertEquals(['count' => 5, 'amount' => 700000, 'komisi' => null, 'neto' => null], $this->kartu());
        $this->assertEquals(['jumlah' => 5, 'total' => 700000, 'donasi' => 700000, 'komisi' => null], $this->diKm());
    }

    public function test_potongan_nol_adalah_potongan_yang_diketahui(): void
    {
        $this->kirim(1, 100000, ['komisi' => 0])->assertStatus(201);

        $this->assertEquals(['count' => 1, 'amount' => 100000, 'komisi' => 0, 'neto' => 100000], $this->kartu());
    }

    public function test_kirim_ulang_mengisi_potongan_tanpa_transaksi_baru(): void
    {
        $this->kirim(1, 100000)->assertStatus(201);
        $sebelum = [Penerimaan::count(), JournalEntry::count(), KmDonation::count()];

        $this->kirim(1, 100000, ['komisi' => 5000])->assertOk()->assertJson(['already_processed' => true]);
        $this->assertSame(5000.0, $this->komisi(1));

        // Yang sudah terisi tidak ditimpa.
        $this->kirim(1, 100000, ['komisi' => 9000])->assertOk();
        $this->assertSame(5000.0, $this->komisi(1));
        $this->assertSame($sebelum, [Penerimaan::count(), JournalEntry::count(), KmDonation::count()]);
    }

    public function test_kirim_ulang_yang_tidak_sama_persis_tidak_mengisi_apa_pun(): void
    {
        $this->kirim(1, 100000)->assertStatus(201);

        $this->kirim(1, 90000, ['komisi' => 5000])->assertOk();
        $this->kirim(1, 100000, ['komisi' => 5000, 'ref' => 'KM-DON-LAIN'])->assertOk();
        $this->kirim(99, 100000, ['komisi' => 5000, 'ref' => 'KM-DON-1'])->assertOk();

        $this->assertNull($this->komisi(1));
    }

    public function test_potongan_tidak_wajar_dikosongkan_tetapi_donasi_tetap_dicatat(): void
    {
        Log::spy();
        foreach ([-1, 100001, 12.5, 'abc', ['x']] as $i => $aneh) {
            $this->kirim($i + 1, 100000, ['komisi' => $aneh])->assertStatus(201);
            $this->assertNull($this->komisi($i + 1));
        }
        Log::shouldHaveReceived('warning')->times(5);
    }

    public function test_donasi_tertahan_membawa_potongannya_saat_diproses(): void
    {
        $ulid = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
        $asal = ['vihara_ulid' => $ulid, 'vihara_code' => 'BARU', 'vihara_name' => 'Vihara Baru'];
        $this->kirim(1, 100000, $asal + ['komisi' => 5000])->assertStatus(202);
        $this->kirim(2, 50000, $asal)->assertStatus(202);
        // Dikirim ulang saat masih tertahan: potongannya ikut dilengkapi.
        $this->kirim(2, 50000, $asal + ['komisi' => 2500])->assertStatus(202)->assertJson(['already_pending' => true]);
        $this->kirim(2, 50000, $asal + ['komisi' => 9999])->assertStatus(202);
        $this->assertSame(2, KmPendingEvent::count());

        $yayasan = DB::table('entities')->orderBy('id')->value('id');
        $this->postJson("/api/km-pending/{$ulid}/map", ['entity_id' => $yayasan, 'name' => 'Vihara Baru'])
            ->assertOk()->assertJson(['processed' => 2, 'failed' => 0]);

        $this->assertSame([5000.0, 2500.0], [$this->komisi(1), $this->komisi(2)]);
    }

    public function test_setelah_ditransfer_memakai_angka_transfernya(): void
    {
        $this->kirimContoh();
        $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-1', 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => 680000, 'komisi' => 13000, 'net' => 667000,
            'settled_at' => '2026-07-16T17:00:00+07:00', 'km_donation_ids' => [1, 2, 3, 4],
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(201);

        $k = $this->getJson('/api/km-programs?'.self::JULI)->json('by_status');
        $this->assertEquals(['count' => 4, 'amount' => 680000, 'komisi' => 13000, 'neto' => 667000], $k['ditransfer']);
        $this->assertEquals(0, $k['paid']['count']);
        $this->assertEquals(['jumlah' => 0, 'total' => 0, 'donasi' => 0, 'komisi' => 0], $this->diKm());
    }
}
