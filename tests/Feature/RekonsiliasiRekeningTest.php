<?php

namespace Tests\Feature;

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
 * Rekonsiliasi bank mencakup mutasi tanpa dokumen (transfer antar rekening,
 * jurnal manual ke akun bank) dan membawa dokumen bulan lalu yang belum
 * tercocokkan ke run berikutnya.
 *
 * Jalankan dengan DB tes terpisah:
 * DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test php artisan test.
 */
class RekonsiliasiRekeningTest extends TestCase
{
    use RefreshDatabase;

    private Vihara $vvg;

    private ViharaBankAccount $mandiri; // 1120, boleh dipakai semua vihara yayasan

    private ViharaBankAccount $bca;     // 1130, khusus VVG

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
        $this->mandiri = ViharaBankAccount::where('entity_id', $this->vvg->entity_id)
            ->where('bank_name', 'Bank Mandiri')->firstOrFail();
        $this->bca = ViharaBankAccount::where('entity_id', $this->vvg->entity_id)
            ->where('account_number', '6280-3488-88')->firstOrFail();
    }

    private function jurnal(string $tanggal, array $baris, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/journal-entries', $extra + [
            'entity_id' => $this->vvg->entity_id,
            'vihara_id' => $this->vvg->id,
            'entry_date' => $tanggal,
            'description' => 'Uji jurnal manual',
            'posting' => true,
            'lines' => $baris,
        ]);
    }

    private function buatRun(ViharaBankAccount $rek, string $bulan): int
    {
        return (int) $this->postJson('/api/reconciliation', [
            'bank_account_id' => $rek->id,
            'period_month' => $bulan,
        ])->assertStatus(201)->json('id');
    }

    private function barisKoran(int $runId, string $tanggal, string $arah, float $nominal): void
    {
        $this->postJson("/api/reconciliation/{$runId}/lines", [
            'date' => $tanggal,
            'description' => 'Mutasi uji',
            'direction' => $arah,
            'amount' => $nominal,
        ])->assertSuccessful();
    }

    /** @return array<int, array<string, mixed>> */
    private function barisSistem(int $runId): array
    {
        return $this->getJson("/api/reconciliation/{$runId}")->assertOk()->json('system_rows');
    }

    public function test_transfer_dan_jurnal_manual_muncul_di_rekonsiliasi_rekeningnya(): void
    {
        $this->postJson('/api/kas-bank/transfer', [
            'from_bank_account_id' => $this->mandiri->id,
            'to_bank_account_id' => $this->bca->id,
            'date' => '2026-07-10',
            'amount' => 300000,
            'vihara_id' => $this->vvg->id,
        ])->assertStatus(201);

        // Akun 1120 hanya dipakai Mandiri di yayasan ini → rekening terpilih otomatis.
        $this->jurnal('2026-07-12', [
            ['account_code' => '1120', 'debit' => 1000000, 'credit' => 0],
            ['account_code' => '2110', 'debit' => 0, 'credit' => 1000000],
        ])->assertStatus(201);

        // Saldo awal: ikut saldo, tidak ikut rekonsiliasi.
        $this->jurnal('2026-07-01', [
            ['account_code' => '1120', 'debit' => 5000000, 'credit' => 0],
            ['account_code' => '3100', 'debit' => 0, 'credit' => 5000000],
        ], ['saldo_awal' => true, 'description' => 'Saldo awal Mandiri'])->assertStatus(201);

        $runMandiri = $this->buatRun($this->mandiri, '2026-07');
        $rows = collect($this->barisSistem($runMandiri));
        $this->assertSame(['keluar:300000.00', 'masuk:1000000.00'], $rows
            ->where('type', 'jurnal_baris')
            ->map(fn ($r) => "{$r['direction']}:{$r['amount']}")->sort()->values()->all());
        $this->assertStringContainsString('Transfer antar rekening', $rows->firstWhere('direction', 'keluar')['name']);

        $rowsBca = collect($this->barisSistem($this->buatRun($this->bca, '2026-07')));
        $this->assertSame(['masuk:300000.00'], $rowsBca->where('type', 'jurnal_baris')
            ->map(fn ($r) => "{$r['direction']}:{$r['amount']}")->values()->all());

        // Transfer keluar di rekening koran Mandiri tercocokkan otomatis.
        $this->barisKoran($runMandiri, '2026-07-11', 'keluar', 300000);
        $this->postJson("/api/reconciliation/{$runMandiri}/apply-matches")->assertOk()->assertJsonPath('applied', 1);
        $this->assertSame('jurnal_baris', DB::table('bank_statement_lines')
            ->where('reconciliation_run_id', $runMandiri)->value('matched_type'));

        // Saldo per rekening ikut menghitung transfer, jurnal manual, saldo awal.
        $saldo = collect($this->getJson('/api/kas-bank')->assertOk()->json('bank_accounts'))->keyBy('id');
        $this->assertSame('5700000.00', $saldo[$this->mandiri->id]['saldo']);
        $this->assertSame('300000.00', $saldo[$this->bca->id]['saldo']);
    }

    public function test_rekening_baris_jurnal_manual_harus_cocok_dengan_akunnya(): void
    {
        $this->jurnal('2026-07-12', [
            ['account_code' => '1120', 'debit' => 100000, 'credit' => 0, 'bank_account_id' => $this->bca->id],
            ['account_code' => '2110', 'debit' => 0, 'credit' => 100000],
        ])->assertStatus(422)->assertJsonFragment(['message' => 'Baris 1: rekening yang dipilih tidak memakai akun 1120 di yayasan ini.']);

        $this->jurnal('2026-07-12', [
            ['account_code' => '6100', 'debit' => 100000, 'credit' => 0, 'bank_account_id' => $this->mandiri->id],
            ['account_code' => '1120', 'debit' => 0, 'credit' => 100000],
        ])->assertStatus(422);

        $this->assertSame(0, DB::table('journal_entries')->where('reference_type', 'manual')->count());
    }

    public function test_dokumen_bulan_lalu_yang_belum_cocok_terbawa_ke_run_berikutnya(): void
    {
        $this->jurnal('2026-07-31', [
            ['account_code' => '6200', 'debit' => 200000, 'credit' => 0],
            ['account_code' => '1120', 'debit' => 0, 'credit' => 200000],
        ])->assertStatus(201);

        $runJuli = $this->buatRun($this->mandiri, '2026-07');
        $juli = collect($this->barisSistem($runJuli));
        $this->assertFalse($juli->firstWhere('type', 'jurnal_baris')['carried']);

        $runAgustus = $this->buatRun($this->mandiri, '2026-08');
        $agustus = $this->getJson("/api/reconciliation/{$runAgustus}")->assertOk();
        $terbawa = collect($agustus->json('system_rows'))->firstWhere('type', 'jurnal_baris');
        $this->assertNotNull($terbawa);
        $this->assertTrue($terbawa['carried']);
        // Total sistem = mutasi buku Agustus saja.
        $this->assertSame('0.00', $agustus->json('totals.sistem_keluar'));

        // Baru tercatat di bank 2 Agustus → dicocokkan di run Agustus…
        $this->barisKoran($runAgustus, '2026-08-02', 'keluar', 200000);
        $this->postJson("/api/reconciliation/{$runAgustus}/apply-matches")->assertOk()->assertJsonPath('applied', 1);

        // …dan tidak lagi muncul sebagai belum cocok di run Juli.
        $this->assertNull(collect($this->barisSistem($runJuli))->firstWhere('type', 'jurnal_baris'));

        $this->postJson("/api/reconciliation/{$runAgustus}/complete", [])->assertOk()
            ->assertJsonPath('system_balance', '0.00');
    }

    public function test_run_pertama_tidak_menyeret_transaksi_sebelum_rekonsiliasi_dipakai(): void
    {
        $this->jurnal('2026-07-20', [
            ['account_code' => '6200', 'debit' => 50000, 'credit' => 0],
            ['account_code' => '1120', 'debit' => 0, 'credit' => 50000],
        ])->assertStatus(201);

        $runAgustus = $this->buatRun($this->mandiri, '2026-08');
        $this->assertSame([], $this->barisSistem($runAgustus));
    }

    public function test_biaya_admin_ditandai_penyesuaian_dan_dijurnal_saat_selesai(): void
    {
        $run = $this->buatRun($this->mandiri, '2026-07');
        $this->barisKoran($run, '2026-07-31', 'keluar', 6500);
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $run)->value('id');

        $detail = $this->getJson("/api/reconciliation/{$run}")->assertOk();
        $this->assertContains($this->vvg->id, array_column($detail->json('organisasi'), 'id'));
        $akun = array_column($detail->json('akun_lawan'), 'code');
        $this->assertContains('6200', $akun);
        $this->assertNotContains('1120', $akun);
        $this->assertNotContains('1130', $akun);

        $this->postJson("/api/reconciliation/{$run}/lines/{$lineId}/penyesuaian", [
            'vihara_id' => $this->vvg->id,
            'account_code' => '6200',
        ])->assertOk()
            ->assertJsonPath('matched_type', 'penyesuaian')
            ->assertJsonPath('penyesuaian_account_code', '6200');

        // Belum ada jurnal; baris tidak lagi "hanya di koran" dan ikut total buku.
        $this->assertSame(0, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
        $detail = $this->getJson("/api/reconciliation/{$run}")->assertOk();
        $this->assertSame([], $detail->json('preview.only_koran'));
        $this->assertSame('6500.00', $detail->json('totals.sistem_keluar'));

        $this->postJson("/api/reconciliation/{$run}/complete", [])->assertOk()
            ->assertJsonPath('system_balance', '-6500.00');

        $je = DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->first();
        $this->assertNotNull($je);
        $this->assertSame('2026-07-31', substr((string) $je->entry_date, 0, 10));
        $this->assertSame($this->vvg->id, (int) $je->vihara_id);
        $baris = DB::table('journal_lines')->where('journal_entry_id', $je->id)->orderBy('id')->get();
        $this->assertSame(['6200', '1120'], $baris->pluck('account_code')->all());
        $this->assertSame(6500.0, (float) $baris[0]->debit);
        $this->assertSame(6500.0, (float) $baris[1]->credit);
        $this->assertNull($baris[0]->bank_account_id);
        $this->assertSame($this->mandiri->id, (int) $baris[1]->bank_account_id);
        $this->assertSame($je->id, DB::table('bank_statement_lines')->where('id', $lineId)->value('penyesuaian_journal_entry_id'));

        // Saldo rekening ikut turun; run berikutnya tidak menampilkannya lagi.
        $saldo = collect($this->getJson('/api/kas-bank')->assertOk()->json('bank_accounts'))->keyBy('id');
        $this->assertSame('-6500.00', $saldo[$this->mandiri->id]['saldo']);
        $this->assertSame([], $this->barisSistem($this->buatRun($this->mandiri, '2026-08')));
    }

    public function test_penyesuaian_menolak_akun_bank_dan_bisa_dilepas(): void
    {
        $run = $this->buatRun($this->bca, '2026-07');
        $this->barisKoran($run, '2026-07-15', 'masuk', 12000);
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $run)->value('id');
        $url = "/api/reconciliation/{$run}/lines/{$lineId}/penyesuaian";

        $this->postJson($url, ['vihara_id' => $this->vvg->id, 'account_code' => '1120'])->assertStatus(422);
        $this->postJson($url, ['vihara_id' => $this->vvg->id, 'account_code' => '1115'])->assertStatus(422);

        // Rekening BCA khusus VVG — organisasi lain tidak memakainya.
        $lain = Vihara::where('entity_id', $this->vvg->entity_id)->where('id', '!=', $this->vvg->id)->firstOrFail();
        $this->postJson($url, ['vihara_id' => $lain->id, 'account_code' => '4210'])->assertStatus(422);

        $this->postJson($url, ['vihara_id' => $this->vvg->id, 'account_code' => '4210'])->assertOk();
        $this->deleteJson($url)->assertOk()->assertJsonPath('matched_type', null);

        $this->postJson($url, ['vihara_id' => $this->vvg->id, 'account_code' => '4210'])->assertOk();
        $this->postJson("/api/reconciliation/{$run}/unmatch", ['line_id' => $lineId])->assertOk();
        $line = DB::table('bank_statement_lines')->where('id', $lineId)->first();
        $this->assertNull($line->matched_type);
        $this->assertNull($line->penyesuaian_account_code);
        $this->assertNull($line->penyesuaian_vihara_id);

        $this->postJson("/api/reconciliation/{$run}/complete", [])->assertOk();
        $this->assertSame(0, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
    }
}
