<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\KmDonation;
use App\Models\Pembayaran;
use App\Models\User;
use App\Models\Vihara;
use App\Services\PelepasanPembatasanService;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Biaya yang sudah tercatat saat donasinya dipindahkan ke kategori dana lain:
 * hasilnya sama seperti kalau kategorinya sudah benar sejak donasinya masuk.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class KategoriProgramBiayaTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    private User $admin;

    private Vihara $vihara;

    private int $nomor = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.km.webhook_token' => self::TOKEN, 'services.km_api.recon_feedback_enabled' => false]);
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
        $this->travelTo('2026-08-20 10:00:00');
        $this->admin = User::where('email', 'admin@vihara.test')->firstOrFail();
        $this->vihara = Vihara::where('code', 'VVG')->firstOrFail();
        Sanctum::actingAs($this->admin);
    }

    /** Donasi puja bakti dari KM. */
    private function donasi(float $nominal, string $tanggal, string $kategori = 'dana_operasional', string $nama = 'Puja Bakti'): KmDonation
    {
        $id = ++$this->nomor;
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG', 'category' => $kategori,
            'name' => $nama, 'donor_name' => 'Umat Satu', 'amount' => $nominal, 'paid_at' => "{$tanggal}T08:00:00+07:00",
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertStatus(201);
        Sanctum::actingAs($this->admin);

        return KmDonation::where('km_donation_id', $id)->firstOrFail();
    }

    /** Pengeluaran yang diposting seperti di PembayaranController::post(). */
    private function biaya(float $nominal, string $tanggal, string $kategori = 'biaya_perayaan'): Pembayaran
    {
        $akun = $kategori === 'biaya_perayaan' ? '5200' : '5100';
        $p = Pembayaran::create([
            'code' => 'PAY-'.++$this->nomor, 'date' => $tanggal, 'method' => 'transfer', 'source_account_code' => '1120',
            'category' => $kategori, 'entity_id' => $this->vihara->entity_id, 'vihara_id' => $this->vihara->id,
            'payee_name' => 'Uji', 'debit_account_code' => $akun, 'amount' => $nominal, 'status' => 'posted',
            'created_by_user_id' => $this->admin->id,
        ]);
        $j = JournalEntry::create([
            'entity_id' => $p->entity_id, 'vihara_id' => $p->vihara_id, 'entry_date' => $tanggal, 'reference_type' => 'pembayaran',
            'reference_id' => $p->id, 'description' => $p->code, 'total_debit' => $nominal, 'total_credit' => $nominal,
            'status' => 'posted', 'posted_at' => now(), 'posted_by_user_id' => $this->admin->id,
        ]);
        JournalLine::create(['journal_entry_id' => $j->id, 'account_code' => $akun, 'debit' => $nominal, 'credit' => 0]);
        JournalLine::create(['journal_entry_id' => $j->id, 'account_code' => '1120', 'debit' => 0, 'credit' => $nominal]);
        PelepasanPembatasanService::untukPembayaran($p, $this->admin);
        $p->update(['journal_entry_id' => $j->id]);

        return $p;
    }

    private function pindahkan(KmDonation $d, ?string $kategori): TestResponse
    {
        return $this->putJson("/api/km-programs/{$d->program_group_id}/kategori", [
            'vihara_id' => $this->vihara->id, 'kategori' => $kategori, 'pindahkan' => true,
        ]);
    }

    /** Pelepasan yang berlaku untuk satu pengeluaran. */
    private function dilepas(Pembayaran $p): float
    {
        return (float) JournalEntry::where('reference_type', PelepasanPembatasanService::REFERENSI)
            ->where('reference_id', $p->id)->where('status', 'posted')->sum('total_debit');
    }

    private function sisa(string $dana = 'dana_perayaan'): float
    {
        return PelepasanPembatasanService::saldoTerikat($dana, $this->vihara->id);
    }

    /** Bagian Laporan Keuangan yang bergantung pada pembatasan dana. */
    private function laporan(): array
    {
        $r = $this->getJson("/api/laporan/isak35?mode=ytd&year=2026&vihara_id={$this->vihara->id}")->assertOk()->json();
        $this->assertTrue($r['posisi']['balance_ok']);

        return ['aset_neto' => $r['posisi']['aset_neto'], 'penghasilan' => $r['penghasilan'], 'perubahan' => $r['perubahan']];
    }

    public function test_biaya_lama_ikut_memakai_dana_yang_dipindahkan(): void
    {
        $d = $this->donasi(150000, '2026-07-15');
        $b = $this->biaya(40000, '2026-08-01');
        $this->assertEquals(0, $this->dilepas($b));

        $this->pindahkan($d, 'dana_perayaan')->assertOk()
            ->assertJson(['dipindahkan' => 1, 'biaya' => 1, 'dilepas' => 40000, 'biaya_terkunci' => 0]);

        $this->assertEquals(40000, $this->dilepas($b));
        $this->assertEquals(110000, $this->sisa());
        $jurnal = JournalEntry::where('reference_type', PelepasanPembatasanService::REFERENSI)->firstOrFail();
        $this->assertSame('2026-08-01', \Carbon\Carbon::parse($jurnal->entry_date)->toDateString());
        $this->assertEquals('110000.00', $this->laporan()['aset_neto']['dp']);
    }

    public function test_laporan_sama_dengan_kategori_yang_benar_sejak_awal(): void
    {
        $skenario = function (string $kategoriAwal): KmDonation {
            $d = $this->donasi(60000, '2026-06-10', $kategoriAwal);
            $this->biaya(25000, '2026-06-01');
            $this->biaya(50000, '2026-06-20');
            $this->donasi(30000, '2026-07-05', $kategoriAwal);
            $this->biaya(70000, '2026-07-10');

            return $d;
        };
        $this->pindahkan($skenario('dana_operasional'), 'dana_perayaan')->assertOk()->assertJson(['biaya' => 2, 'dilepas' => 90000]);
        $dipindahkan = $this->laporan();

        // Pembanding: kategorinya sudah diatur sebelum donasi pertama.
        $this->refreshApplicationData();
        $pancing = $this->donasi(1, '2026-05-01');
        $this->putJson("/api/km-programs/{$pancing->program_group_id}/kategori", ['vihara_id' => $this->vihara->id, 'kategori' => 'dana_perayaan'])->assertOk();
        $pancing->penerimaan->update(['status' => 'cancelled']);
        JournalLine::query()->delete();
        JournalEntry::query()->delete();
        $skenario('dana_operasional');

        // Pengeluaran 1 Juni mendahului donasinya, jadi tidak dibiayai olehnya.
        $this->assertEquals($this->laporan(), $dipindahkan);
    }

    private function refreshApplicationData(): void
    {
        \Illuminate\Support\Facades\DB::statement('TRUNCATE km_program_kategori, km_donations, pembayaran, penerimaan, journal_lines, journal_entries CASCADE');
    }

    public function test_biaya_sebelum_donasinya_masuk_tidak_ikut(): void
    {
        $b = $this->biaya(40000, '2026-07-14');
        $d = $this->donasi(150000, '2026-07-15');
        $this->pindahkan($d, 'dana_perayaan')->assertOk()->assertJson(['biaya' => 0, 'dilepas' => 0]);
        $this->assertEquals(0, $this->dilepas($b));
        $this->assertEquals(150000, $this->sisa());
    }

    public function test_hanya_kekurangannya_yang_ditambahkan(): void
    {
        $this->donasi(30000, '2026-07-01', 'dana_operasional', 'Kupon Tipitaka');
        $k = KmDonation::latest('id')->first();
        $this->pindahkan($k, 'dana_perayaan')->assertOk();
        $d = $this->donasi(150000, '2026-07-15');
        $b = $this->biaya(40000, '2026-08-01');
        $bhikkhu = $this->biaya(5000, '2026-08-01', 'biaya_bhikkhu');
        $this->assertEquals(30000, $this->dilepas($b));

        $this->pindahkan($d, 'dana_perayaan')->assertOk()->assertJson(['biaya' => 1, 'dilepas' => 10000]);
        $this->assertEquals(40000, $this->dilepas($b));
        $this->assertEquals(0, $this->dilepas($bhikkhu), 'Biaya jenis lain tidak memakai Dana Perayaan.');

        // Membatalkan pengeluarannya membalik kedua pelepasannya.
        $this->postJson("/api/pembayaran/{$b->id}/void", ['reason' => 'Salah catat'])->assertOk();
        $this->assertEquals(0, $this->dilepas($b));
        $this->assertEquals(180000, $this->sisa());
        $this->assertEquals('180000.00', $this->laporan()['aset_neto']['dp']);
    }

    public function test_pemindahan_masih_bisa_dikembalikan(): void
    {
        $d = $this->donasi(150000, '2026-07-15');
        $b = $this->biaya(40000, '2026-08-01');
        $awal = $this->laporan();

        $this->pindahkan($d, 'dana_perayaan')->assertOk();
        $this->pindahkan($d, null)->assertOk()->assertJson(['dipindahkan' => 1]);
        $this->assertEquals(0, $this->dilepas($b));
        $this->assertEquals($awal, $this->laporan());

        // Bolak-balik tidak menggandakan apa pun.
        $this->pindahkan($d, 'dana_perayaan')->assertOk()->assertJson(['dilepas' => 40000]);
        $this->assertEquals(110000, $this->sisa());
    }

    public function test_dana_program_lain_tidak_ikut_terpakai_saat_dikembalikan(): void
    {
        $d = $this->donasi(100000, '2026-07-15');
        $b = $this->biaya(90000, '2026-08-01');
        $this->pindahkan($d, 'dana_perayaan')->assertOk()->assertJson(['dilepas' => 90000]);
        // Dana Perayaan dari program lain, masuk sesudah biaya itu.
        $k = $this->donasi(50000, '2026-08-05', 'dana_operasional', 'Kupon Tipitaka');
        $this->pindahkan($k, 'dana_perayaan')->assertOk();

        $this->pindahkan($d, null)->assertOk();
        $this->assertEquals(0, $this->dilepas($b));
        $this->assertEquals(50000, $this->sisa());
        $this->assertEquals('50000.00', $this->laporan()['aset_neto']['dp']);
    }

    public function test_donasi_yang_tertinggal_karena_tutup_buku_tetap_membiayai(): void
    {
        $d = $this->donasi(100000, '2026-07-15');
        $this->donasi(50000, '2026-08-05');
        $b = $this->biaya(120000, '2026-08-10');
        $this->pindahkan($d, 'dana_perayaan')->assertOk()->assertJson(['dilepas' => 120000]);
        AccountingPeriod::updateOrCreate(
            ['entity_id' => $this->vihara->entity_id, 'year' => 2026, 'month' => 7], ['status' => 'closed'],
        );

        $this->pindahkan($d, null)->assertOk()->assertJson(['dipindahkan' => 1, 'terkunci' => 1]);
        $this->assertEquals(100000, $this->dilepas($b));
        $this->assertEquals(0, $this->sisa());
    }

    public function test_dana_yang_dipakai_biaya_sesudahnya_tetap_tidak_bisa_dikembalikan(): void
    {
        $d = $this->donasi(150000, '2026-07-15');
        $lama = $this->biaya(40000, '2026-08-01');
        $this->pindahkan($d, 'dana_perayaan')->assertOk();
        $baru = $this->biaya(20000, '2026-08-10');

        $this->pindahkan($d, null)->assertStatus(422)->assertJsonValidationErrors('pindahkan');
        $this->assertEquals([40000, 20000], [$this->dilepas($lama), $this->dilepas($baru)], 'Yang ditolak tidak meninggalkan perubahan.');
    }

    public function test_biaya_di_periode_tutup_buku_tidak_disentuh(): void
    {
        $d = $this->donasi(150000, '2026-07-15');
        $b = $this->biaya(40000, '2026-08-01');
        AccountingPeriod::updateOrCreate(
            ['entity_id' => $this->vihara->entity_id, 'year' => 2026, 'month' => 8], ['status' => 'closed'],
        );
        $this->pindahkan($d, 'dana_perayaan')->assertOk()
            ->assertJson(['dipindahkan' => 1, 'biaya' => 0, 'dilepas' => 0, 'biaya_terkunci' => 1]);
        $this->assertEquals(0, $this->dilepas($b));
    }
}
