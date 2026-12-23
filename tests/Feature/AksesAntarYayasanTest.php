<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\Penerimaan;
use App\Models\PettyCashMovement;
use App\Models\User;
use App\Models\ViharaBankAccount;
use App\Services\ViharaScopeService;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Akun tingkat yayasan hanya boleh menyentuh data yayasannya sendiri, juga
 * lewat id langsung. Rekonsiliasi disimpan tanpa vihara (tingkat yayasan),
 * jadi pemiliknya ditentukan dari rekening banknya.
 *
 * Jalankan dengan DB tes: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class AksesAntarYayasanTest extends TestCase
{
    use RefreshDatabase;

    private Entity $lain;

    private User $global;

    private User $pemilik;

    private User $asing;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.mode_latihan' => true]);
        $this->seed([
            BaselineEntityCoaSeeder::class,
            ViharaSeeder::class,
            TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class,
            RbacSeeder::class,
        ]);
        $this->global = User::where('email', 'admin@vihara.test')->firstOrFail();
        $this->asing = User::where('email', 'yayasan@ydi.test')->firstOrFail();
        $this->lain = Entity::create(['code' => 'YP', 'legal_name' => 'Yayasan Pariyatti', 'active' => true]);
        $this->pemilik = User::factory()->create();
        $this->pemilik->forceFill(['scope_type' => User::SCOPE_ENTITY, 'entity_id' => $this->lain->id, 'active' => true])->save();
        $this->pemilik->assignRole('admin_yayasan');
    }

    /** @return array{0: int, 1: int} [run, baris koran] milik yayasan $lain */
    private function runYayasanLain(): array
    {
        $rek = ViharaBankAccount::create([
            'entity_id' => $this->lain->id, 'bank_name' => 'Bank BCA', 'account_number' => '0099123456',
            'account_name' => 'Pariyatti', 'coa_account_code' => '1130', 'type' => 'bank', 'active' => true,
        ]);
        Sanctum::actingAs($this->global);
        $run = (int) $this->postJson('/api/reconciliation', [
            'bank_account_id' => $rek->id, 'period_month' => '2026-07',
        ])->assertStatus(201)->json('id');
        $this->postJson("/api/reconciliation/{$run}/lines", [
            'date' => '2026-07-10', 'description' => 'Mutasi uji', 'direction' => 'masuk', 'amount' => 1000,
        ])->assertSuccessful();

        return [$run, (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $run)->value('id')];
    }

    /**
     * Semua endpoint per run, diambil dari daftar rute supaya endpoint baru
     * otomatis ikut diuji. Yang menghapus ditaruh terakhir.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function endpointPerRun(int $run, int $line): array
    {
        return collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => str_contains($r->uri(), 'reconciliation/{reconciliation}'))
            ->map(fn ($r) => [
                $r->methods()[0],
                '/'.str_replace(['{reconciliation}', '{line}'], [$run, $line], $r->uri()).'?jenis=cocok&line_id='.$line,
            ])
            ->sortBy(fn ($r) => $r[0] === 'DELETE' ? 1000 - strlen($r[1]) : 0)
            ->values()->all();
    }

    public function test_rekonsiliasi_yayasan_lain_ditolak_di_semua_endpoint(): void
    {
        [$run, $line] = $this->runYayasanLain();
        $potret = fn () => [
            (array) DB::table('reconciliation_runs')->find($run),
            (array) DB::table('bank_statement_lines')->find($line),
        ];
        $sebelum = $potret();
        Sanctum::actingAs($this->asing);

        $endpoint = $this->endpointPerRun($run, $line);
        $this->assertGreaterThanOrEqual(17, count($endpoint));
        $lolos = [];
        foreach ($endpoint as [$metode, $url]) {
            $res = $this->json($metode, $url);
            // Pesannya harus dari pengecekan yayasan, bukan karena rolenya kurang.
            if ($res->getStatusCode() !== 403 || ! str_contains((string) $res->json('message'), 'akses ke yayasan')) {
                $lolos[] = "{$metode} {$url} → {$res->getStatusCode()}";
            }
        }

        $this->assertSame([], $lolos);
        $this->assertEquals($sebelum, $potret());
    }

    public function test_yayasan_pemilik_dan_global_tetap_bisa(): void
    {
        foreach ([$this->pemilik, $this->global] as $i => $user) {
            if ($i > 0) {
                ViharaBankAccount::where('account_number', '0099123456')->delete();
            }
            [$run, $line] = $this->runYayasanLain();
            Sanctum::actingAs($user);
            $this->getJson("/api/reconciliation/{$run}")->assertOk();
            foreach ($this->endpointPerRun($run, $line) as [$metode, $url]) {
                $this->assertNotSame(403, $this->json($metode, $url)->getStatusCode(), "{$metode} {$url}");
            }
            $this->assertSame(0, DB::table('reconciliation_runs')->where('id', $run)->count());
        }
    }

    public function test_baris_jurnal_pusat_yayasan_lain_tidak_bisa_ditandai(): void
    {
        $jurnal = JournalEntry::create([
            'entity_id' => $this->lain->id, 'vihara_id' => null, 'entry_date' => '2026-07-10',
            'reference_type' => 'manual', 'description' => 'Jurnal pusat', 'total_debit' => 1000, 'total_credit' => 1000,
            'status' => 'posted', 'posted_at' => now(),
        ]);
        $baris = $jurnal->lines()->create(['account_code' => '1130', 'debit' => 1000, 'credit' => 0]);
        $url = "/api/cash/journal-lines/{$baris->id}/reconcile";

        Sanctum::actingAs($this->asing);
        $this->patchJson($url, ['reconciled' => true])->assertForbidden();
        $this->assertNull($baris->fresh()->reconciled_at);

        Sanctum::actingAs($this->pemilik);
        $this->patchJson($url, ['reconciled' => true])->assertOk();
    }

    public function test_penerimaan_tanpa_vihara_hanya_untuk_yayasan_pemiliknya(): void
    {
        $p = Penerimaan::create([
            'code' => 'RCV-UJI-1', 'entity_id' => $this->lain->id, 'vihara_id' => null, 'date' => '2026-07-10', 'method' => 'tunai',
            'category' => 'dana_operasional', 'name' => 'Uji', 'amount' => 1000, 'status' => 'draft',
        ]);

        Sanctum::actingAs($this->asing);
        $this->getJson("/api/penerimaan/{$p->id}")->assertForbidden();
        Sanctum::actingAs($this->pemilik);
        $this->getJson("/api/penerimaan/{$p->id}")->assertOk();
    }

    public function test_kas_kecil_tanpa_vihara_hanya_untuk_yayasan_pemiliknya(): void
    {
        $k = PettyCashMovement::create([
            'entity_id' => $this->lain->id, 'vihara_id' => null, 'type' => 'refill',
            'cash_account_code' => '1110', 'counterpart_account_code' => '1120',
            'movement_date' => '2026-07-10', 'amount' => 1000, 'status' => 'posted', 'description' => 'Uji',
        ]);

        Sanctum::actingAs($this->asing);
        $this->getJson("/api/petty-cash/{$k->id}")->assertForbidden();
        Sanctum::actingAs($this->pemilik);
        $this->getJson("/api/petty-cash/{$k->id}")->assertOk();
    }

    public function test_pemilik_tidak_diketahui_hanya_untuk_global(): void
    {
        $permintaan = function (User $u): Request {
            $r = Request::create('/');
            $r->setUserResolver(fn () => $u);

            return $r;
        };
        ViharaScopeService::guardRecord($permintaan($this->global), null);

        $this->expectException(HttpException::class);
        ViharaScopeService::guardRecord($permintaan($this->pemilik), null);
    }
}
