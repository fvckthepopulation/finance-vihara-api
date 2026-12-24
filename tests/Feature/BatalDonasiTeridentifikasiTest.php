<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\JournalEntry;
use App\Models\Penerimaan;
use App\Models\User;
use App\Models\Vihara;
use App\Models\ViharaBankAccount;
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
 * Donasi belum teridentifikasi (2310) yang sudah diidentifikasi punya DUA
 * jurnal: penerimaannya dan reklasifikasinya. Membatalkannya harus membalik
 * keduanya, kalau tidak pendapatannya tertinggal dan 2310 menjadi minus.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class BatalDonasiTeridentifikasiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
    }

    /** Donasi 60.000 masuk 25 Juni, baru diidentifikasi 10 Juli. */
    private function donasi(bool $identifikasi = true): int
    {
        $this->travelTo('2026-06-25 10:00:00');
        $v = Vihara::where('code', 'VVG')->firstOrFail();
        $id = $this->postJson('/api/penerimaan', [
            'date' => '2026-06-25', 'method' => 'transfer', 'vihara_id' => $v->id,
            'category' => 'donasi_belum_teridentifikasi', 'amount' => 60000, 'source_name' => 'Belum jelas',
            'bank_account_id' => ViharaBankAccount::where('entity_id', $v->entity_id)->where('type', 'bank')->value('id'),
        ])->assertStatus(201)->json('id');
        $this->postJson("/api/penerimaan/{$id}/submit")->assertOk();
        $this->postJson("/api/penerimaan/{$id}/post")->assertOk();

        $this->travelTo('2026-07-10 10:00:00');
        if ($identifikasi) {
            $this->postJson("/api/penerimaan/{$id}/reklasifikasi", ['category' => 'dana_perayaan', 'source_name' => 'Umat Dua'])->assertOk();
        }

        return $id;
    }

    private function batalkan(int $id)
    {
        return $this->postJson("/api/penerimaan/{$id}/void", ['reason' => 'Salah catat']);
    }

    /** @return array<string, float> saldo akun yang tidak nol */
    private function saldo(): array
    {
        return DB::table('journal_lines')->groupBy('account_code')
            ->selectRaw('account_code, SUM(debit - credit) AS s')->havingRaw('SUM(debit - credit) <> 0')
            ->orderBy('account_code')->pluck('s', 'account_code')->map(fn ($s) => (float) $s)->all();
    }

    private function pendapatan(int $bulan): float
    {
        return (float) $this->getJson("/api/laporan/isak35?mode=bulan&year=2026&month={$bulan}")->assertOk()
            ->json('penghasilan.pendapatan.total');
    }

    private function tutupBuku(int $bulan): void
    {
        AccountingPeriod::updateOrCreate(
            ['entity_id' => Penerimaan::firstOrFail()->entity_id, 'year' => 2026, 'month' => $bulan],
            ['status' => 'closed'],
        );
    }

    public function test_pembatalan_mengembalikan_semua_akun_ke_nol(): void
    {
        $id = $this->donasi();
        $this->assertSame(['1130' => 60000.0, '4220' => -60000.0], $this->saldo());

        $this->batalkan($id)->assertOk()->assertJson(['status' => 'cancelled']);

        $this->assertSame([], $this->saldo());
        $this->assertSame(0.0, $this->pendapatan(6));
        $this->assertSame(0.0, $this->pendapatan(7));
    }

    public function test_pembalik_identifikasi_bertanggal_sama_dengan_identifikasinya(): void
    {
        $id = $this->donasi();
        $this->travelTo('2026-08-05 10:00:00');
        $this->batalkan($id)->assertOk();

        $asal = JournalEntry::where('reference_type', 'penerimaan_reklas')->where('reference_id', $id)->sole();
        $pembalik = JournalEntry::where('reference_type', 'penerimaan_reklas_void')->where('reference_id', $id)->sole();
        $this->assertSame('2026-07-10', $pembalik->entry_date->toDateString());
        $this->assertSame($pembalik->id, $asal->void_journal_entry_id);
        $this->assertSame('Salah catat', $asal->void_reason);
    }

    public function test_dashboard_mengurangi_kategori_yang_benar(): void
    {
        $id = $this->donasi();
        $this->assertSame(['dana_perayaan'], array_column($this->getJson('/api/dashboard')->json('penerimaan.by_category'), 'category'));

        $this->batalkan($id)->assertOk();

        $d = $this->getJson('/api/dashboard')->assertOk()->json('penerimaan');
        $this->assertEquals([0, 0, []], [$d['total'], $d['count'], $d['by_category']]);
    }

    public function test_bulan_identifikasi_tutup_buku_menolak_tanpa_mengubah_apa_pun(): void
    {
        $id = $this->donasi();
        $jurnal = JournalEntry::count();
        $this->tutupBuku(7);

        $this->batalkan($id)->assertStatus(422)->assertJsonValidationErrors('date');

        $this->assertSame($jurnal, JournalEntry::count());
        $this->assertSame('posted', Penerimaan::findOrFail($id)->status);
    }

    public function test_bulan_donasi_tutup_buku_menolak_tanpa_mengubah_apa_pun(): void
    {
        $id = $this->donasi();
        $jurnal = JournalEntry::count();
        $this->tutupBuku(6);

        $this->batalkan($id)->assertStatus(422);

        $this->assertSame($jurnal, JournalEntry::count());
        $this->assertSame('posted', Penerimaan::findOrFail($id)->status);
    }

    public function test_donasi_yang_belum_diidentifikasi_tetap_bisa_dibatalkan(): void
    {
        $id = $this->donasi(identifikasi: false);
        $this->batalkan($id)->assertOk();

        $this->assertSame([], $this->saldo());
        $this->assertSame(0, JournalEntry::where('reference_type', 'like', 'penerimaan_reklas%')->count());
    }

    public function test_tidak_bisa_dibatalkan_dua_kali(): void
    {
        $id = $this->donasi();
        $this->batalkan($id)->assertOk();
        $jurnal = JournalEntry::count();

        $this->batalkan($id)->assertStatus(422);
        $this->assertSame($jurnal, JournalEntry::count());
    }
}
