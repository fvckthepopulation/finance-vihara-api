<?php

namespace Tests\Feature;

use App\Models\JournalEntry;
use App\Models\KmDonation;
use App\Models\KmSettlement;
use App\Models\Pembayaran;
use App\Models\Penerimaan;
use App\Models\User;
use App\Models\Vihara;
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
 * Webhook KM Finance (Phase 7) + settlement lewat rekonsiliasi bank.
 *
 * Migrasinya khusus Postgres, jadi jalankan dengan DB tes terpisah, mis.
 * DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test php artisan test.
 * JANGAN arahkan ke DB dev — RefreshDatabase mengosongkannya.
 */
class KmWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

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

    private function loginAdmin(): void
    {
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
    }

    private function saldo1160(): float
    {
        return (float) DB::table('journal_lines')->where('account_code', '1160')
            ->selectRaw('COALESCE(SUM(debit - credit),0) s')->value('s');
    }

    /** Rekonsiliasi rekening tujuan settlement + satu baris koran uang masuk. */
    private function runDenganBarisKoran(KmSettlement $settlement, string $berita, float $nominal, string $tanggal = '2026-07-16'): array
    {
        $this->loginAdmin();
        $run = $this->postJson('/api/reconciliation', [
            'bank_account_id' => $settlement->bank_account_id,
            'period_month' => substr($tanggal, 0, 7),
        ])->assertStatus(201)->json();
        $runId = $run['id'] ?? $run['data']['id'];

        $this->postJson("/api/reconciliation/{$runId}/lines", [
            'date' => $tanggal,
            'description' => $berita,
            'direction' => 'masuk',
            'amount' => $nominal,
        ])->assertSuccessful();

        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->max('id');

        return [$runId, $lineId];
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer ' . self::TOKEN, 'Accept' => 'application/json'];
    }

    private function donationPayload(array $overrides = []): array
    {
        return ['donation' => array_merge([
            'km_donation_id' => 123,
            'ref' => 'KM-DON-26071501',
            'vihara_code' => 'VVG',
            'category' => 'dana_bhikkhu',
            'name' => 'Dana Catupacaya',
            'donor_name' => 'Bpk. Surya',
            'amount' => 500000,
            'paid_at' => '2026-07-15T08:00:00+07:00',
        ], $overrides)];
    }

    // ------------------------------------------------------------------
    // Auth
    // ------------------------------------------------------------------

    public function test_webhook_requires_valid_bearer_token(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload())
            ->assertStatus(401);

        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), [
            'Authorization' => 'Bearer wrong-token',
        ])->assertStatus(401);

        $this->postJson('/api/webhooks/km/settlements', [], [
            'Authorization' => 'Bearer wrong-token',
        ])->assertStatus(401);

        $this->assertSame(0, KmDonation::count());
    }

    // ------------------------------------------------------------------
    // Happy path: paid → settled lifecycle
    // ------------------------------------------------------------------

    public function test_paid_to_settled_lifecycle_posts_correct_journals(): void
    {
        // 1. Donasi paid — dana_bhikkhu, nama terdaftar di master.
        $res = $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201)
            ->assertJson(['km_donation_id' => 123, 'name_matched' => true]);

        $penerimaan = Penerimaan::findOrFail($res->json('penerimaan_id'));
        $this->assertSame('posted', $penerimaan->status);
        $this->assertSame('auto_credit', $penerimaan->method);
        $this->assertSame('1160', $penerimaan->destination_account_code);
        // COA v2: donasi via KM dengan pembatasan (dana_bhikkhu) → 4120.
        $this->assertSame('4120', $penerimaan->credit_account_code);
        $this->assertSame('Dana Catupacaya', $penerimaan->name);
        $this->assertSame('KM-DON-26071501', $penerimaan->reference);
        $this->assertNull($penerimaan->created_by_user_id);
        $this->assertNull($penerimaan->posted_by_user_id);

        // JE donasi: Dr 1160 / Kr 4120 sebesar 500.000.
        $je = JournalEntry::with('lines')->findOrFail($res->json('journal_entry_id'));
        $this->assertSame('posted', $je->status);
        $this->assertNotNull($je->vihara_id);
        $lines = $je->lines->keyBy('account_code');
        $this->assertEqualsWithDelta(500000, (float) $lines['1160']->debit, 0.001);
        $this->assertEqualsWithDelta(500000, (float) $lines['4120']->credit, 0.001);

        // 2. Donasi kedua — nama TIDAK terdaftar → tetap diterima, name_matched false.
        $res2 = $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 124,
            'ref' => 'KM-DON-26071502',
            'category' => 'dana_operasional',
            'name' => 'Donasi QRIS Random',
            'amount' => 250000,
        ]), $this->headers())
            ->assertStatus(201)
            ->assertJson(['name_matched' => false]);

        $p2 = Penerimaan::findOrFail($res2->json('penerimaan_id'));
        $this->assertNull($p2->name, 'Nama tak terdaftar tidak boleh masuk penerimaan.name');
        $this->assertSame('Donasi QRIS Random', KmDonation::where('km_donation_id', 124)->value('name'));

        // 3. KM settle kedua donasi: gross 750.000, komisi 10.000, net 740.000.
        $res3 = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-01',
            'vihara_code' => 'VVG',
            'bank_account_number' => '6280-3488-88',
            'gross' => 750000,
            'komisi' => 10000,
            'net' => 740000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123, 124],
        ]], $this->headers())
            ->assertStatus(201)
            ->assertJson([
                'status' => 'menunggu_rekon',
                'donations_ditransfer' => 2,
                'bank_matched' => true,
                'journal_entry_id' => null,
                'komisi_pembayaran_id' => null,
            ]);

        // Belum ada jurnal: uang belum terlihat di rekening koran vihara.
        $settlement = KmSettlement::findOrFail($res3->json('settlement_id'));
        $this->assertSame('menunggu_rekon', $settlement->status);
        $this->assertSame(2, $settlement->donations()->count());
        $this->assertSame(2, KmDonation::where('status', 'ditransfer')->count());
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(2, JournalEntry::count());
        $this->assertEqualsWithDelta(750000, $this->saldo1160(), 0.001);

        // 4. Rekening koran: berita memuat kode group (format bank berbeda).
        [$runId, $lineId] = $this->runDenganBarisKoran($settlement, 'TRSF E-BANKING CR km stl 260715 vvg 01 KALYANAMITTA', 740000);

        $this->postJson("/api/reconciliation/{$runId}/apply-matches")->assertSuccessful();
        $line = DB::table('bank_statement_lines')->find($lineId);
        $this->assertSame('km_settlement', $line->matched_type);
        $this->assertSame($settlement->id, (int) $line->matched_id);

        // Dicocokkan saja belum menjurnal — masih bisa dibatalkan.
        $this->assertSame(2, JournalEntry::count());
        $this->assertSame('menunggu_rekon', $settlement->fresh()->status);

        // 5. Rekonsiliasi diselesaikan → jurnal komisi + uang masuk, donasi settled.
        $this->postJson("/api/reconciliation/{$runId}/complete", [])->assertSuccessful();

        $settlement->refresh();
        $this->assertSame('settled', $settlement->status);
        $this->assertSame($lineId, (int) $settlement->bank_statement_line_id);
        $this->assertNotNull($settlement->reconciled_at);

        // JE komisi: Dr 7140 / Kr 1160 (10.000) via pembayaran komisi_platform.
        $pembayaran = Pembayaran::findOrFail($settlement->komisi_pembayaran_id);
        $this->assertSame('komisi_platform', $pembayaran->category);
        $this->assertSame('posted', $pembayaran->status);
        $this->assertSame('KalyanaMitta', $pembayaran->payee_name);
        $komisiLines = $pembayaran->journalEntry->lines->keyBy('account_code');
        $this->assertEqualsWithDelta(10000, (float) $komisiLines['7140']->debit, 0.001);
        $this->assertEqualsWithDelta(10000, (float) $komisiLines['1160']->credit, 0.001);

        // JE uang masuk: Dr 1130 / Kr 1160 (740.000), bertanggal rekening koran.
        $netJe = JournalEntry::with('lines')->findOrFail($settlement->journal_entry_id);
        $this->assertSame('km_settlement', $netJe->reference_type);
        $this->assertSame('2026-07-16', $netJe->entry_date->toDateString());
        $netLines = $netJe->lines->keyBy('account_code');
        $this->assertEqualsWithDelta(740000, (float) $netLines['1130']->debit, 0.001);
        $this->assertEqualsWithDelta(740000, (float) $netLines['1160']->credit, 0.001);

        $this->assertSame(2, KmDonation::where('status', 'settled')->count());
        $this->assertNotNull(KmDonation::where('km_donation_id', 123)->value('settled_at'));

        // Saldo 1160: 750.000 masuk − 10.000 komisi − 740.000 net = 0.
        $this->assertEqualsWithDelta(0, $this->saldo1160(), 0.001);
    }

    public function test_settlement_without_group_code_is_not_auto_matched(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())->assertStatus(201);
        $res = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-07',
            'vihara_code' => 'VVG',
            'bank_account_number' => '6280-3488-88',
            'gross' => 500000, 'komisi' => 5000, 'net' => 495000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())->assertStatus(201);
        $settlement = KmSettlement::findOrFail($res->json('settlement_id'));

        // Nominal & tanggal pas, tapi berita tanpa kode group → tidak dicocokkan otomatis.
        [$runId, $lineId] = $this->runDenganBarisKoran($settlement, 'TRSF KALYANAMITTA', 495000, '2026-07-15');
        $this->postJson("/api/reconciliation/{$runId}/apply-matches")->assertSuccessful();
        $this->assertNull(DB::table('bank_statement_lines')->where('id', $lineId)->value('matched_type'));

        // Match manual dengan nominal berbeda ditolak.
        DB::table('bank_statement_lines')->where('id', $lineId)->update(['debit' => 490000]);
        $this->postJson("/api/reconciliation/{$runId}/match", [
            'line_id' => $lineId, 'matched_type' => 'km_settlement', 'matched_id' => $settlement->id,
        ])->assertStatus(422);

        // Nominal pas → match manual boleh; dibatalkan sebelum selesai → tanpa jejak.
        DB::table('bank_statement_lines')->where('id', $lineId)->update(['debit' => 495000]);
        $this->postJson("/api/reconciliation/{$runId}/match", [
            'line_id' => $lineId, 'matched_type' => 'km_settlement', 'matched_id' => $settlement->id,
        ])->assertSuccessful();
        $this->postJson("/api/reconciliation/{$runId}/unmatch", ['line_id' => $lineId])->assertSuccessful();
        $this->postJson("/api/reconciliation/{$runId}/complete", [])->assertSuccessful();

        $this->assertSame('menunggu_rekon', $settlement->fresh()->status);
        $this->assertSame('ditransfer', KmDonation::where('km_donation_id', 123)->value('status'));
        $this->assertSame(0, Pembayaran::count());
        $this->assertEqualsWithDelta(500000, $this->saldo1160(), 0.001);
    }

    // ------------------------------------------------------------------
    // Idempotensi
    // ------------------------------------------------------------------

    public function test_repeated_webhooks_are_idempotent(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201);
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(200)
            ->assertJson(['already_processed' => true, 'km_donation_id' => 123]);

        $this->assertSame(1, KmDonation::count());
        $this->assertSame(1, Penerimaan::count());

        $settlementPayload = ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-01',
            'vihara_code' => 'VVG',
            'bank_account_number' => '6280-3488-88',
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]];
        $first = $this->postJson('/api/webhooks/km/settlements', $settlementPayload, $this->headers())
            ->assertStatus(201);
        $this->postJson('/api/webhooks/km/settlements', $settlementPayload, $this->headers())
            ->assertStatus(200)
            ->assertJson([
                'already_processed' => true,
                'settlement_id' => $first->json('settlement_id'),
            ]);

        $this->assertSame(1, KmSettlement::count());
        // Settlement belum berjurnal sampai direkonsiliasi: hanya JE donasi.
        $this->assertSame(0, Pembayaran::count());
        $this->assertSame(1, JournalEntry::count());
    }

    // ------------------------------------------------------------------
    // Validasi 422
    // ------------------------------------------------------------------

    public function test_donation_with_unknown_vihara_is_rejected(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_code' => 'XXX',
        ]), $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['donation.vihara_code']);

        $this->assertSame(0, KmDonation::count());
    }

    public function test_donation_with_invalid_category_is_rejected(): void
    {
        // Suspense tidak boleh dikirim via webhook.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'category' => 'donasi_belum_teridentifikasi',
        ]), $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['donation.category']);

        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'category' => 'bukan_kategori',
        ]), $this->headers())->assertStatus(422);

        $this->assertSame(0, KmDonation::count());
    }

    public function test_settlement_with_gross_mismatch_is_rejected(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201);

        $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-99',
            'vihara_code' => 'VVG',
            'gross' => 999999, // donasi 123 = 500.000
            'komisi' => 5000,
            'net' => 994999,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['settlement.gross']);

        $this->assertSame(0, KmSettlement::count());
        $this->assertSame('paid', KmDonation::where('km_donation_id', 123)->value('status'));
    }

    public function test_settling_an_already_settled_donation_is_rejected(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201);
        $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-01',
            'vihara_code' => 'VVG',
            'gross' => 500000,
            'komisi' => 0,
            'net' => 500000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())
            ->assertStatus(201)
            // Komisi 0 → tidak ada pembayaran komisi.
            ->assertJson(['komisi_pembayaran_id' => null]);

        // Ref BARU yang mencoba settle donasi yang sama → 422 (bukan idempotent hit).
        $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-02',
            'vihara_code' => 'VVG',
            'gross' => 500000,
            'komisi' => 0,
            'net' => 500000,
            'settled_at' => '2026-07-16T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['settlement.km_donation_ids']);

        $this->assertSame(1, KmSettlement::count());
    }

    public function test_settlement_with_unknown_bank_account_falls_back(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201);

        $res = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'KM-STL-260715-VVG-03',
            'vihara_code' => 'VVG',
            'bank_account_number' => '1111-2222-33', // tak ada di master VVG
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())
            ->assertStatus(201)
            ->assertJson(['bank_matched' => false]);

        // Rekening tujuan belum diketahui — ditentukan saat dicocokkan di rekonsiliasi.
        $this->assertNull(KmSettlement::findOrFail($res->json('settlement_id'))->bank_account_id);
    }

    // ------------------------------------------------------------------
    // Vihara dikenali lewat ULID KM (vihara_ulid)
    // ------------------------------------------------------------------

    private const ULID_A = '01KGRXPVEFPF1NHZ37505ZG3RD';
    private const ULID_B = '01KH81NNMBMH94GEB0BRRCMCMA';

    public function test_donation_is_matched_by_km_ulid_and_ignores_km_code(): void
    {
        $vbm = Vihara::where('code', 'VBM')->firstOrFail();
        $vbm->update(['km_ulid' => self::ULID_A]);

        // KM menomori sendiri: kode V-001 di KM bukan VBM, tapi ULID-nya VBM.
        $res = $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A,
            'vihara_code' => 'VVG',
            'vihara_name' => 'Nama di KM boleh beda',
        ]), $this->headers())
            ->assertStatus(201)
            ->assertJson(['vihara_code' => 'VBM', 'vihara_registered' => false]);

        $this->assertSame($vbm->id, KmDonation::firstOrFail()->vihara_id);
        $this->assertSame($vbm->id, Penerimaan::findOrFail($res->json('penerimaan_id'))->vihara_id);
    }

    public function test_unknown_ulid_with_same_code_and_name_links_existing_vihara(): void
    {
        $jumlahVihara = Vihara::count();

        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => strtolower(self::ULID_A),
            'vihara_code' => 'VVG',
            'vihara_name' => 'vihāra  vipassanā giriratana',
        ]), $this->headers())
            ->assertStatus(201)
            ->assertJson(['vihara_code' => 'VVG', 'vihara_registered' => false]);

        $this->assertSame(self::ULID_A, Vihara::where('code', 'VVG')->value('km_ulid'));
        $this->assertSame($jumlahVihara, Vihara::count()); // tak ada vihara baru
    }

    public function test_unknown_ulid_with_same_code_but_other_name_registers_new_vihara(): void
    {
        // Kasus bentrok: "VVG" di KM ternyata organisasi lain.
        $res = $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_B,
            'vihara_code' => 'VVG',
            'vihara_name' => 'Vihāra Dhammacakkhu',
        ]), $this->headers())
            ->assertStatus(201)
            ->assertJson(['vihara_registered' => true]);

        $baru = Vihara::where('km_ulid', self::ULID_B)->firstOrFail();
        $this->assertSame('Vihāra Dhammacakkhu', $baru->name);
        $this->assertSame($res->json('vihara_code'), $baru->code);
        $this->assertStringStartsWith('V-', $baru->code);
        $this->assertNull($baru->verified_at);
        $this->assertTrue($baru->active);
        $this->assertNotNull($baru->entity_id);
        $this->assertNull(Vihara::where('code', 'VVG')->value('km_ulid'));

        $donasi = KmDonation::firstOrFail();
        $this->assertSame($baru->id, $donasi->vihara_id);
        $penerimaan = Penerimaan::findOrFail($donasi->penerimaan_id);
        $this->assertSame($baru->id, $penerimaan->vihara_id);
        $this->assertSame($baru->entity_id, $penerimaan->entity_id);

        // Donasi kedua dari ULID yang sama memakai vihara yang sama.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 124, 'ref' => 'KM-DON-26071502',
            'vihara_ulid' => self::ULID_B, 'vihara_code' => 'V-002', 'vihara_name' => 'Vihāra Dhammacakkhu',
        ]), $this->headers())
            ->assertStatus(201)
            ->assertJson(['vihara_code' => $baru->code, 'vihara_registered' => false]);
        $this->assertSame(1, Vihara::where('km_ulid', self::ULID_B)->count());
    }

    public function test_settlement_is_matched_by_km_ulid(): void
    {
        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $vvg->update(['km_ulid' => self::ULID_A]);

        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A, 'vihara_code' => 'V-009',
        ]), $this->headers())->assertStatus(201);

        $res = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-26120001',
            'vihara_ulid' => self::ULID_A,
            'vihara_code' => 'V-009',
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())->assertStatus(201);

        $this->assertSame($vvg->id, KmSettlement::findOrFail($res->json('settlement_id'))->vihara_id);
    }

    public function test_invalid_ulid_is_rejected(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => 'bukan-ulid',
        ]), $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['donation.vihara_ulid']);

        $this->assertSame(0, KmDonation::count());
    }

    public function test_master_vihara_km_ulid_is_unique_and_uppercased(): void
    {
        $this->loginAdmin();
        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $vbm = Vihara::where('code', 'VBM')->firstOrFail();

        $this->patchJson("/api/viharas/{$vvg->id}", ['km_ulid' => strtolower(self::ULID_A)])
            ->assertOk()->assertJson(['km_ulid' => self::ULID_A]);

        $this->patchJson("/api/viharas/{$vbm->id}", ['km_ulid' => self::ULID_A])
            ->assertStatus(422)->assertJsonValidationErrors(['km_ulid']);

        // Kosongkan = lepas tautan.
        $this->patchJson("/api/viharas/{$vvg->id}", ['km_ulid' => ''])
            ->assertOk()->assertJson(['km_ulid' => null]);
    }
}
