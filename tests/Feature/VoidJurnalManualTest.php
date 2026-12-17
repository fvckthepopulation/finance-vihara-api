<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vihara;
use App\Services\RekeningJurnal;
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
 * Membatalkan jurnal manual (VoidService) harus netral di semua angka: jurnal
 * asli + pembaliknya saling meniadakan, persis seperti jurnal itu tidak pernah
 * ada.
 */
class VoidJurnalManualTest extends TestCase
{
    use RefreshDatabase;

    private Vihara $vvg;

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
    }

    private function jurnal(array $lines): int
    {
        return (int) $this->postJson('/api/journal-entries', [
            'entity_id' => $this->vvg->entity_id,
            'vihara_id' => $this->vvg->id,
            'entry_date' => '2026-07-10',
            'description' => 'Uji jurnal manual',
            'posting' => true,
            'lines' => $lines,
        ])->assertStatus(201)->json('id');
    }

    /** @return array<string, mixed> */
    private function potret(): array
    {
        $tb = $this->getJson('/api/reports/trial-balance?as_of=2026-07-31')->assertOk()->json();
        $isak = $this->getJson("/api/laporan/isak35?period=month&year=2026&month=7&vihara_id={$this->vvg->id}")->assertOk()->json();
        $piutang = $this->getJson('/api/reconciliation/pg-clearing?period=2026-07')->assertOk()->json();

        // Neraca saldo: saldo per akun (kolom debit/kredit bruto memang ikut
        // memuat jurnal asli + pembaliknya).
        $saldo = [];
        foreach ($tb['rows'] ?? $tb['accounts'] ?? $tb as $r) {
            if (is_array($r) && isset($r['code']) && (float) $r['balance'] != 0.0) {
                $saldo[$r['code']] = (float) $r['balance'];
            }
        }

        return [
            'tb' => $saldo,
            'isak35' => $isak,
            'piutang_km' => $piutang['saldo'] ?? $piutang['summary'] ?? $piutang,
            'rekening' => RekeningJurnal::saldoPerRekening('2026-07-31'),
        ];
    }

    public function test_jurnal_manual_yang_dibatalkan_netral_di_semua_laporan(): void
    {
        $bank = (int) DB::table('vihara_bank_accounts')->where('coa_account_code', '1120')->value('id');
        $this->jurnal([
            ['account_code' => '1120', 'debit' => 5000000, 'credit' => 0, 'bank_account_id' => $bank],
            ['account_code' => '4310', 'debit' => 0, 'credit' => 5000000],
        ]);
        $sebelum = $this->potret();

        $id = $this->jurnal([
            ['account_code' => '1160', 'debit' => 750000, 'credit' => 0],
            ['account_code' => '1120', 'debit' => 0, 'credit' => 750000, 'bank_account_id' => $bank],
        ]);
        $this->assertNotEquals($sebelum['rekening'], RekeningJurnal::saldoPerRekening('2026-07-31'));

        $this->postJson("/api/journal-entries/{$id}/void", ['reason' => 'Salah input'])->assertOk();

        $sesudah = $this->potret();
        $this->assertEquals($sebelum['tb'], $sesudah['tb'], 'neraca saldo');
        $this->assertEquals($sebelum['isak35'], $sesudah['isak35'], 'laporan ISAK 35');
        $this->assertEquals($sebelum['piutang_km'], $sesudah['piutang_km'], 'saldo piutang KalyanaMitta');
        $this->assertEquals($sebelum['rekening'], $sesudah['rekening'], 'saldo per rekening');

        // Pembaliknya tercatat di rekening yang sama dengan aslinya.
        $pembalik = (int) DB::table('journal_entries')->where('id', $id)->value('void_journal_entry_id');
        $this->assertSame($bank, (int) DB::table('journal_lines')
            ->where('journal_entry_id', $pembalik)->where('account_code', '1120')->value('bank_account_id'));
    }
}
