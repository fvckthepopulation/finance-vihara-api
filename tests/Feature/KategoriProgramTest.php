<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\KmDonation;
use App\Models\Pembayaran;
use App\Models\Penerimaan;
use App\Models\User;
use App\Models\Vihara;
use App\Services\PelepasanPembatasanService;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Kategori dana per program KM: berlaku untuk donasi berikutnya, dan bisa
 * memindahkan donasi yang sudah masuk dengan jurnal koreksi.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class KategoriProgramTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.km.webhook_token' => self::TOKEN, 'services.km_api.recon_feedback_enabled' => false]);
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
        $this->travelTo('2026-08-20 10:00:00');
    }

    private function sebagai(string $email = 'admin@vihara.test'): User
    {
        $u = User::where('email', $email)->firstOrFail();
        Sanctum::actingAs($u);

        return $u;
    }

    private function vihara(string $kode = 'VVG'): Vihara
    {
        return Vihara::where('code', $kode)->firstOrFail();
    }

    private function donasi(int $id, float $nominal = 100000, array $lain = []): KmDonation
    {
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => $lain + [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG',
            'category' => 'dana_operasional', 'name' => 'Puja Bakti', 'donor_name' => 'Umat Satu',
            'amount' => $nominal, 'paid_at' => '2026-07-15T08:00:00+07:00',
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(201);

        return KmDonation::where('km_donation_id', $id)->firstOrFail();
    }

    private function atur(KmDonation $d, ?string $kategori, bool $pindahkan = false, string $vihara = 'VVG'): TestResponse
    {
        return $this->putJson("/api/km-programs/{$d->program_group_id}/kategori", [
            'vihara_id' => $this->vihara($vihara)->id, 'kategori' => $kategori, 'pindahkan' => $pindahkan,
        ]);
    }

    /** Saldo kredit akun dari seluruh jurnal. */
    private function saldo(string $akun): float
    {
        return (float) DB::table('journal_lines')->where('account_code', $akun)->sum(DB::raw('credit - debit'));
    }

    private function tutup(int $bulan): void
    {
        AccountingPeriod::updateOrCreate(
            ['entity_id' => $this->vihara()->entity_id, 'year' => 2026, 'month' => $bulan], ['status' => 'closed'],
        );
    }

    public function test_donasi_berikutnya_memakai_kategori_yang_diatur(): void
    {
        $lama = $this->donasi(1);
        $this->sebagai();
        $this->atur($lama, 'dana_perayaan')->assertOk()->assertJson(['dipindahkan' => 0]);

        $baru = $this->donasi(2, 50000, ['name' => 'Puja Bakti Minggu 6']);
        $this->assertSame('dana_perayaan', $baru->category);
        $this->assertSame('dana_operasional', $baru->kategori_km, 'Kategori asli dari KM tetap tersimpan.');
        $this->assertSame('dana_perayaan', $baru->penerimaan->category);
        $this->assertSame('4120', $baru->penerimaan->credit_account_code);
        $this->assertEquals(50000, $this->saldo('4120'));

        // Tanpa memilih pindahkan, donasi lama tidak disentuh.
        $this->assertSame('dana_operasional', $lama->fresh()->category);
        $this->assertEquals(100000, $this->saldo('4110'));
    }

    public function test_pengaturan_hanya_berlaku_di_organisasi_dan_program_itu(): void
    {
        $a = $this->donasi(1);
        $this->sebagai();
        $this->atur($a, 'dana_perayaan')->assertOk();

        $this->assertSame('dana_operasional', $this->donasi(2, 1000, ['vihara_code' => 'VBM'])->category);
        $this->assertSame('dana_operasional', $this->donasi(3, 1000, ['name' => 'Kupon Tipitaka'])->category);
        $this->assertSame('dana_operasional', $this->donasi(4, 1000, ['name' => ''])->category);
    }

    public function test_donasi_lama_dipindahkan_dengan_jurnal_koreksi_di_tanggal_donasinya(): void
    {
        $d = $this->donasi(1);
        $lain = $this->donasi(2, 70000, ['vihara_code' => 'VBM']);
        $user = $this->sebagai();
        $this->atur($d, 'dana_perayaan', true)->assertOk()
            ->assertJson(['dipindahkan' => 1, 'total' => 100000, 'jurnal' => 1, 'terkunci' => 0]);

        $d->refresh();
        $this->assertSame('dana_perayaan', $d->category);
        $this->assertSame('dana_perayaan', $d->penerimaan->category);
        $this->assertSame('4120', $d->penerimaan->credit_account_code);
        $je = JournalEntry::with('lines')->where('reference_type', 'penerimaan_kategori')->sole();
        $this->assertSame($d->penerimaan_id, (int) $je->reference_id);
        $this->assertStringStartsWith('2026-07-15', (string) $je->entry_date);
        $this->assertSame($user->id, (int) $je->posted_by_user_id);
        $this->assertEquals(100000, $je->lines->firstWhere('account_code', '4110')->debit);
        $this->assertEquals(100000, $je->lines->firstWhere('account_code', '4120')->credit);
        // Piutang tidak bergerak; donasi organisasi lain tidak ikut.
        $this->assertEquals(-170000, $this->saldo('1160'));
        $this->assertEquals(70000, $this->saldo('4110'));
        $this->assertSame('dana_operasional', $lain->fresh()->category);

        // Mengulang pilihan yang sama tidak membuat jurnal kedua.
        $this->atur($d, 'dana_perayaan', true)->assertOk()->assertJson(['dipindahkan' => 0, 'jurnal' => 0]);
        $this->assertSame(1, JournalEntry::where('reference_type', 'penerimaan_kategori')->count());
    }

    public function test_pembatasan_sama_tidak_perlu_jurnal(): void
    {
        $d = $this->donasi(1);
        $this->sebagai();
        $this->atur($d, 'dana_paramita', true)->assertOk()->assertJson(['dipindahkan' => 1, 'jurnal' => 0]);
        $this->assertSame('dana_paramita', $d->fresh()->penerimaan->category);
        $this->assertSame(0, JournalEntry::where('reference_type', 'penerimaan_kategori')->count());
    }

    public function test_kembali_mengikuti_kategori_dari_km(): void
    {
        $d = $this->donasi(1);
        $this->sebagai();
        $this->atur($d, 'dana_bhikkhu', true)->assertOk();
        $this->atur($d, null, true)->assertOk()->assertJson(['dipindahkan' => 1, 'jurnal' => 1]);

        $this->assertSame('dana_operasional', $d->fresh()->category);
        $this->assertEquals(100000, $this->saldo('4110'));
        $this->assertEquals(0, $this->saldo('4120'));
        $this->assertSame('dana_operasional', $this->donasi(2)->category);
    }

    public function test_donasi_di_periode_tutup_buku_tidak_dipindahkan(): void
    {
        $juli = $this->donasi(1);
        $agustus = $this->donasi(2, 40000, ['paid_at' => '2026-08-02T08:00:00+07:00']);
        $this->tutup(7);
        $this->sebagai();
        $this->atur($juli, 'dana_perayaan', true)->assertOk()
            ->assertJson(['dipindahkan' => 1, 'total' => 40000, 'terkunci' => 1]);

        $this->assertSame('dana_operasional', $juli->fresh()->category);
        $this->assertSame('dana_perayaan', $agustus->fresh()->category);
    }

    public function test_dana_terikat_yang_sudah_dipakai_tidak_bisa_dipindahkan(): void
    {
        $d = $this->donasi(1, 100000, ['category' => 'dana_bhikkhu']);
        $user = $this->sebagai();
        $v = $this->vihara();
        $bayar = Pembayaran::create([
            'code' => 'PAY-UJI', 'date' => '2026-07-20', 'method' => 'transfer', 'source_account_code' => '1120',
            'category' => 'biaya_bhikkhu', 'entity_id' => $v->entity_id, 'vihara_id' => $v->id, 'payee_name' => 'Uji',
            'debit_account_code' => '5100', 'amount' => 60000, 'status' => 'posted', 'created_by_user_id' => $user->id,
        ]);
        PelepasanPembatasanService::untukPembayaran($bayar, $user);

        $this->atur($d, 'dana_operasional', true)->assertStatus(422)->assertJsonValidationErrors('pindahkan');
        $this->assertSame('dana_bhikkhu', $d->fresh()->category);
        $this->assertSame('dana_bhikkhu', $this->donasi(2, 1000, ['category' => 'dana_bhikkhu'])->category, 'Pengaturannya juga batal tersimpan.');

        // Untuk donasi berikutnya saja tetap boleh.
        $this->atur($d, 'dana_operasional')->assertOk();
    }

    public function test_dashboard_dana_umat_dan_laporan_tetap_cocok(): void
    {
        $d = $this->donasi(1);
        $this->donasi(2, 30000, ['name' => 'Kupon Tipitaka']);
        $this->sebagai();
        $q = 'mode=bulan&year=2026&month=7';
        $sebelum = $this->getJson("/api/dashboard?{$q}")->json('penerimaan');
        $this->atur($d, 'dana_perayaan', true)->assertOk();

        $sesudah = $this->getJson("/api/dashboard?{$q}")->assertOk()->json('penerimaan');
        $this->assertEquals($sebelum['total'], $sesudah['total']);
        $this->assertSame($sebelum['count'], $sesudah['count'], 'Koreksi bukan penerimaan baru.');
        $kategori = collect($sesudah['by_category'])->keyBy('category');
        $this->assertEquals(100000, $kategori['dana_perayaan']['total']);
        $this->assertSame(1, $kategori['dana_perayaan']['count']);
        $this->assertEquals(30000, $kategori['dana_operasional']['total']);

        $umat = collect($this->getJson("/api/dana-umat?{$q}")->assertOk()->json('categories'))->keyBy('category');
        $this->assertEquals(100000, $umat['dana_perayaan']['total']);
        $this->assertEquals(100000, $this->saldo('4120'));
        $program = collect($this->getJson("/api/km-programs?{$q}")->json('data'))->firstWhere('name', 'Puja Bakti');
        $this->assertSame(['dana_perayaan'], $program['categories']);
    }

    public function test_hak_akses(): void
    {
        $d = $this->donasi(1);
        $this->donasi(2, 1000, ['vihara_code' => 'VBM']);
        foreach (['bendahara@vvg.test', 'viewer@vvg.test', 'approver@vvg.test'] as $email) {
            $this->sebagai($email);
            $this->atur($d, 'dana_perayaan')->assertStatus(403);
        }

        // Boleh mengatur, tetapi hanya organisasi yang bisa diaksesnya.
        $admin = User::where('email', 'admin.vihara@vvg.test')->firstOrFail();
        $admin->givePermissionTo('journal.create');
        $this->sebagai('admin.vihara@vvg.test');
        $this->atur($d, 'dana_perayaan', false, 'VBM')->assertStatus(403);
        $this->atur($d, 'dana_perayaan')->assertOk();
        $org = $this->getJson("/api/km-programs/{$d->program_group_id}/kategori")->assertOk()->json('organisasi');
        $this->assertSame(['VVG'], array_column($org, 'code'));

        $this->atur($d, 'donasi_belum_teridentifikasi')->assertStatus(422);
    }

    public function test_rincian_untuk_layar_dan_riwayatnya(): void
    {
        $d = $this->donasi(1);
        $this->donasi(2, 40000, ['paid_at' => '2026-08-02T08:00:00+07:00']);
        $this->tutup(7);
        $user = $this->sebagai();
        $url = "/api/km-programs/{$d->program_group_id}/kategori";

        $org = $this->getJson($url)->assertOk()->json('organisasi.0');
        $this->assertNull($org['kategori']);
        $this->assertEquals([[
            'category' => 'dana_operasional', 'kategori_km' => 'dana_operasional',
            'count' => 2, 'total' => 140000, 'terkunci' => 1, 'total_terkunci' => 100000,
        ]], $org['donasi']);

        $this->atur($d, 'dana_perayaan', true)->assertOk();
        $this->atur($d, 'dana_bhikkhu')->assertOk();
        $r = $this->getJson($url)->assertOk()->json();
        $this->assertSame('dana_bhikkhu', $r['organisasi'][0]['kategori']);
        $this->assertSame(['dana_bhikkhu', 'dana_perayaan'], array_column($r['riwayat'], 'kategori'));
        $this->assertSame([0, 1], array_column($r['riwayat'], 'dipindahkan'));
        $this->assertSame($user->name, $r['riwayat'][0]['oleh']);
    }

    public function test_pengaturan_ikut_saat_program_digabung(): void
    {
        $singkat = $this->donasi(1, 1000, ['name' => 'PB Minggu 6']);
        $pb = $this->donasi(2);
        $this->sebagai();
        $this->atur($singkat, 'dana_perayaan')->assertOk();
        $this->postJson("/api/km-programs/{$singkat->program_group_id}/merge", ['into_id' => $pb->program_group_id])->assertOk();
        $this->assertSame('dana_perayaan', $this->donasi(3)->category);

        // Tujuan yang sudah punya pengaturan sendiri tidak ditimpa.
        $lain = $this->donasi(4, 1000, ['name' => 'Kebaktian Sore']);
        $this->atur($lain, 'dana_paramita')->assertOk();
        $this->postJson("/api/km-programs/{$lain->program_group_id}/merge", ['into_id' => $pb->program_group_id])->assertOk();
        $this->assertSame('dana_perayaan', $this->donasi(5)->category);
    }

    public function test_donasi_sudah_ditransfer_tetap_bisa_dipindahkan(): void
    {
        $d = $this->donasi(1);
        $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-1', 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => 100000, 'komisi' => 5000, 'net' => 95000,
            'settled_at' => '2026-07-15T17:00:00+07:00', 'km_donation_ids' => [1],
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(201);
        $this->sebagai();
        $this->atur($d, 'dana_perayaan', true)->assertOk()->assertJson(['dipindahkan' => 1]);
        $this->assertSame('ditransfer', $d->fresh()->status);
        $this->assertSame(1, Penerimaan::count());
    }
}
