<?php

namespace Tests\Feature;

use App\Models\KmSettlement;
use App\Models\User;
use App\Models\Vihara;
use App\Services\TransferKm;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Uang yang sudah ditransfer KalyanaMitta tetapi belum dicocokkan dengan
 * rekening koran harus terlihat (gross, potongan, neto) di Dana Umat dan di
 * semua laporan — tanpa mengubah jurnal maupun totalnya.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class TransferKmTerlihatTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    private int $lineId;

    private int $runId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.km.webhook_token' => self::TOKEN, 'services.km_api.recon_feedback_enabled' => false]);
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
    }

    private function donasi(int $id, float $nominal, string $paidAt = '2026-07-15T08:00:00+07:00'): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG',
            'category' => 'dana_operasional', 'name' => 'Puja Bakti', 'donor_name' => 'Umat',
            'amount' => $nominal, 'paid_at' => $paidAt,
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertSuccessful();
    }

    /** Donasi 1 & 2 ditransfer (750.000 − 10.000 = 740.000); donasi 3 (50.000) masih di KM. */
    private function siapkan(string $tanggalKoran = '2026-07-16'): void
    {
        $this->donasi(1, 500000);
        $this->donasi(2, 250000);
        $this->donasi(3, 50000);
        $id = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-1', 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => 750000, 'komisi' => 10000, 'net' => 740000,
            'settled_at' => '2026-07-15T17:00:00+07:00', 'km_donation_ids' => [1, 2],
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(201)->json('settlement_id');

        $this->sebagai('admin@vihara.test');
        $run = $this->postJson('/api/reconciliation', [
            'bank_account_id' => KmSettlement::findOrFail($id)->bank_account_id,
            'period_month' => substr($tanggalKoran, 0, 7),
        ])->assertStatus(201)->json();
        $this->runId = $run['id'] ?? $run['data']['id'];
        $this->postJson("/api/reconciliation/{$this->runId}/lines", [
            'date' => $tanggalKoran, 'description' => 'TRSF CR GRP-1 KALYANAMITTA',
            'direction' => 'masuk', 'amount' => 740000,
        ])->assertSuccessful();
        $this->lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $this->runId)->value('id');
    }

    private function approve(): void
    {
        $this->postJson("/api/reconciliation/{$this->runId}/approve", ['pairs' => [[
            'line_id' => $this->lineId, 'matched_type' => 'km_settlement',
            'matched_id' => KmSettlement::where('ref', 'GRP-1')->value('id'),
        ]]])->assertSuccessful();
    }

    private function sebagai(string $email): User
    {
        $u = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($u);

        return $u;
    }

    private function isak(int $bulan = 7): array
    {
        return $this->getJson("/api/laporan/isak35?mode=bulan&year=2026&month={$bulan}")->assertOk()->json();
    }

    private function barisArusKas(array $isak): array
    {
        return array_column($isak['arus_kas']['operasi']['rows'], 'amount', 'key');
    }

    public function test_arus_kas_transfer_km_masuk_baris_km(): void
    {
        $this->siapkan();
        $this->approve();

        $baris = $this->barisArusKas($this->isak());
        $this->assertSame('740000.00', $baris['penerimaan_km_settled']);
        $this->assertArrayNotHasKey('lainnya', $baris);

        // Batal approve: arus kasnya kembali nol di baris yang sama.
        $this->postJson("/api/reconciliation/{$this->runId}/batal-approve", [
            'line_id' => $this->lineId, 'alasan' => 'salah pasang',
        ])->assertSuccessful();
        $isak = $this->isak();
        $baris = $this->barisArusKas($isak);
        $this->assertSame('0.00', $baris['penerimaan_km_settled']);
        $this->assertArrayNotHasKey('lainnya', $baris);
        $this->assertTrue($isak['arus_kas']['check_kas_akhir_ok']);
    }

    public function test_piutang_dirinci_sebelum_dan_sesudah_approve(): void
    {
        $this->siapkan();

        $p = $this->isak()['posisi'];
        $this->assertSame('800000.00', $p['pg_clearing']);
        $this->assertSame([
            'di_km' => '50000.00', 'ditransfer' => '750000.00', 'komisi' => '10000.00',
            'neto' => '740000.00', 'lainnya' => '0.00',
        ], $p['pg_rincian']);

        $this->approve();
        $isak = $this->isak();
        $this->assertSame('50000.00', $isak['posisi']['pg_clearing']);
        $this->assertSame([
            'di_km' => '50000.00', 'ditransfer' => '0.00', 'komisi' => '0.00',
            'neto' => '0.00', 'lainnya' => '0.00',
        ], $isak['posisi']['pg_rincian']);
        $this->assertSame('800000.00', $isak['penghasilan']['pendapatan']['total']);
        $this->assertSame('790000.00', $isak['penghasilan']['kenaikan']['total']);
    }

    public function test_rincian_mengikuti_akhir_periode_laporan(): void
    {
        // KM transfer 15 Juli, di rekening koran baru 2 Agustus.
        $this->siapkan('2026-08-02');
        $this->approve();

        $juli = $this->isak(7)['posisi'];
        $this->assertSame('800000.00', $juli['pg_clearing']);
        $this->assertSame('750000.00', $juli['pg_rincian']['ditransfer']);
        $this->assertSame('740000.00', $juli['pg_rincian']['neto']);

        $agustus = $this->isak(8)['posisi'];
        $this->assertSame('50000.00', $agustus['pg_clearing']);
        $this->assertSame('0.00', $agustus['pg_rincian']['ditransfer']);

        $this->assertSame('0.00', $this->isak(6)['posisi']['pg_rincian']['di_km']);
    }

    public function test_jurnal_manual_di_1160_tampil_sebagai_lainnya(): void
    {
        $this->siapkan();
        $je = DB::table('journal_entries')->insertGetId([
            'entity_id' => Vihara::where('code', 'VVG')->value('entity_id'),
            'vihara_id' => Vihara::where('code', 'VVG')->value('id'),
            'entry_date' => '2026-07-20', 'reference_type' => 'manual', 'description' => 'Manual',
            'total_debit' => 25000, 'total_credit' => 25000, 'status' => 'posted', 'posted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([['1160', 25000, 0], ['4110', 0, 25000]] as [$akun, $d, $k]) {
            DB::table('journal_lines')->insert(['journal_entry_id' => $je, 'account_code' => $akun, 'debit' => $d, 'credit' => $k]);
        }

        $p = $this->isak()['posisi'];
        $this->assertSame('825000.00', $p['pg_clearing']);
        $this->assertSame('25000.00', $p['pg_rincian']['lainnya']);

        $pg = $this->getJson('/api/reconciliation/pg-clearing?mode=ytd&year=2026')->assertOk()->json();
        $this->assertSame('740000.00', $pg['rincian_1160']['neto']);
        $this->assertSame('25000.00', $pg['rincian_1160']['lainnya']);
    }

    public function test_piutang_km_uang_masuk_rekening_adalah_neto(): void
    {
        $this->siapkan();
        $url = '/api/reconciliation/pg-clearing?mode=bulan&year=2026&month=7';
        $this->assertSame('0.00', $this->getJson($url)->assertOk()->json('settled.neto'));

        $this->approve();
        $pg = $this->getJson($url)->assertOk()->json();
        $this->assertSame('740000.00', $pg['settled']['neto']);
        $this->assertSame('0.00', $pg['rincian_1160']['neto']);
        // Rumus di halaman: Gross − Komisi − Masuk rekening = Saldo 1160.
        $this->assertEquals(
            (float) $pg['saldo_1160'],
            (float) $pg['gross']['total'] - (float) $pg['komisi']['total'] - (float) $pg['settled']['neto'],
        );
    }

    public function test_konsolidasi_merinci_per_organisasi_dan_total(): void
    {
        $this->siapkan();

        $k = $this->getJson('/api/laporan/konsolidasi?mode=bulan&year=2026&month=7')->assertOk()->json();
        $vvg = collect($k['per_vihara'])->firstWhere('vihara.code', 'VVG');
        $lain = collect($k['per_vihara'])->firstWhere('vihara.code', 'VBM');
        $this->assertSame('740000.00', $vvg['posisi']['pg_rincian']['neto']);
        $this->assertSame('0.00', $lain['posisi']['pg_rincian']['ditransfer']);
        $this->assertSame('750000.00', $k['konsolidasi']['posisi']['pg_rincian']['ditransfer']);
        $this->assertSame('740000.00', $k['konsolidasi']['posisi']['pg_rincian']['neto']);
    }

    public function test_daftar_transfer_untuk_admin_organisasi(): void
    {
        $this->siapkan();

        // Admin Organisasi tidak punya akses Rekonsiliasi, tapi harus bisa melihat netonya.
        $u = $this->sebagai('bendahara@vvg.test');
        $u->syncRoles(['admin_vihara']);
        $this->assertFalse($u->fresh()->can('reconcile.view'));

        $r = $this->getJson('/api/km-transfers?dari=2026-07-01&sampai=2026-07-31')->assertOk()->json();
        $this->assertSame('2026-07-31', $r['per']);
        $this->assertSame('50000.00', $r['ringkasan']['di_km']);
        $this->assertSame('750000.00', $r['ringkasan']['ditransfer']);
        $this->assertSame('10000.00', $r['ringkasan']['komisi']);
        $this->assertSame('740000.00', $r['ringkasan']['neto']);
        $this->assertCount(1, $r['data']);
        $this->assertSame('GRP-1', $r['data'][0]['ref']);
        $this->assertSame('2026-07-15', $r['data'][0]['tanggal']);
        $this->assertSame(2, $r['data'][0]['jumlah_donasi']);
        $this->assertSame('740000.00', $r['data'][0]['neto']);
        $this->assertSame('menunggu_rekon', $r['data'][0]['status']);
        $this->assertNull($r['data'][0]['tanggal_koran']);

        $this->sebagai('admin@vihara.test');
        $this->approve();
        $r = $this->getJson('/api/km-transfers?dari=2026-07-01&sampai=2026-07-31')->assertOk()->json();
        $this->assertSame('0.00', $r['ringkasan']['neto']);
        $this->assertSame('settled', $r['data'][0]['status']);
        $this->assertSame('2026-07-16', $r['data'][0]['tanggal_koran']);
    }

    public function test_kartu_status_donasi_memuat_neto_transfer(): void
    {
        $this->siapkan();
        $kartu = fn (string $f = '') => $this->getJson("/api/km-programs?mode=ytd&year=2026{$f}")->assertOk()->json('by_status');

        $k = $kartu();
        $this->assertEquals(['count' => 2, 'amount' => 750000, 'komisi' => 10000, 'neto' => 740000], $k['ditransfer']);
        // Belum ditransfer dan KM tidak mengirim potongannya.
        $this->assertNull($k['paid']['neto']);
        $this->assertNull($k['settled']['neto']);

        // Hanya satu dari dua donasi transfer itu yang tampil → neto tidak bisa dipastikan.
        $k = $kartu('&cari=KM-DON-1');
        $this->assertEquals(500000, $k['ditransfer']['amount']);
        $this->assertNull($k['ditransfer']['neto']);

        $this->approve();
        $k = $kartu();
        $this->assertEquals(['count' => 2, 'amount' => 750000, 'komisi' => 10000, 'neto' => 740000], $k['settled']);
        $this->assertNull($k['ditransfer']['neto']);
    }

    public function test_transfer_lama_yang_belum_cocok_tetap_muncul(): void
    {
        $this->siapkan();

        $agustus = $this->getJson('/api/km-transfers?dari=2026-08-01&sampai=2026-08-31')->assertOk()->json();
        $this->assertCount(1, $agustus['data']);
        $juni = $this->getJson('/api/km-transfers?dari=2026-06-01&sampai=2026-06-30')->assertOk()->json();
        $this->assertCount(0, $juni['data']);

        $this->approve();
        $agustus = $this->getJson('/api/km-transfers?dari=2026-08-01&sampai=2026-08-31')->assertOk()->json();
        $this->assertCount(0, $agustus['data']);
    }

    public function test_organisasi_lain_tidak_melihat_transfer(): void
    {
        $this->siapkan();
        $vvg = Vihara::where('code', 'VVG')->value('id');

        $this->sebagai('bendahara@vbm.test');
        $r = $this->getJson('/api/km-transfers?dari=2026-07-01&sampai=2026-07-31')->assertOk()->json();
        $this->assertSame([], $r['data']);
        $this->assertSame('0.00', $r['ringkasan']['ditransfer']);
        $this->assertSame('0.00', $r['ringkasan']['di_km']);
        $this->getJson("/api/km-transfers?dari=2026-07-01&sampai=2026-07-31&vihara_id={$vvg}")->assertForbidden();
    }

    public function test_rincian_donasi_satu_transfer(): void
    {
        $this->siapkan();
        $transfer = $this->getJson('/api/km-transfers?dari=2026-07-01&sampai=2026-07-31')->assertOk()->json('data.0');
        $s = KmSettlement::where('ref', 'GRP-1')->firstOrFail();
        $this->assertSame($s->bank_account_id, $transfer['bank_account_id']);

        // Donasi 3 masih di KM: tidak boleh ikut.
        $isi = $this->getJson("/api/km-transfers/{$s->id}/donations")->assertOk()->json('data');
        $this->assertSame(['KM-DON-1', 'KM-DON-2'], array_column($isi, 'ref'));
        $this->assertSame(['500000.00', '250000.00'], array_column($isi, 'jumlah'));
        $this->assertSame('2026-07-15', $isi[0]['tanggal']);
        $this->assertSame('Puja Bakti', $isi[0]['program']);
        $this->assertSame($transfer['gross'], TransferKm::fmt(array_sum(array_column($isi, 'jumlah'))));

        // Tetap sama setelah di-Approve.
        $this->approve();
        $this->assertSame($isi, $this->getJson("/api/km-transfers/{$s->id}/donations")->json('data'));
    }

    public function test_rincian_transfer_organisasi_lain_ditolak(): void
    {
        $this->siapkan();
        $id = KmSettlement::where('ref', 'GRP-1')->value('id');

        $this->sebagai('bendahara@vvg.test');
        $this->getJson("/api/km-transfers/{$id}/donations")->assertOk()->assertJsonCount(2, 'data');

        $this->sebagai('bendahara@vbm.test');
        $this->getJson("/api/km-transfers/{$id}/donations")->assertForbidden();
    }

    public function test_membuat_rekonsiliasi_yang_sudah_ada_menyebut_statusnya(): void
    {
        $this->siapkan();
        $this->postJson('/api/reconciliation', [
            'bank_account_id' => KmSettlement::where('ref', 'GRP-1')->value('bank_account_id'),
            'period_month' => '2026-07',
        ])->assertStatus(422)->assertJson(['run_id' => $this->runId, 'run_status' => 'in_progress']);
    }
}
