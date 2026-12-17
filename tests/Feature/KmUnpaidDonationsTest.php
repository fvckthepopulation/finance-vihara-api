<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vihara;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * GET /api/km/donasi-belum-dibayar — informasi donasi KalyanaMitta yang belum
 * lunas, diambil langsung dari KM API (token tetap di server). Tidak menulis
 * apa pun dan tidak menyentuh penerimaan/jurnal.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class KmUnpaidDonationsTest extends TestCase
{
    use RefreshDatabase;

    private const KM_URL = 'https://km.test';

    private const VVG_ULID = '01HVVGAAAAAAAAAAAAAAAAAAAA';

    private const VBM_ULID = '01HVBMAAAAAAAAAAAAAAAAAAAA';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.km_api.url' => self::KM_URL,
            'services.km_api.token' => 'token-ke-km',
            // Daftar ini tidak bergantung pada saklar kabar rekon.
            'services.km_api.recon_feedback_enabled' => false,
        ]);
        $this->seed([BaselineEntityCoaSeeder::class, ViharaSeeder::class, RbacSeeder::class]);
        Vihara::where('code', 'VVG')->update(['km_ulid' => self::VVG_ULID]);
        Vihara::where('code', 'VBM')->update(['km_ulid' => self::VBM_ULID]);
    }

    private function login(string $email): void
    {
        Sanctum::actingAs(User::where('email', $email)->firstOrFail());
    }

    private function kmResponse(): array
    {
        return [
            'data' => [[
                'order_number' => 'ORD-2026-000101', 'ordered_at' => '2026-12-17T11:00:00+07:00',
                'donor_name' => 'Budi', 'program' => 'Dana Makan Sangha', 'amount' => 100000,
                'status' => 'unpaid', 'org_ulid' => self::VVG_ULID,
            ]],
            'summary' => ['count' => 1, 'total_amount' => 100000, 'by_status' => [
                'unpaid' => ['count' => 1, 'amount' => 100000],
                'expired' => ['count' => 0, 'amount' => 0],
                'cancelled' => ['count' => 0, 'amount' => 0],
            ]],
            'programs' => ['Dana Makan Sangha'],
            'meta' => ['page' => 1, 'per_page' => 25, 'total' => 1, 'last_page' => 1],
        ];
    }

    public function test_meneruskan_filter_ke_km_dan_memberi_nama_vihara(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response($this->kmResponse())]);
        $this->login('bendahara@vvg.test');

        $res = $this->getJson('/api/km/donasi-belum-dibayar?mode=bulan&year=2026&month=12&status=unpaid&program=Dana%20Makan%20Sangha&q=budi&page=2')
            ->assertOk();

        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return str_starts_with($r->url(), self::KM_URL.'/api/v1/vihara-finance/donations?')
                && $r->hasHeader('Authorization', 'Bearer token-ke-km')
                && $q['org_ulids'] === [self::VVG_ULID]
                && $q['from'] === '2026-12-01' && $q['to'] === '2026-12-31'
                && $q['status'] === 'unpaid' && $q['program'] === 'Dana Makan Sangha'
                && $q['q'] === 'budi' && $q['page'] === '2';
        });
        $res->assertJsonPath('data.0.vihara_name', Vihara::where('code', 'VVG')->value('name'))
            ->assertJsonPath('summary.total_amount', 100000)
            ->assertJsonPath('programs', ['Dana Makan Sangha']);
    }

    public function test_hanya_vihara_yang_menjadi_hak_user(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response($this->kmResponse())]);
        $this->login('bendahara@vvg.test');

        // Meminta vihara lain ditolak.
        $vbm = Vihara::where('code', 'VBM')->value('id');
        $this->getJson("/api/km/donasi-belum-dibayar?vihara_id={$vbm}")->assertForbidden();

        // Tanpa vihara_id: hanya ULID vihara miliknya.
        $this->getJson('/api/km/donasi-belum-dibayar')->assertOk();
        Http::assertSent(function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['org_ulids'] === [self::VVG_ULID];
        });
    }

    public function test_vihara_belum_tertaut_km_tidak_memanggil_km(): void
    {
        Http::fake();
        Vihara::query()->update(['km_ulid' => null]);
        $this->login('bendahara@vvg.test');

        $this->getJson('/api/km/donasi-belum-dibayar')->assertOk()
            ->assertJsonPath('linked', false)
            ->assertJsonPath('data', []);
        Http::assertNothingSent();
    }

    public function test_km_mati_pesan_jelas(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['message' => 'down'], 500)]);
        $this->login('bendahara@vvg.test');

        $this->getJson('/api/km/donasi-belum-dibayar')->assertStatus(502)
            ->assertJsonPath('message', 'Data KalyanaMitta sedang tidak bisa dimuat.');
    }

    public function test_km_belum_dikonfigurasi(): void
    {
        config(['services.km_api.token' => '']);
        Http::fake();
        $this->login('bendahara@vvg.test');

        $this->getJson('/api/km/donasi-belum-dibayar')->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_butuh_login(): void
    {
        $this->getJson('/api/km/donasi-belum-dibayar')->assertUnauthorized();
    }
}
