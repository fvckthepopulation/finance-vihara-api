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

    /** Payload selesai rekon untuk test yang tidak menguji saldo akhir. */
    private const SELESAI = ['konfirmasi_selisih' => true, 'notes' => 'uji'];

    private Vihara $vvg;

    private ViharaBankAccount $mandiri; // 1120, boleh dipakai semua vihara yayasan

    private ViharaBankAccount $bca;     // 1130, khusus VVG

    /** Saldo akhir rekening koran seperti hasil unggah file (tes tanpa file). */
    private function saldoKoran(int|string $runId, float $saldo): void
    {
        DB::table('reconciliation_runs')->where('id', $runId)->update([
            'bank_closing_balance' => $saldo,
            'bank_balance_date' => DB::raw('period_end'),
            'bank_balance_file' => 'uji.csv',
        ]);
    }

    private function selesaikan(int|string $runId): \Illuminate\Testing\TestResponse
    {
        if (DB::table('reconciliation_runs')->where('id', $runId)->value('bank_closing_balance') === null) {
            $this->saldoKoran($runId, 0);
        }

        return $this->postJson("/api/reconciliation/{$runId}/complete", self::SELESAI);
    }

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

        // Saldo sistem = saldo buku rekening per 31 Agustus (bukan mutasi Agustus).
        $this->selesaikan($runAgustus)->assertOk()
            ->assertJsonPath('system_balance', '-200000.00');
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

        $this->selesaikan($run)->assertOk()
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

        $this->selesaikan($run)->assertOk();
        $this->assertSame(0, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
    }

    public function test_saldo_akhir_rekening_koran_wajib_dan_harus_sama_dengan_saldo_buku(): void
    {
        $m = $this->mandiri->id;
        $this->jurnal('2026-07-05', [
            ['account_code' => '1120', 'debit' => 1000000, 'credit' => 0, 'bank_account_id' => $m],
            ['account_code' => '2110', 'debit' => 0, 'credit' => 1000000],
        ])->assertStatus(201);
        $this->jurnal('2026-07-31', [
            ['account_code' => '6200', 'debit' => 200000, 'credit' => 0],
            ['account_code' => '1120', 'debit' => 0, 'credit' => 200000, 'bank_account_id' => $m],
        ])->assertStatus(201);
        // Transaksi Agustus tidak ikut saldo per 31 Juli.
        $this->jurnal('2026-08-03', [
            ['account_code' => '1120', 'debit' => 70000, 'credit' => 0, 'bank_account_id' => $m],
            ['account_code' => '2110', 'debit' => 0, 'credit' => 70000],
        ])->assertStatus(201);

        $run = $this->buatRun($this->mandiri, '2026-07');
        $this->barisKoran($run, '2026-07-05', 'masuk', 1000000);
        $this->postJson("/api/reconciliation/{$run}/apply-matches")->assertOk()->assertJsonPath('applied', 1);
        // Biaya admin bank: jurnalnya baru dibuat saat selesai.
        $this->barisKoran($run, '2026-07-31', 'keluar', 6500);
        $adminId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $run)->where('credit', 6500)->value('id');
        $this->postJson("/api/reconciliation/{$run}/lines/{$adminId}/penyesuaian", [
            'vihara_id' => $this->vvg->id,
            'account_code' => '6200',
        ])->assertOk();

        // Buku 31 Juli = 1.000.000 − 200.000 − 6.500 (proyeksi) = 793.500;
        // pengeluaran 200.000 belum muncul di bank.
        $this->getJson("/api/reconciliation/{$run}")->assertOk()
            ->assertJsonPath('posisi_saldo.saldo_buku_akhir', 793500)
            ->assertJsonPath('posisi_saldo.jurnal_saat_selesai', -6500)
            ->assertJsonPath('posisi_saldo.belum_di_koran_masuk', 0)
            ->assertJsonPath('posisi_saldo.belum_di_koran_keluar', 200000);

        // Belum ada saldo dari file rekening koran → tidak bisa selesai;
        // saldo ketikan diabaikan.
        $this->postJson("/api/reconciliation/{$run}/complete", ['bank_closing_balance' => 793500])
            ->assertStatus(422)->assertJsonValidationErrors('bank_closing_balance');
        // Koran 900.000 − 200.000 = 700.000 ≠ 793.500.
        $this->saldoKoran($run, 900000);
        $this->postJson("/api/reconciliation/{$run}/complete", [])
            ->assertStatus(422)->assertJsonPath('selisih', -93500)
            ->assertJsonValidationErrors('bank_closing_balance');
        $this->postJson("/api/reconciliation/{$run}/complete", ['konfirmasi_selisih' => true])
            ->assertStatus(422);
        $this->assertSame(0, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
        $this->assertSame('in_progress', DB::table('reconciliation_runs')->where('id', $run)->value('status'));

        // Saldo koran 993.500 − 200.000 belum di bank = 793.500 → cocok.
        $this->saldoKoran($run, 993500);
        $this->postJson("/api/reconciliation/{$run}/complete", [])->assertOk()
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('bank_closing_balance', '993500.00')
            ->assertJsonPath('adjusted_balance', '793500.00')
            ->assertJsonPath('system_balance', '793500.00');
        $this->assertSame(1, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
    }

    public function test_selisih_saldo_boleh_diselesaikan_dengan_konfirmasi_dan_catatan(): void
    {
        $run = $this->buatRun($this->mandiri, '2026-07');
        $this->saldoKoran($run, 0);
        $this->postJson("/api/reconciliation/{$run}/complete", [])->assertOk()->assertJsonPath('system_balance', '0.00');

        $run = $this->buatRun($this->bca, '2026-07');
        $this->saldoKoran($run, 50000);
        $this->postJson("/api/reconciliation/{$run}/complete", [
            'konfirmasi_selisih' => true,
            'notes' => 'Bunga bank belum dijurnal, menunggu bukti.',
        ])->assertOk()
            ->assertJsonPath('notes', 'Bunga bank belum dijurnal, menunggu bukti.')
            ->assertJsonPath('adjusted_balance', '50000.00');
    }

    public function test_penyesuaian_di_approve_langsung_dijurnal_dan_batal_approve_membaliknya(): void
    {
        $run = $this->buatRun($this->mandiri, '2026-07');
        $this->barisKoran($run, '2026-07-31', 'keluar', 6500);
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $run)->value('id');
        $this->postJson("/api/reconciliation/{$run}/lines/{$lineId}/penyesuaian", [
            'vihara_id' => $this->vvg->id,
            'account_code' => '6200',
        ])->assertOk();

        $this->postJson("/api/reconciliation/{$run}/approve", ['pairs' => [['line_id' => $lineId]]])
            ->assertOk()->assertJsonPath('approved', 1);
        $this->assertSame(1, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
        $this->assertEqualsWithDelta(-6500, \App\Services\RekeningJurnal::saldoPerRekening()[$this->mandiri->id] ?? 0, 0.001);
        $this->assertSame('in_progress', DB::table('reconciliation_runs')->where('id', $run)->value('status'));

        // Sudah dijurnal → penandaan & run tidak bisa dibuang begitu saja.
        $this->deleteJson("/api/reconciliation/{$run}/lines/{$lineId}/penyesuaian")->assertStatus(422);
        $this->deleteJson("/api/reconciliation/{$run}")->assertStatus(422);

        $this->postJson("/api/reconciliation/{$run}/batal-approve", ['line_id' => $lineId, 'alasan' => 'Salah akun'])->assertOk();
        $this->assertSame(1, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon_void')->count());
        $this->assertNotNull(DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->value('voided_at'));
        $this->assertEqualsWithDelta(0, \App\Services\RekeningJurnal::saldoPerRekening()[$this->mandiri->id] ?? 0, 0.001);
        $beban = (float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', 'posted')->where('l.account_code', '6200')->selectRaw('SUM(l.debit) - SUM(l.credit) AS s')->value('s');
        $this->assertEqualsWithDelta(0, $beban, 0.001);

        // Kembali "tersimpan": penandaannya bisa diganti / dilepas.
        $this->deleteJson("/api/reconciliation/{$run}/lines/{$lineId}/penyesuaian")->assertOk();
    }

    public function test_selesai_meng_approve_pasangan_yang_tersisa(): void
    {
        $run = $this->buatRun($this->mandiri, '2026-07');
        $this->barisKoran($run, '2026-07-31', 'keluar', 6500);
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $run)->value('id');
        $this->postJson("/api/reconciliation/{$run}/lines/{$lineId}/penyesuaian", [
            'vihara_id' => $this->vvg->id,
            'account_code' => '6200',
        ])->assertOk();

        $this->saldoKoran($run, -6500);
        $this->postJson("/api/reconciliation/{$run}/complete", [])->assertOk();
        $this->assertNotNull(DB::table('bank_statement_lines')->where('id', $lineId)->value('approved_at'));
        $this->assertSame(1, DB::table('journal_entries')->where('reference_type', 'penyesuaian_rekon')->count());
        // Run selesai → tidak bisa dibatalkan lagi.
        $this->postJson("/api/reconciliation/{$run}/batal-approve", ['line_id' => $lineId, 'alasan' => 'Terlambat'])->assertStatus(422);
    }
}
