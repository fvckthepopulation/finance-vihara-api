<?php

namespace Tests\Feature;

use App\Models\KmRekonOutbox;
use App\Models\KmSettlement;
use App\Models\User;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Kabar "settlement KM sudah direkon" dikirim ke KM API saat rekonsiliasi
 * bank yang mencocokkan transfernya diselesaikan, supaya donasinya tampil
 * Selesai di aplikasi KM. Dikirim lewat antrean (km_rekon_outbox); gagal
 * kirim tidak pernah menggagalkan rekonsiliasi.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class KmRekonFeedbackTest extends TestCase
{
    use RefreshDatabase;

    /** Payload selesai rekon untuk test yang tidak menguji saldo akhir. */
    private const SELESAI = ['bank_closing_balance' => 0, 'konfirmasi_selisih' => true, 'notes' => 'uji'];

    private const WEBHOOK_TOKEN = 'test-km-webhook-token';

    private const KM_URL = 'https://km.test';

    private const KM_TOKEN = 'token-ke-km';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.km.webhook_token' => self::WEBHOOK_TOKEN,
            'services.km_api.url' => self::KM_URL,
            'services.km_api.token' => self::KM_TOKEN,
            'services.km_api.recon_feedback_enabled' => true,
        ]);
        $this->seed([
            BaselineEntityCoaSeeder::class,
            ViharaSeeder::class,
            TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class,
            RbacSeeder::class,
        ]);
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.self::WEBHOOK_TOKEN, 'Accept' => 'application/json'];
    }

    /** Dua donasi + settlement GRP-26120001, lalu rekon yang mencocokkan transfernya (belum selesai). */
    private function settlementSiapRekon(): array
    {
        foreach ([[123, 'KM-DON-1', 500000], [124, 'KM-DON-2', 250000]] as [$id, $ref, $amount]) {
            $this->postJson('/api/webhooks/km/donations/paid', ['donation' => [
                'km_donation_id' => $id, 'ref' => $ref, 'vihara_code' => 'VVG',
                'category' => 'dana_bhikkhu', 'name' => 'Dana Catupacaya', 'donor_name' => 'Umat',
                'amount' => $amount, 'paid_at' => '2026-07-15T08:00:00+07:00',
            ]], $this->headers())->assertSuccessful();
        }
        $res = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-26120001', 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => 750000, 'komisi' => 10000, 'net' => 740000,
            'settled_at' => '2026-07-15T17:00:00+07:00', 'km_donation_ids' => [124, 123],
        ]], $this->headers())->assertStatus(201);
        $settlement = KmSettlement::findOrFail($res->json('settlement_id'));

        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
        $run = $this->postJson('/api/reconciliation', [
            'bank_account_id' => $settlement->bank_account_id, 'period_month' => '2026-07',
        ])->assertStatus(201)->json();
        $runId = $run['id'] ?? $run['data']['id'];
        $this->postJson("/api/reconciliation/{$runId}/lines", [
            'date' => '2026-07-16', 'description' => 'TRSF CR GRP-26120001 KALYANAMITTA',
            'direction' => 'masuk', 'amount' => 740000,
        ])->assertSuccessful();
        $this->postJson("/api/reconciliation/{$runId}/apply-matches")->assertSuccessful();

        return [$settlement, $runId];
    }

    public function test_rekon_selesai_mengirim_kabar_ke_km(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['matched' => 2, 'unknown' => [], 'orders_completed' => 2])]);
        [$settlement, $runId] = $this->settlementSiapRekon();

        // Baru dicocokkan (belum selesai) → belum ada kabar.
        Http::assertNothingSent();
        $this->assertSame(0, KmRekonOutbox::count());

        $this->postJson("/api/reconciliation/{$runId}/complete", self::SELESAI)->assertSuccessful();

        Http::assertSent(function (Request $r) {
            return $r->url() === self::KM_URL.'/api/v1/vihara-finance/donations/reconciled'
                && $r->hasHeader('Authorization', 'Bearer '.self::KM_TOKEN)
                && $r['ref'] === 'GRP-26120001'
                && $r['km_donation_ids'] === [123, 124]
                && $r['reconciled_at'] === '2026-07-16';
        });
        $row = KmRekonOutbox::firstOrFail();
        $this->assertSame($settlement->id, $row->km_settlement_id);
        $this->assertSame('sent', $row->status);
        $this->assertNotNull($row->sent_at);
        $this->assertSame(2, $row->last_response['orders_completed']);
    }

    public function test_saklar_mati_kabar_hanya_diantrekan(): void
    {
        config(['services.km_api.recon_feedback_enabled' => false]);
        Http::fake();
        [, $runId] = $this->settlementSiapRekon();

        $this->postJson("/api/reconciliation/{$runId}/complete", self::SELESAI)->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('pending', KmRekonOutbox::firstOrFail()->status);

        // Command juga tidak mengirim selama saklar mati.
        $this->artisan('km:kirim-kabar-rekon')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_km_gagal_rekon_tetap_selesai_dan_dikirim_ulang_command(): void
    {
        Http::fakeSequence(self::KM_URL.'/*')
            ->push(['message' => 'Server Error'], 500)
            ->push(['matched' => 2, 'unknown' => [], 'orders_completed' => 2]);
        [$settlement, $runId] = $this->settlementSiapRekon();

        $this->postJson("/api/reconciliation/{$runId}/complete", self::SELESAI)->assertSuccessful();
        $this->assertSame('settled', $settlement->fresh()->status);

        $row = KmRekonOutbox::firstOrFail();
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('500', (string) $row->last_error);

        $this->artisan('km:kirim-kabar-rekon')->assertSuccessful();
        $this->assertSame('sent', $row->fresh()->status);
        $this->assertSame(2, $row->fresh()->attempts);
    }

    public function test_backfill_settlement_lama_yang_sudah_settled(): void
    {
        config(['services.km_api.recon_feedback_enabled' => false]);
        Http::fake();
        [$settlement, $runId] = $this->settlementSiapRekon();
        $this->postJson("/api/reconciliation/{$runId}/complete", self::SELESAI)->assertSuccessful();

        // Seolah settlement ini settled sebelum fitur ada: belum punya antrean.
        KmRekonOutbox::query()->delete();
        config(['services.km_api.recon_feedback_enabled' => true]);
        Http::fake([self::KM_URL.'/*' => Http::response(['matched' => 2, 'unknown' => [], 'orders_completed' => 2])]);

        $this->artisan('km:kirim-kabar-rekon', ['--backfill' => true])->assertSuccessful();
        $this->artisan('km:kirim-kabar-rekon', ['--backfill' => true])->assertSuccessful();

        $this->assertSame(1, KmRekonOutbox::count());
        $this->assertSame('sent', KmRekonOutbox::firstOrFail()->status);
        Http::assertSentCount(1);
        $this->assertSame('settled', $settlement->fresh()->status);
    }

    public function test_settlement_belum_direkon_tidak_ikut_backfill(): void
    {
        Http::fake();
        $this->settlementSiapRekon();

        $this->artisan('km:kirim-kabar-rekon', ['--backfill' => true])->assertSuccessful();

        $this->assertSame(0, KmRekonOutbox::count());
        Http::assertNothingSent();
    }

    public function test_tanpa_url_atau_token_tidak_mengirim(): void
    {
        config(['services.km_api.token' => '']);
        Http::fake();
        [, $runId] = $this->settlementSiapRekon();

        $this->postJson("/api/reconciliation/{$runId}/complete", self::SELESAI)->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('pending', KmRekonOutbox::firstOrFail()->status);
        $this->assertSame(0, DB::table('km_rekon_outbox')->value('attempts'));
    }
}
