<?php

namespace Tests\Feature;

use App\Models\KmDonation;
use App\Models\KmProgramGroup;
use App\Models\Penerimaan;
use App\Models\TransactionName;
use App\Models\User;
use App\Models\Vihara;
use App\Services\KmProgramGrouper;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Pengelompokan program donasi KM + halaman Donasi KalyanaMitta.
 * Jalankan dengan DB tes: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class KmProgramTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    private int $seq = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.km.webhook_token' => self::TOKEN]);
        $this->seed([
            BaselineEntityCoaSeeder::class,
            ViharaSeeder::class,
            TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class,
            RbacSeeder::class,
        ]);
    }

    private function donasi(string $name, string $vihara = 'VVG', string $category = 'dana_operasional', float $amount = 100000): KmDonation
    {
        $id = ++$this->seq;
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => [
            'km_donation_id' => $id,
            'ref' => "KM-DON-{$id}",
            'vihara_code' => $vihara,
            'category' => $category,
            'name' => $name,
            'donor_name' => 'Umat',
            'amount' => $amount,
            'paid_at' => '2026-07-15T08:00:00+07:00',
        ]], ['Authorization' => 'Bearer ' . self::TOKEN, 'Accept' => 'application/json'])->assertStatus(201);

        return KmDonation::where('km_donation_id', $id)->firstOrFail();
    }

    private function as(string $email): void
    {
        Sanctum::actingAs(User::where('email', $email)->firstOrFail());
    }

    public function test_clean_removes_dates_sessions_and_prefix(): void
    {
        $cases = [
            'Donasi Puja Bakti 10 Desember 2026' => 'Puja Bakti',
            'Puja Bakti Minggu 6' => 'Puja Bakti',
            'Puja Bakti 13-12' => 'Puja Bakti',
            'puja bakti 20 Des' => 'Puja Bakti',
            'Dana Kathina 2026' => 'Dana Kathina',
            'Donasi Pabbajjā Upasampadā' => 'Pabbajjā Upasampadā',
            'Puja Bakti Waisak 2026' => 'Puja Bakti Waisak',
            'Kupon Tipitaka' => 'Kupon Tipitaka',
        ];
        foreach ($cases as $raw => $expected) {
            $this->assertSame($expected, KmProgramGrouper::clean($raw), $raw);
        }
        $this->assertSame('pabbajja upasampada', KmProgramGrouper::key('Pabbajjā Upasampadā'));
    }

    public function test_sessions_and_typos_group_together_but_different_programs_stay_apart(): void
    {
        $a = $this->donasi('Donasi Puja Bakti 10 Desember 2026');
        $b = $this->donasi('Puja Bakti Minggu 6');
        $c = $this->donasi('Puja Bakti 13-12');
        $typo = $this->donasi('Puja Bhakti Minggu 7');
        $waisak = $this->donasi('Puja Bakti Waisak 2026');
        $renov = $this->donasi('Renovasi Dhammasala');
        $bangun = $this->donasi('Pembangunan Dhammasala');
        $tanpa = $this->donasi('');

        $pb = $a->program_group_id;
        $this->assertNotNull($pb);
        $this->assertSame('Puja Bakti', KmProgramGroup::find($pb)->name);
        foreach ([$b, $c, $typo] as $d) {
            $this->assertSame($pb, $d->program_group_id, $d->name);
        }
        $this->assertNotSame($pb, $waisak->program_group_id);
        $this->assertNotSame($renov->program_group_id, $bangun->program_group_id);
        $this->assertNull($tanpa->program_group_id);
        // Nama asli KM tetap tersimpan sebagai sesi.
        $this->assertSame('Puja Bakti Minggu 6', $b->name);
    }

    public function test_penerimaan_name_filled_from_master_on_same_category_only(): void
    {
        TransactionName::updateOrCreate(
            ['type' => 'penerimaan', 'name' => 'Dana Kathina'],
            ['category' => 'dana_bhikkhu', 'vihara_id' => null, 'active' => true],
        );

        $cocok = $this->donasi('Dana Kathina 2026', 'VVG', 'dana_bhikkhu');
        $this->assertSame('Dana Kathina', Penerimaan::find($cocok->penerimaan_id)->name);

        // Kategori lain → master tidak dipakai, nama penerimaan tetap kosong.
        $lain = $this->donasi('Dana Kathina 2027', 'VVG', 'dana_operasional');
        $this->assertNull(Penerimaan::find($lain->penerimaan_id)->name);
        $this->assertSame($cocok->program_group_id, $lain->program_group_id);
    }

    public function test_operator_merge_applies_to_future_donations(): void
    {
        $pb = $this->donasi('Puja Bakti Minggu 1');
        $singkat = $this->donasi('PB Minggu 6');
        $this->assertNotSame($pb->program_group_id, $singkat->program_group_id);

        // Admin milik klien tidak boleh mengubah kelompok.
        $this->as('admin.teratas@ydi.test');
        $this->postJson("/api/km-programs/{$singkat->program_group_id}/merge", ['into_id' => $pb->program_group_id])
            ->assertStatus(403);

        $this->as('admin@vihara.test');
        $this->postJson("/api/km-programs/{$singkat->program_group_id}/merge", ['into_id' => $pb->program_group_id])
            ->assertOk()->assertJson(['moved' => 1]);
        $this->assertSame($pb->program_group_id, $singkat->fresh()->program_group_id);
        $this->assertNull(KmProgramGroup::find($singkat->program_group_id));

        // Penulisan yang sama berikutnya langsung ikut ke Puja Bakti.
        $berikut = $this->donasi('PB Minggu 7');
        $this->assertSame($pb->program_group_id, $berikut->program_group_id);
    }

    public function test_operator_can_rename_and_link_master(): void
    {
        $tn = TransactionName::updateOrCreate(
            ['type' => 'penerimaan', 'name' => 'Kebaktian Minggu Uji'],
            ['category' => 'dana_operasional', 'vihara_id' => null, 'active' => true],
        );
        $d = $this->donasi('Puja Bakti Minggu 1');

        $this->as('admin@vihara.test');
        $this->patchJson("/api/km-programs/{$d->program_group_id}", ['name' => 'Puja Bakti Mingguan', 'transaction_name_id' => $tn->id])
            ->assertOk()->assertJson(['name' => 'Puja Bakti Mingguan']);
        $this->assertSame('Kebaktian Minggu Uji', Penerimaan::find($d->penerimaan_id)->name);

        // Nama baru juga dikenali.
        $this->assertSame($d->program_group_id, $this->donasi('Puja Bakti Mingguan')->program_group_id);
    }

    public function test_program_summary_is_scoped_to_the_users_organisation(): void
    {
        $this->donasi('Puja Bakti Minggu 1', 'VVG', 'dana_operasional', 100000);
        $this->donasi('Puja Bakti Minggu 2', 'VVG', 'dana_operasional', 50000);
        $this->donasi('Puja Bakti Minggu 1', 'VBM', 'dana_operasional', 70000);
        $this->donasi('Kupon Tipitaka', 'VBM', 'dana_bhikkhu', 20000);

        $this->as('admin@vihara.test');
        $all = $this->getJson('/api/km-programs?year=2026')->assertOk()->json();
        $this->assertEquals(240000, $all['total']);
        $pb = collect($all['data'])->firstWhere('name', 'Puja Bakti');
        $this->assertSame(3, $pb['donation_count']);
        $this->assertSame(2, $pb['session_count']);
        $this->assertEquals(220000, $pb['total_paid']);

        // Bendahara VVG hanya melihat donasi VVG.
        $this->as('bendahara@vvg.test');
        $vvg = $this->getJson('/api/km-programs?year=2026')->assertOk()->json();
        $this->assertEquals(150000, $vvg['total']);
        $this->assertCount(1, $vvg['data']);
        $rows = $this->getJson("/api/km-programs/{$pb['id']}/donations?year=2026")->assertOk()->json('data');
        $this->assertCount(2, $rows);
        $this->assertSame(['VVG'], array_values(array_unique(array_column($rows, 'vihara_code'))));
        $this->patchJson("/api/km-programs/{$pb['id']}", ['name' => 'X'])->assertStatus(403);
    }

    public function test_dana_umat_shows_program_and_filters_source(): void
    {
        $this->donasi('Puja Bakti Minggu 1', 'VVG', 'dana_operasional', 100000);
        $this->donasi('Puja Bakti 13-12', 'VVG', 'dana_operasional', 50000);

        $this->as('admin@vihara.test');
        $res = $this->getJson('/api/dana-umat?mode=ytd&year=2026&source=km')->assertOk()->json();
        $op = collect($res['categories'])->firstWhere('category', 'dana_operasional');
        $this->assertSame(2, $op['count']);
        $this->assertSame('Puja Bakti', $op['programs'][0]['label']);
        $this->assertSame(2, $op['programs'][0]['km_count']);
        $this->assertSame('Puja Bakti', $op['rows'][0]['program']);
        $this->assertContains($op['rows'][0]['program_session'], ['Puja Bakti Minggu 1', 'Puja Bakti 13-12']);

        $manual = $this->getJson('/api/dana-umat?mode=ytd&year=2026&source=manual')->assertOk()->json();
        $this->assertSame(0, collect($manual['categories'])->firstWhere('category', 'dana_operasional')['count']);
    }

    public function test_backfill_groups_existing_donations(): void
    {
        $d = $this->donasi('Donasi Puja Bakti 5 Desember 2026');
        $d->update(['program_group_id' => null]);
        KmProgramGroup::query()->delete();

        $this->artisan('km:kelompokkan-program')->assertSuccessful();
        $this->assertSame('Puja Bakti', $d->fresh()->programGroup->name);

        // Penerimaan menampilkan program & sesi.
        $this->as('admin@vihara.test');
        $this->getJson("/api/penerimaan/{$d->penerimaan_id}")
            ->assertOk()
            ->assertJsonPath('km_donation.program_group.name', 'Puja Bakti')
            ->assertJsonPath('km_donation.name', 'Donasi Puja Bakti 5 Desember 2026');
    }

    public function test_program_summary_can_be_searched_and_filtered(): void
    {
        $a = $this->donasi('Puja Bakti Minggu 1', 'VVG', 'dana_operasional', 100000);
        $b = $this->donasi('Puja Bakti Minggu 2', 'VVG', 'dana_operasional', 50000);
        $this->donasi('Kupon Tipitaka', 'VVG', 'dana_bhikkhu', 20000);
        $a->update(['donor_name' => 'Ibu Sari', 'donor_phone' => '0812-555-0001']);
        $b->update(['status' => KmDonation::STATUS_DITRANSFER]);

        $this->as('admin@vihara.test');
        $q = fn (string $qs) => $this->getJson("/api/km-programs?year=2026&{$qs}")->assertOk()->json();

        // Cari nama donatur / no. telepon / no. pesanan → hanya donasi yang cocok dihitung.
        foreach (['cari=sari', 'cari=555-0001', 'cari=' . $a->ref] as $qs) {
            $r = $q($qs);
            $this->assertSame(1, $r['donation_count'], $qs);
            $this->assertSame(['Puja Bakti'], array_column($r['data'], 'name'), $qs);
        }
        // Cari nama program → semua donasinya.
        $this->assertSame(2, $q('cari=puja')['donation_count']);
        // Karakter wildcard LIKE tidak dianggap wildcard.
        $this->assertSame(0, $q('cari=%25')['donation_count']);

        // Filter kategori.
        $this->assertSame(['Kupon Tipitaka'], array_column($q('kategori=dana_bhikkhu')['data'], 'name'));

        // Filter status; kartu by_status tetap menghitung semua status.
        $r = $q('status=ditransfer');
        $this->assertSame(1, $r['donation_count']);
        $this->assertEquals(50000, $r['total']);
        $this->assertSame(2, $r['by_status']['paid']['count']);
        $this->assertSame(1, $r['by_status']['ditransfer']['count']);
        $this->assertSame(0, $r['by_status']['settled']['count']);

        // Rincian satu program ikut filter yang sama dan membawa no. telepon.
        $pb = collect($q('')['data'])->firstWhere('name', 'Puja Bakti');
        $rows = $this->getJson("/api/km-programs/{$pb['id']}/donations?year=2026&cari=sari")->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('0812-555-0001', $rows[0]['donor_phone']);

        $this->getJson('/api/km-programs?year=2026&status=lunas')->assertStatus(422);
    }
}
