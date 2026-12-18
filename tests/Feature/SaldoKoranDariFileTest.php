<?php

namespace Tests\Feature;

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
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Saldo akhir rekening koran diambil dari file yang diunggah (kolom Saldo per
 * baris atau baris "Saldo Akhir"), tidak diketik. Nomor rekening di kepala
 * file harus rekening yang direkonsiliasi.
 *
 * Jalankan dengan DB tes: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class SaldoKoranDariFileTest extends TestCase
{
    use RefreshDatabase;

    private ViharaBankAccount $bca;

    private ViharaBankAccount $mandiri;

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
        $this->bca = ViharaBankAccount::where('account_number', '6280-3488-88')->firstOrFail();
        $this->mandiri = ViharaBankAccount::where('account_number', '1570-0122-5555-4')->firstOrFail();
    }

    private function buatRun(ViharaBankAccount $rek, string $bulan = '2026-07'): int
    {
        return (int) $this->postJson('/api/reconciliation', [
            'bank_account_id' => $rek->id,
            'period_month' => $bulan,
        ])->assertStatus(201)->json('id');
    }

    private function unggah(int $run, string $isi, string $nama = 'koran.csv')
    {
        return $this->post("/api/reconciliation/{$run}/import", [
            'file' => UploadedFile::fake()->createWithContent($nama, $isi),
        ], ['Accept' => 'application/json']);
    }

    /** Ekspor BCA: kepala berisi nomor rekening, kolom Saldo, ringkasan di bawah. */
    private function koranBca(string $nomor = '6280348888'): string
    {
        return implode("\n", [
            "No. rekening : {$nomor}",
            'Nama : YAYASAN UJI',
            'Periode : 01/07/2026 - 05/08/2026',
            'Tanggal,Keterangan,Cabang,Mutasi,CR/DB,Saldo',
            '05/07/2026,TRSF CR UMAT A,0000,"500,000.00",CR,"1,500,000.00"',
            '20/07/2026,BIAYA ADM,0000,"6,500.00",DB,"1,493,500.00"',
            '31/07/2026,BUNGA,0000,"1,200.00",CR,"1,494,700.00"',
            '03/08/2026,TRSF CR UMAT B,0000,"100,000.00",CR,"1,594,700.00"',
            'Saldo Awal,,,"1,000,000.00"',
            'Mutasi Kredit,,,"601,200.00"',
            'Mutasi Debet,,,"6,500.00"',
            'Saldo Akhir,,,"1,594,700.00"',
        ]);
    }

    public function test_saldo_akhir_diambil_dari_mutasi_terakhir_di_periode(): void
    {
        $run = $this->buatRun($this->bca);

        $this->unggah($run, $this->koranBca(), 'BCA-Juli.csv')->assertOk()
            ->assertJsonPath('imported', 3)
            ->assertJsonPath('skipped_out_of_period', 1)
            ->assertJsonPath('saldo_koran.saldo_akhir', '1494700.00')
            ->assertJsonPath('saldo_koran.tanggal', '2026-07-31')
            ->assertJsonPath('saldo_koran.file', 'BCA-Juli.csv')
            ->assertJsonPath('peringatan', null);

        $this->getJson("/api/reconciliation/{$run}")->assertOk()
            ->assertJsonPath('run.bank_closing_balance', '1494700.00')
            ->assertJsonPath('run.bank_opening_balance', '1000000.00')
            ->assertJsonPath('run.bank_balance_date', '2026-07-31');
    }

    public function test_nomor_rekening_di_file_harus_rekening_yang_direkonsiliasi(): void
    {
        $run = $this->buatRun($this->bca);

        $this->unggah($run, $this->koranBca('1570012255554'))->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, '1570012255554'));
        $this->assertSame(0, DB::table('bank_statement_lines')->count());
        $this->assertNull(DB::table('reconciliation_runs')->where('id', $run)->value('bank_closing_balance'));
    }

    public function test_mutasi_terbaru_lebih_dulu_tetap_terbaca_benar(): void
    {
        $run = $this->buatRun($this->mandiri);
        $isi = implode("\n", [
            'Tanggal,Keterangan,Debet,Kredit,Saldo',
            '28/07/2026,TRANSFER KELUAR,"50.000,00",,"1.050.000,00"',
            '10/07/2026,SETORAN,,"100.000,00","1.100.000,00"',
            '02/07/2026,SALDO PINDAHAN,,"1.000.000,00","1.000.000,00"',
        ]);

        $this->unggah($run, $isi)->assertOk()
            ->assertJsonPath('saldo_koran.saldo_akhir', '1050000.00')
            ->assertJsonPath('saldo_koran.tanggal', '2026-07-28')
            ->assertJsonPath('peringatan', null);
        $this->assertSame('0.00', (string) DB::table('reconciliation_runs')->where('id', $run)->value('bank_opening_balance'));
    }

    public function test_hanya_baris_saldo_akhir_tanpa_kolom_saldo(): void
    {
        $run = $this->buatRun($this->bca);
        $isi = implode("\n", [
            'Tanggal,Keterangan,Mutasi,CR/DB',
            '2026-07-05,TRSF CR UMAT,500000.00,CR',
            '"Saldo Awal : 1.000.000,00"',
            '"Saldo Akhir : 1.500.000,00"',
        ]);

        $this->unggah($run, $isi)->assertOk()
            ->assertJsonPath('saldo_koran.saldo_akhir', '1500000.00')
            ->assertJsonPath('peringatan', null);
    }

    public function test_file_tanpa_saldo_tidak_bisa_menyelesaikan(): void
    {
        $run = $this->buatRun($this->bca);
        $isi = "Tanggal,Keterangan,Mutasi,CR/DB\n2026-07-05,TRSF CR UMAT,500000.00,CR";

        $this->unggah($run, $isi)->assertOk()
            ->assertJsonPath('saldo_koran.saldo_akhir', null)
            ->assertJsonPath('peringatan', fn ($p) => str_contains((string) $p, 'tidak memuat saldo'));

        $this->postJson("/api/reconciliation/{$run}/complete", ['bank_closing_balance' => 500000])
            ->assertStatus(422)->assertJsonValidationErrors('bank_closing_balance');

        // Unggah ulang file yang memuat saldo: barisnya sudah ada, saldonya
        // tetap terbaca.
        $isi = "Tanggal,Keterangan,Mutasi,CR/DB,Saldo\n2026-07-05,TRSF CR UMAT,500000.00,CR,1500000.00";
        $this->unggah($run, $isi)->assertOk()
            ->assertJsonPath('imported', 0)
            ->assertJsonPath('skipped_duplicates', 1)
            ->assertJsonPath('saldo_koran.saldo_akhir', '1500000.00');
    }

    public function test_file_lebih_lama_tidak_menimpa_saldo_yang_lebih_baru(): void
    {
        $run = $this->buatRun($this->bca);
        $this->unggah($run, $this->koranBca(), 'lengkap.csv')->assertOk();

        $isi = "Tanggal,Keterangan,Mutasi,CR/DB,Saldo\n05/07/2026,TRSF CR UMAT A,\"500,000.00\",CR,\"1,500,000.00\"";
        $this->unggah($run, $isi, 'awal-bulan.csv')->assertOk()
            ->assertJsonPath('saldo_koran.saldo_akhir', '1494700.00')
            ->assertJsonPath('saldo_koran.file', 'lengkap.csv');
    }

    public function test_saldo_tidak_bersambung_diberi_peringatan(): void
    {
        $run = $this->buatRun($this->bca);
        $isi = implode("\n", [
            'Tanggal,Keterangan,Mutasi,CR/DB,Saldo',
            '05/07/2026,TRSF CR UMAT A,"500,000.00",CR,"1,500,000.00"',
            '20/07/2026,TRSF CR UMAT B,"100,000.00",CR,"1,700,000.00"',
        ]);

        $this->unggah($run, $isi)->assertOk()
            ->assertJsonPath('saldo_koran.saldo_akhir', '1700000.00')
            ->assertJsonPath('peringatan', fn ($p) => str_contains((string) $p, 'tidak bersambung'));
    }
}
