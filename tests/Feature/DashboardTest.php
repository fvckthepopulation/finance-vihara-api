<?php

namespace Tests\Feature;

use App\Models\KmSettlement;
use App\Models\User;
use App\Models\Vihara;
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
 * Dashboard: tab Ringkasan harus sama dengan Laporan Keuangan (buku besar),
 * tab Donasi harus sama dengan Penerimaan Dana Umat.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    private const JULI = 'mode=bulan&year=2026&month=7';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.km.webhook_token' => self::TOKEN, 'services.km_api.recon_feedback_enabled' => false]);
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
        $this->travelTo('2026-07-20 10:00:00');
    }

    private function sebagai(string $email): User
    {
        $u = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($u);

        return $u;
    }

    private function vihara(string $kode = 'VVG'): Vihara
    {
        return Vihara::where('code', $kode)->firstOrFail();
    }

    private function donasiKm(int $id, float $nominal, array $lain = []): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => $lain + [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG',
            'category' => 'dana_operasional', 'name' => 'Puja Bakti', 'donor_name' => 'Umat Satu',
            'amount' => $nominal, 'paid_at' => '2026-07-15T08:00:00+07:00',
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertSuccessful();
    }

    private function transferKm(array $donasi, float $gross, float $komisi): int
    {
        return $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-1', 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => $gross, 'komisi' => $komisi, 'net' => $gross - $komisi,
            'settled_at' => '2026-07-15T17:00:00+07:00', 'km_donation_ids' => $donasi,
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(201)->json('settlement_id');
    }

    private function approveTransfer(int $id): void
    {
        $this->sebagai('admin@vihara.test');
        $run = $this->postJson('/api/reconciliation', [
            'bank_account_id' => KmSettlement::findOrFail($id)->bank_account_id, 'period_month' => '2026-07',
        ])->assertStatus(201)->json();
        $runId = $run['id'] ?? $run['data']['id'];
        $this->postJson("/api/reconciliation/{$runId}/lines", [
            'date' => '2026-07-16', 'description' => 'TRSF CR GRP-1 KALYANAMITTA',
            'direction' => 'masuk', 'amount' => (float) KmSettlement::findOrFail($id)->net,
        ])->assertSuccessful();
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [[
            'line_id' => DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id'),
            'matched_type' => 'km_settlement', 'matched_id' => $id,
        ]]])->assertSuccessful();
    }

    /** @param list<array{0: string, 1: float, 2: float}> $baris [akun, debit, kredit] */
    private function jurnal(string $ref, array $baris, string $tanggal = '2026-07-18', ?int $refId = null, array $lain = [], string $vihara = 'VVG'): int
    {
        $v = $this->vihara($vihara);
        $total = array_sum(array_column($baris, 1));
        $je = DB::table('journal_entries')->insertGetId($lain + [
            'entity_id' => $v->entity_id, 'vihara_id' => $v->id, 'entry_date' => $tanggal,
            'reference_type' => $ref, 'reference_id' => $refId, 'description' => 'Uji', 'status' => 'posted',
            'total_debit' => $total, 'total_credit' => $total, 'posted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($baris as [$akun, $d, $k]) {
            DB::table('journal_lines')->insert(['journal_entry_id' => $je, 'account_code' => $akun, 'debit' => $d, 'credit' => $k]);
        }

        return $je;
    }

    /** Penerimaan langsung (transfer/tunai), beserta jurnalnya bila posted. */
    private function penerimaan(string $kategori, float $nominal, array $lain = [], string $vihara = 'VVG'): int
    {
        static $no = 0;
        $v = $this->vihara($vihara);
        $baris = $lain + [
            'code' => 'RCV-UJI-'.(++$no), 'date' => '2026-07-17', 'method' => 'transfer', 'category' => $kategori,
            'destination_account_code' => '1130', 'entity_id' => $v->entity_id, 'vihara_id' => $v->id,
            'source_name' => 'Umat Dua', 'amount' => $nominal, 'status' => 'posted',
            'created_at' => now(), 'updated_at' => now(),
        ];
        $id = DB::table('penerimaan')->insertGetId($baris);
        if ($baris['status'] === 'posted') {
            $kredit = \App\Models\Penerimaan::creditCodeFor($kategori, $baris['method']);
            $this->jurnal('penerimaan', [['1130', $nominal, 0], [$kredit, 0, $nominal]], $baris['date'], $id, [], $vihara);
        }

        return $id;
    }

    private function dashboard(string $q = self::JULI): array
    {
        return $this->getJson("/api/dashboard?{$q}")->assertOk()->json();
    }

    private function donasi(string $q = self::JULI): array
    {
        return $this->getJson("/api/dashboard/donasi?{$q}")->assertOk()->json();
    }

    // ---------- Ringkasan ----------

    /** Isi yang memuat semua sumber: donasi KM + komisi, langsung, kas kecil, jurnal rekonsiliasi & manual, pembatalan. */
    private function isiLengkap(): void
    {
        $this->donasiKm(1, 500000);
        $this->donasiKm(2, 50000);
        $this->approveTransfer($this->transferKm([1], 500000, 10000));
        $this->penerimaan('dana_bhikkhu', 200000);
        $this->jurnal('petty_cash', [['6100', 30000, 0], ['1110', 0, 30000]]);
        $this->jurnal('penyesuaian_rekon', [['6200', 6500, 0], ['1130', 0, 6500]]);
        $this->jurnal('penyesuaian_rekon', [['1130', 1200, 0], ['4210', 0, 1200]]);
        $this->jurnal('manual', [['5100', 75000, 0], ['1120', 0, 75000]]);
        // Dibatalkan: asli + pembalik saling meniadakan.
        $this->jurnal('pembayaran', [['5200', 40000, 0], ['1120', 0, 40000]], refId: 999);
        $this->jurnal('pembayaran_void', [['1120', 40000, 0], ['5200', 0, 40000]], refId: 999);
        // Belum terposting & saldo awal: bukan penerimaan/pengeluaran.
        $this->jurnal('manual', [['6100', 9999, 0], ['1120', 0, 9999]], lain: ['posted_at' => null, 'status' => 'draft']);
        $this->jurnal('manual', [['1120', 1000000, 0], ['3100', 0, 1000000]], lain: ['saldo_awal' => true]);
    }

    public function test_ringkasan_sama_dengan_laporan_keuangan(): void
    {
        $this->isiLengkap();

        foreach (['mode=ytd&year=2026', self::JULI, 'mode=bulan&year=2026&month=6'] as $q) {
            $d = $this->dashboard($q);
            $l = $this->getJson("/api/laporan/isak35?{$q}")->assertOk()->json('penghasilan');
            $this->assertEquals((float) $l['pendapatan']['total'], $d['penerimaan']['total'], $q);
            $this->assertEquals((float) $l['beban']['total'], $d['pengeluaran']['total'], $q);
        }

        $d = $this->dashboard();
        $this->assertEquals(751200, $d['penerimaan']['total']);
        $this->assertEquals(121500, $d['pengeluaran']['total']); // 10.000 + 30.000 + 6.500 + 75.000
        $this->assertEquals(629700, $d['selisih']);
    }

    public function test_rincian_ringkasan_berjumlah_sama_dengan_totalnya(): void
    {
        $this->isiLengkap();
        $d = $this->dashboard();

        $kategori = array_column($d['penerimaan']['by_category'], 'total', 'label');
        $this->assertEquals([
            'Dana Operasional' => 550000, 'Dana Bhikkhu' => 200000, 'Lainnya (jurnal & rekonsiliasi)' => 1200,
        ], $kategori);

        $asal = array_map(fn ($c) => $c['total'], $d['penerimaan']['by_channel']);
        $this->assertEquals(['platform' => 550000, 'transfer' => 201200, 'tunai' => 0, 'lainnya' => 0], $asal);

        // Komisi KM dan biaya bank tampil sebagai baris sendiri; yang nol tidak tampil.
        $keluar = array_column($d['pengeluaran']['by_dana'], 'total', 'dana');
        $this->assertEquals([
            'Beban Kegiatan Bhikkhu / Sangha' => 75000, 'Kas Kecil' => 30000,
            'Komisi KalyanaMitta' => 10000, 'Beban Bank' => 6500,
        ], $keluar);
        $this->assertEquals($d['pengeluaran']['total'], array_sum($keluar));
    }

    public function test_komisi_km_disebut_terpisah_dari_total_pengeluaran(): void
    {
        // Tanpa komisi.
        $this->jurnal('manual', [['5100', 75000, 0], ['1120', 0, 75000]]);
        $this->sebagai('admin@vihara.test');
        $this->assertEquals(0, $this->dashboard()['pengeluaran']['komisi_km']);

        // Campuran: komisi 10.000 dari donasi yang sudah dicocokkan.
        $this->donasiKm(1, 500000);
        $id = $this->transferKm([1], 500000, 10000);
        $this->assertEquals(0, $this->dashboard()['pengeluaran']['komisi_km']); // belum dicocokkan
        $this->approveTransfer($id);
        $keluar = $this->dashboard()['pengeluaran'];
        $this->assertEquals(10000, $keluar['komisi_km']);
        $this->assertEquals(85000, $keluar['total']);

        // Hanya komisi: sama dengan total. Kas kecil tidak pernah dihitung komisi.
        $this->jurnal('manual', [['1120', 75000, 0], ['5100', 0, 75000]]);
        $keluar = $this->dashboard()['pengeluaran'];
        $this->assertEquals($keluar['total'], $keluar['komisi_km']);
        $this->jurnal('petty_cash', [['7140', 2000, 0], ['1110', 0, 2000]]);
        $this->assertEquals(10000, $this->dashboard()['pengeluaran']['komisi_km']);

        // Bulan lain tidak ikut.
        $this->assertEquals(0, $this->dashboard('mode=bulan&year=2026&month=6')['pengeluaran']['komisi_km']);
    }

    public function test_tren_memuat_dua_belas_bulan(): void
    {
        $this->isiLengkap();
        $this->penerimaan('dana_operasional', 80000, ['date' => '2026-03-10']);

        $tren = $this->dashboard()['tren'];
        $this->assertCount(12, $tren);
        $this->assertEquals(['bulan' => 3, 'masuk' => 80000, 'keluar' => 0], $tren[2]);
        $this->assertEquals(['bulan' => 7, 'masuk' => 751200, 'keluar' => 121500], $tren[6]);
        $this->assertEquals(['bulan' => 8, 'masuk' => 0, 'keluar' => 0], $tren[7]);
    }

    public function test_donasi_yang_baru_teridentifikasi_masuk_kategorinya(): void
    {
        $this->sebagai('admin@vihara.test');
        $id = $this->penerimaan('donasi_belum_teridentifikasi', 60000);
        $d = $this->dashboard();
        $this->assertEquals(0, $d['penerimaan']['total']);
        $this->assertEquals(['total' => 60000, 'count' => 1], $d['penerimaan']['suspense']);

        $this->postJson("/api/penerimaan/{$id}/reklasifikasi", ['category' => 'dana_perayaan', 'source_name' => 'Umat Dua'])->assertOk();
        $d = $this->dashboard();
        $this->assertEquals(['Dana Perayaan' => 60000], array_column($d['penerimaan']['by_category'], 'total', 'label'));
        $this->assertEquals(0, $d['penerimaan']['suspense']['total']);
    }

    public function test_saldo_kas_dan_bank_sama_dengan_posisi_keuangan(): void
    {
        $this->isiLengkap();
        $kas = $this->getJson('/api/laporan/isak35?'.self::JULI)->json('posisi.kas_setara.total');

        // Selalu per hari ini, tidak mengikuti periode; piutang KM (1160) tidak ikut.
        $d = $this->dashboard('mode=bulan&year=2026&month=2');
        $this->assertEquals((float) $kas, $d['saldo_kas']['total']);
        $this->assertSame('2026-07-20', $d['saldo_kas']['per']);
        $this->assertEquals(1579700, $d['saldo_kas']['total']); // draft jurnal tidak ikut, saldo awal ikut
    }

    public function test_perlu_dikerjakan(): void
    {
        $this->donasiKm(1, 500000);
        $this->donasiKm(2, 250000);
        $this->donasiKm(3, 50000);
        $this->transferKm([1, 2], 750000, 10000);
        $this->sebagai('admin@vihara.test');
        $this->penerimaan('dana_operasional', 1000, ['status' => 'submitted']);
        $this->penerimaan('dana_operasional', 1000, ['status' => 'draft']);

        // Keadaan hari ini, walau periode yang dibuka lain.
        $p = $this->dashboard('mode=bulan&year=2026&month=2')['perlu_dikerjakan'];
        $this->assertEquals(['jumlah' => 1, 'total' => 50000, 'donasi' => 50000, 'komisi' => null], $p['di_km']);
        $this->assertEquals(['jumlah' => 1, 'total' => 740000], $p['ditransfer']);
        $this->assertSame(1, $p['persetujuan']);
    }

    public function test_bagian_yang_tidak_diizinkan_tidak_dikirim(): void
    {
        $this->isiLengkap();
        $u = $this->sebagai('bendahara@vvg.test');
        $u->syncRoles([]);
        $u->syncPermissions([]);
        Sanctum::actingAs($u->fresh());

        $d = $this->dashboard();
        $this->assertNull($d['saldo_kas']);
        $this->assertSame(['di_km' => null, 'ditransfer' => null, 'persetujuan' => null], $d['perlu_dikerjakan']);
        $this->getJson('/api/dashboard/donasi?'.self::JULI)->assertForbidden();
    }

    public function test_organisasi_lain_tidak_terlihat(): void
    {
        $this->isiLengkap();
        $this->penerimaan('dana_operasional', 7000, vihara: 'VBM');
        $vvg = $this->vihara()->id;

        $this->sebagai('bendahara@vbm.test');
        $d = $this->dashboard();
        $this->assertEquals(7000, $d['penerimaan']['total']);
        $this->assertEquals(0, $d['pengeluaran']['total']);
        $this->assertEquals(7000, $d['tren'][6]['masuk']);
        $this->getJson('/api/dashboard?'.self::JULI."&vihara_id={$vvg}")->assertForbidden();

        $this->assertEquals(7000, $this->donasi()['total']);
        $this->getJson('/api/dashboard/donasi?'.self::JULI."&vihara_id={$vvg}")->assertForbidden();
    }

    // ---------- Donasi ----------

    public function test_donasi_sama_dengan_penerimaan_dana_umat(): void
    {
        $this->isiLengkap();
        $this->penerimaan('dana_operasional', 100000, ['method' => 'tunai', 'date' => '2026-07-19']);
        $this->penerimaan('donasi_belum_teridentifikasi', 60000);

        $d = $this->donasi();
        $umat = $this->getJson('/api/dana-umat?'.self::JULI)->assertOk()->json('categories');
        $this->assertEquals(array_sum(array_map('floatval', array_column($umat, 'total'))), $d['total']);
        $this->assertEquals(array_sum(array_column($umat, 'count')), $d['jumlah']);

        $this->assertEquals(850000, $d['total']);
        $this->assertSame(4, $d['jumlah']);
        $this->assertEquals(212500, $d['rata_rata']);
        $this->assertEquals(['total' => 60000, 'count' => 1], $d['suspense']);
        $this->assertEquals(['platform' => 550000, 'transfer' => 200000, 'tunai' => 100000], array_column($d['asal'], 'total', 'key'));
        $this->assertEquals(['Dana Operasional' => 650000, 'Dana Bhikkhu' => 200000], array_column($d['kategori'], 'total', 'label'));
    }

    public function test_donatur_dihitung_dari_telepon_lalu_nama(): void
    {
        $this->donasiKm(1, 1000, ['donor_name' => 'Ani', 'donor_phone' => '0812-3456-789']);
        $this->donasiKm(2, 1000, ['donor_name' => 'Ani Wijaya', 'donor_phone' => '+62 812 3456 789']);
        $this->donasiKm(3, 1000, ['donor_name' => 'Budi']);
        $this->donasiKm(4, 1000, ['donor_name' => ' budi ']);
        $this->donasiKm(5, 1000, ['donor_name' => 'Anonim']);
        $this->donasiKm(6, 1000, ['donor_name' => null]);

        $this->sebagai('admin@vihara.test');
        $d = $this->donasi();
        $this->assertSame(2, $d['donatur']);
        $this->assertSame(2, $d['tanpa_nama']);
    }

    public function test_posisi_uang_km_sama_dengan_kartu_dana_umat(): void
    {
        $this->donasiKm(1, 500000);
        $this->donasiKm(2, 250000);
        $this->donasiKm(3, 50000);
        $this->transferKm([1, 2], 750000, 10000);
        $this->sebagai('admin@vihara.test');

        $kartu = $this->getJson('/api/km-programs?'.self::JULI)->assertOk()->json('by_status');
        $posisi = $this->donasi()['posisi_km'];
        foreach (['paid', 'ditransfer', 'settled'] as $s) {
            $this->assertEquals(['jumlah' => $kartu[$s]['count'], 'total' => $kartu[$s]['amount']], $posisi[$s]);
        }
        $this->assertEquals(750000, $posisi['ditransfer']['total']);
    }

    public function test_program_terbesar_dan_donasi_terbaru(): void
    {
        // Nama yang benar-benar berbeda: angka & tanggal dibuang saat mengelompokkan program.
        $nama = ['Puja Bakti', 'Pabbajja', 'Catupaccaya', 'Kathina', 'Waisak', 'Asadha'];
        foreach (range(1, 6) as $i) {
            $this->donasiKm($i, $i * 1000, ['name' => $nama[$i - 1], 'paid_at' => "2026-07-0{$i}T08:00:00+07:00"]);
        }
        $this->sebagai('admin@vihara.test');
        $d = $this->donasi();

        $this->assertCount(5, $d['program']);
        $this->assertEquals([6000, 5000, 4000, 3000, 2000], array_column($d['program'], 'total'));
        $this->assertSame(6, $d['jumlah_program']);
        $this->assertSame(
            ['2026-07-06', '2026-07-05', '2026-07-04', '2026-07-03', '2026-07-02'],
            array_column($d['terbaru'], 'tanggal'),
        );
        $this->assertSame('Umat Satu', $d['terbaru'][0]['donatur']);
        $this->assertSame('platform', $d['terbaru'][0]['asal']);
        $this->assertArrayNotHasKey('telepon', $d['terbaru'][0]);
    }

    public function test_tren_donasi_per_bulan_atau_per_hari(): void
    {
        $this->donasiKm(1, 1000);
        $this->donasiKm(2, 500, ['paid_at' => '2026-02-28T23:30:00+07:00']);
        $this->sebagai('admin@vihara.test');

        $tahun = $this->donasi('mode=ytd&year=2026')['tren'];
        $this->assertCount(12, $tahun);
        $this->assertEquals(['ke' => 2, 'total' => 500, 'jumlah' => 1], $tahun[1]);

        $juli = $this->donasi()['tren'];
        $this->assertCount(31, $juli);
        $this->assertEquals(['ke' => 15, 'total' => 1000, 'jumlah' => 1], $juli[14]);
        $this->assertCount(28, $this->donasi('mode=bulan&year=2026&month=2')['tren']);
    }

    public function test_tanpa_donasi_semua_nol(): void
    {
        $this->sebagai('admin@vihara.test');
        $d = $this->donasi();
        $this->assertEquals([0, 0, 0, 0], [$d['total'], $d['jumlah'], $d['rata_rata'], $d['donatur']]);
        $this->assertSame([], $d['program']);
        $this->assertSame([], $d['terbaru']);
    }
}
