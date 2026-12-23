<?php

namespace Tests\Feature;

use App\Models\KmSettlement;
use App\Models\User;
use App\Models\ViharaBankAccount;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Mode latihan: aplikasi membuatkan contoh rekening koran dari transfer
 * KalyanaMitta yang belum dicocokkan, supaya admin bisa berlatih sendiri.
 * Filenya diuji lewat endpoint unggah yang sebenarnya.
 *
 * Jalankan dengan DB tes: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class ContohRekeningKoranTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_TOKEN = 'test-km-webhook-token';

    private ViharaBankAccount $bca;

    private int $donasiKe = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.mode_latihan' => true, 'services.km.webhook_token' => self::WEBHOOK_TOKEN]);
        $this->seed([
            BaselineEntityCoaSeeder::class,
            ViharaSeeder::class,
            TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class,
            RbacSeeder::class,
        ]);
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
        $this->bca = ViharaBankAccount::where('account_number', '6280-3488-88')->firstOrFail();
    }

    private function transferKm(string $ref, int $gross, string $tanggal): KmSettlement
    {
        $header = ['Authorization' => 'Bearer '.self::WEBHOOK_TOKEN];
        $id = 100 + ++$this->donasiKe;
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG',
            'category' => 'dana_bhikkhu', 'name' => 'Dana Catupacaya', 'donor_name' => 'Umat',
            'amount' => $gross, 'paid_at' => "{$tanggal}T08:00:00+07:00",
        ]], $header)->assertSuccessful();
        $settlementId = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => $ref, 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => $gross, 'komisi' => $gross * 0.05, 'net' => $gross * 0.95,
            'settled_at' => "{$tanggal}T17:00:00+07:00", 'km_donation_ids' => [$id],
        ]], $header)->assertStatus(201)->json('settlement_id');

        return KmSettlement::findOrFail($settlementId);
    }

    private function buatRun(string $bulan = '2026-07'): int
    {
        return (int) $this->postJson('/api/reconciliation', [
            'bank_account_id' => $this->bca->id, 'period_month' => $bulan,
        ])->assertStatus(201)->json('id');
    }

    private function contoh(int $run, string $jenis): string
    {
        return $this->get("/api/reconciliation/{$run}/contoh-koran?jenis={$jenis}")->assertOk()->streamedContent();
    }

    private function unggah(int $run, string $isi): TestResponse
    {
        return $this->post("/api/reconciliation/{$run}/import", [
            'file' => UploadedFile::fake()->createWithContent('contoh.csv', $isi),
        ], ['Accept' => 'application/json']);
    }

    private function detail(int $run): TestResponse
    {
        return $this->getJson("/api/reconciliation/{$run}")->assertOk();
    }

    /** Approve semua saran, lalu bukukan sisa mutasi bank lewat + Jurnal. */
    private function cocokkanSemua(int $run): void
    {
        $detail = $this->detail($run);
        $pairs = array_map(fn ($m) => [
            'line_id' => $m['line']['id'], 'matched_type' => $m['system']['type'], 'matched_id' => $m['system']['id'],
        ], $detail->json('preview.matched'));
        foreach ($detail->json('preview.only_koran') as $line) {
            $this->postJson("/api/reconciliation/{$run}/lines/{$line['id']}/penyesuaian", [
                'vihara_id' => $this->bca->viharas()->value('viharas.id'),
                'account_code' => (float) $line['credit'] > 0 ? '6200' : '4210',
            ])->assertOk();
            $pairs[] = ['line_id' => $line['id']];
        }
        $this->postJson("/api/reconciliation/{$run}/approve", ['pairs' => $pairs])->assertOk();
    }

    public function test_semua_cocok_diunggah_lalu_selesai_tanpa_selisih(): void
    {
        $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $this->transferKm('GRP-26070002', 250000, '2026-07-12');
        $run = $this->buatRun();

        $this->unggah($run, $this->contoh($run, 'cocok'))->assertOk()
            ->assertJsonPath('imported', 4)->assertJsonPath('peringatan', null);

        $detail = $this->detail($run);
        $this->assertSame(['GRP-26070001', 'GRP-26070002'], collect($detail->json('preview.matched'))->pluck('system.ref')->sort()->values()->all());
        $this->assertSame([], $detail->json('preview.only_system'));
        // Sisanya mutasi bank yang memang bukan dari KM: biaya admin & bunga.
        $this->assertCount(2, $detail->json('preview.only_koran'));

        $this->cocokkanSemua($run);
        $this->assertSame(0, KmSettlement::where('status', '!=', 'settled')->count());
        $this->postJson("/api/reconciliation/{$run}/complete")->assertOk()->assertJsonPath('status', 'completed');
    }

    public function test_tidak_cocok_memuat_tiga_masalah_dan_uang_tak_dikenal(): void
    {
        $beda = $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $tanpaKode = $this->transferKm('GRP-26070002', 250000, '2026-07-12');
        $tidakAda = $this->transferKm('GRP-26070003', 100000, '2026-07-14');
        $benar = $this->transferKm('GRP-26070004', 80000, '2026-07-15');
        $run = $this->buatRun();

        $this->unggah($run, $this->contoh($run, 'tidak_cocok'))->assertOk()->assertJsonPath('peringatan', null);

        $detail = $this->detail($run);
        $this->assertSame([$benar->id], array_column(array_column($detail->json('preview.matched'), 'system'), 'id'));
        $this->assertEqualsCanonicalizing([$beda->id, $tanpaKode->id, $tidakAda->id], array_column($detail->json('preview.only_system'), 'id'));

        $koran = collect($detail->json('preview.only_koran'));
        $barisBeda = $koran->first(fn ($l) => str_contains($l['description'], 'GRP-26070001'));
        $this->assertLessThan(475000, (float) $barisBeda['debit']);
        $this->assertFalse($koran->contains(fn ($l) => preg_match('/GRP-2607000[23]/', $l['description']) === 1));

        // Transfer tanpa kode tetap bisa dipasangkan sendiri lewat Saran.
        $barisTanpaKode = $koran->first(fn ($l) => (float) $l['debit'] === 237500.0);
        $saran = $this->getJson("/api/reconciliation/{$run}/suggestions?line_id={$barisTanpaKode['id']}")->assertOk()->json();
        $this->assertStringContainsString('GRP-26070002', json_encode($saran));
        // Beda nominal, tanpa kode, uang tak dikenal, biaya admin, bunga.
        $this->assertCount(5, $koran);
    }

    public function test_dipakai_berulang_saldonya_bersambung(): void
    {
        $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $run = $this->buatRun();
        $this->unggah($run, $this->contoh($run, 'cocok'))->assertOk();
        $this->cocokkanSemua($run);

        $this->transferKm('GRP-26070002', 250000, '2026-07-20');
        $this->unggah($run, $this->contoh($run, 'cocok'))->assertOk()
            ->assertJsonPath('imported', 1)->assertJsonPath('skipped_duplicates', 3)->assertJsonPath('peringatan', null);
        $this->cocokkanSemua($run);

        $this->postJson("/api/reconciliation/{$run}/complete")->assertOk();
    }

    public function test_baris_salah_dihapus_lalu_file_cocok_menutup_selisih(): void
    {
        $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $run = $this->buatRun();
        $this->unggah($run, $this->contoh($run, 'tidak_cocok'))->assertOk();
        foreach ($this->detail($run)->json('preview.only_koran') as $line) {
            $this->deleteJson("/api/reconciliation/{$run}/lines/{$line['id']}")->assertOk();
        }

        $this->unggah($run, $this->contoh($run, 'cocok'))->assertOk()->assertJsonPath('peringatan', null);
        $this->cocokkanSemua($run);
        $this->postJson("/api/reconciliation/{$run}/complete")->assertOk();
    }

    public function test_transfer_bulan_lalu_dan_transaksi_sendiri_ikut_di_file(): void
    {
        $this->transferKm('GRP-26060001', 300000, '2026-06-20');
        $this->penerimaanTransfer();
        $run = $this->buatRun();

        $this->unggah($run, $this->contoh($run, 'cocok'))->assertOk()->assertJsonPath('skipped_out_of_period', 0);
        $this->assertSame([], $this->detail($run)->json('preview.only_system'));
        $this->cocokkanSemua($run);
        $this->postJson("/api/reconciliation/{$run}/complete")->assertOk();
    }

    public function test_file_tidak_cocok_diunduh_dua_kali_tidak_menggandakan_mutasi(): void
    {
        $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $this->transferKm('GRP-26070002', 250000, '2026-07-12');
        $run = $this->buatRun();
        $this->unggah($run, $this->contoh($run, 'tidak_cocok'))->assertOk();
        $saldo = DB::table('reconciliation_runs')->where('id', $run)->value('bank_closing_balance');

        $this->unggah($run, $this->contoh($run, 'tidak_cocok'))->assertOk()
            ->assertJsonPath('imported', 0)->assertJsonPath('peringatan', null);
        $this->assertSame($saldo, DB::table('reconciliation_runs')->where('id', $run)->value('bank_closing_balance'));
    }

    public function test_dua_penerimaan_yang_sama_persis_tetap_dua_mutasi(): void
    {
        foreach ([1, 2] as $_) {
            $this->penerimaanTransfer();
        }
        $run = $this->buatRun();

        $this->unggah($run, $this->contoh($run, 'cocok'))->assertOk()
            ->assertJsonPath('imported', 4)->assertJsonPath('skipped_duplicates', 0);
        $this->assertSame([], $this->detail($run)->json('preview.only_system'));
    }

    private function penerimaanTransfer(): void
    {
        $id = (int) $this->postJson('/api/penerimaan', [
            'date' => '2026-07-08', 'method' => 'transfer', 'category' => 'dana_operasional',
            'name' => 'Dana Amisa Puja dan Puja dana', 'amount' => 90000,
            'vihara_id' => $this->bca->viharas()->value('viharas.id'), 'bank_account_id' => $this->bca->id,
        ])->assertStatus(201)->json('id');
        $this->postJson("/api/penerimaan/{$id}/post")->assertOk();
    }

    public function test_membuat_file_tidak_mengubah_data(): void
    {
        $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $run = $this->buatRun();
        $potret = fn () => [
            DB::table('bank_statement_lines')->count(), DB::table('journal_entries')->count(),
            DB::table('km_settlements')->pluck('status')->all(), (array) DB::table('reconciliation_runs')->find($run),
        ];
        $sebelum = $potret();

        $this->contoh($run, 'cocok');
        $this->contoh($run, 'tidak_cocok');

        $this->assertEquals($sebelum, $potret());
    }

    public function test_mode_mati_menolak_membuat_dan_menerima_file_contoh(): void
    {
        $this->transferKm('GRP-26070001', 500000, '2026-07-10');
        $run = $this->buatRun();
        $isi = $this->contoh($run, 'cocok');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('app.mode_latihan', true);

        config(['app.mode_latihan' => false]);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('app.mode_latihan', false);
        $this->getJson("/api/reconciliation/{$run}/contoh-koran?jenis=cocok")->assertForbidden();
        $this->unggah($run, $isi)->assertStatus(422);
        $this->assertSame(0, DB::table('bank_statement_lines')->count());
    }

    public function test_perlu_izin_unggah_dan_jenis_yang_dikenal(): void
    {
        $run = $this->buatRun();
        $this->getJson("/api/reconciliation/{$run}/contoh-koran?jenis=lain")->assertStatus(422);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/reconciliation/{$run}/contoh-koran?jenis=cocok")->assertForbidden();
    }
}
