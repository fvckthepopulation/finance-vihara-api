<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\KmPendingEvent;
use App\Models\KmDonation;
use App\Models\KmSettlement;
use App\Models\Pembayaran;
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
 * Webhook KM Finance (Phase 7) + settlement lewat rekonsiliasi bank.
 *
 * Migrasinya khusus Postgres, jadi jalankan dengan DB tes terpisah, mis.
 * DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test php artisan test.
 * JANGAN arahkan ke DB dev — RefreshDatabase mengosongkannya.
 */
class KmWebhookTest extends TestCase
{
    use RefreshDatabase;

    /** Payload selesai rekon untuk test yang tidak menguji saldo akhir. */
    private const SELESAI = ['konfirmasi_selisih' => true, 'notes' => 'uji'];

    private const TOKEN = 'test-km-webhook-token';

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

        // Saldo buku per akhir bulan sudah memproyeksikan uang masuk settlement
        // yang baru dijurnal saat selesai, jadi saldo koran 740.000 cocok.
        $this->getJson("/api/reconciliation/{$runId}")->assertOk()
            ->assertJsonPath('posisi_saldo.jurnal_saat_selesai', 740000)
            ->assertJsonPath('posisi_saldo.saldo_buku_akhir', 740000);

        // 5. Rekonsiliasi diselesaikan → jurnal komisi + uang masuk, donasi settled.
        $this->saldoKoran($runId, 740000);
        $this->postJson("/api/reconciliation/{$runId}/complete", [])->assertSuccessful()
            ->assertJsonPath('system_balance', '740000.00');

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
        $this->selesaikan($runId)->assertSuccessful();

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

    /** Kode sama tetapi donasinya lain (data KM diulang): ditolak jelas, tidak hilang diam-diam. */
    public function test_kode_donasi_yang_dipakai_donasi_lain_ditolak(): void
    {
        $kirim = fn (array $o = []) => $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload($o), $this->headers());
        $kirim()->assertStatus(201);

        $pesan = $kirim(['km_donation_id' => 999, 'amount' => 75000])
            ->assertStatus(422)->assertJsonValidationErrors('donation.ref')
            ->assertJsonMissingPath('already_processed')->json('message');
        $this->assertStringContainsString('KM-DON-26071501', $pesan);
        $this->assertStringContainsString('123', $pesan);

        // Nomor donasi sama tetapi kodenya lain juga bukan kiriman ulang.
        $kirim(['ref' => 'KM-DON-BARU'])
            ->assertStatus(422)->assertJsonValidationErrors('donation.km_donation_id');

        // Nomor milik donasi A, kode milik donasi B.
        $kirim(['km_donation_id' => 124, 'ref' => 'KM-DON-26071502'])->assertStatus(201);
        $kirim(['ref' => 'KM-DON-26071502'])->assertStatus(422);

        $this->assertSame(2, KmDonation::count());
        $this->assertSame(2, Penerimaan::count());
        $kirim()->assertStatus(200)->assertJson(['already_processed' => true, 'km_donation_id' => 123]);
    }

    public function test_kode_settlement_yang_dipakai_group_lain_ditolak(): void
    {
        foreach ([123, 124, 125] as $id) {
            $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
                'km_donation_id' => $id, 'ref' => "KM-DON-$id",
            ]), $this->headers())->assertStatus(201);
        }
        $kirim = fn (array $ids) => $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-26120003', 'vihara_code' => 'VVG', 'bank_account_number' => '6280-3488-88',
            'gross' => 500000 * count($ids), 'komisi' => 5000, 'net' => 500000 * count($ids) - 5000,
            'settled_at' => '2026-07-15T17:00:00+07:00', 'km_donation_ids' => $ids,
        ]], $this->headers());
        $kirim([123, 124])->assertStatus(201);

        $pesan = $kirim([125])->assertStatus(422)->assertJsonValidationErrors('settlement.ref')->json('message');
        $this->assertStringContainsString('GRP-26120003', $pesan);
        $this->assertSame(1, KmSettlement::count());
        $this->assertSame('paid', KmDonation::where('km_donation_id', 125)->value('status'));

        // Kiriman ulang group yang sama tetap aman, apa pun urutan donasinya.
        $kirim([124, 123])->assertStatus(200)->assertJson(['already_processed' => true]);
    }

    /** Event yang ditahan: kode sama dengan isi lain bukan kiriman ulang. */
    public function test_kode_bentrok_dengan_event_yang_ditahan_ditolak(): void
    {
        $org = ['vihara_ulid' => self::ULID_B, 'vihara_code' => 'V-002', 'vihara_name' => 'Vihāra Dhammacakkhu'];
        $donasi = fn (array $o = []) => $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload($o + $org), $this->headers());
        $group = fn (array $o = []) => $this->postJson('/api/webhooks/km/settlements', $this->settlementPayload($o), $this->headers());
        $donasi()->assertStatus(202);
        $group()->assertStatus(202);

        $donasi(['km_donation_id' => 999])->assertStatus(422)->assertJsonValidationErrors('donation.ref');
        $group(['km_donation_ids' => [999]])->assertStatus(422)->assertJsonValidationErrors('settlement.ref');

        $this->assertSame(2, KmPendingEvent::count());
        $this->assertSame(123, KmPendingEvent::where('event_type', KmPendingEvent::TYPE_DONATION_PAID)->firstOrFail()->payload['km_donation_id']);
        $donasi()->assertStatus(202)->assertJson(['already_pending' => true]);
        $group()->assertStatus(202)->assertJson(['already_pending' => true]);
    }

    /** Kode keburu dipakai donasi lain selama ditahan: gagal dengan alasan, bukan "diproses". */
    public function test_event_ditahan_yang_kodenya_keburu_dipakai_menjadi_gagal(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_B, 'vihara_code' => 'V-002', 'vihara_name' => 'Vihāra Dhammacakkhu',
        ]), $this->headers())->assertStatus(202);
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(['km_donation_id' => 999]), $this->headers())
            ->assertStatus(201);

        $this->loginAdmin();
        $this->postJson('/api/km-pending/' . self::ULID_B . '/map', ['vihara_id' => Vihara::where('code', 'VBM')->value('id')])
            ->assertOk()->assertJson(['processed' => 0, 'failed' => 1]);
        $event = KmPendingEvent::firstOrFail();
        $this->assertSame('gagal', $event->status);
        $this->assertStringContainsString('KM-DON-26071501', $event->last_error);
        $this->assertSame(1, KmDonation::count());
    }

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
            'bank_account_number' => '6280-3488-88',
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
            'bank_account_number' => '6280-3488-88',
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

    public function test_settlement_tanpa_ulid_ke_rekening_tak_terdaftar_ditolak(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201);

        foreach (['1111-2222-33', null] as $nomor) {
            $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
                'ref' => 'KM-STL-260715-VVG-03',
                'vihara_code' => 'VVG',
                'bank_account_number' => $nomor,
                'gross' => 500000,
                'komisi' => 5000,
                'net' => 495000,
                'settled_at' => '2026-07-15T17:00:00+07:00',
                'km_donation_ids' => [123],
            ]], $this->headers())
                ->assertStatus(422)
                ->assertJsonValidationErrors(['settlement.bank_account_number']);
        }

        $this->assertSame(0, KmSettlement::count());
        $this->assertSame(KmDonation::STATUS_PAID, KmDonation::firstOrFail()->status);
    }

    public function test_settlement_ke_rekening_tak_terdaftar_ditahan_lalu_diproses_ulang(): void
    {
        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $vvg->update(['km_ulid' => self::ULID_A]);
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A,
        ]), $this->headers())->assertStatus(201);

        $payload = ['settlement' => [
            'ref' => 'GRP-26071501',
            'vihara_ulid' => self::ULID_A,
            'vihara_code' => 'VVG',
            'bank_account_number' => '1111-2222-33', // tak ada di master VVG
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]];
        $this->postJson('/api/webhooks/km/settlements', $payload, $this->headers())
            ->assertStatus(202)
            ->assertJson(['pending' => true, 'already_pending' => false, 'pending_status' => KmPendingEvent::STATUS_GAGAL]);

        // Tidak dicatat sama sekali: donasi tetap di KalyanaMitta.
        $this->assertSame(0, KmSettlement::count());
        $this->assertSame(KmDonation::STATUS_PAID, KmDonation::firstOrFail()->status);
        $event = KmPendingEvent::firstOrFail();
        $this->assertSame($vvg->id, $event->vihara_id);
        $this->assertStringContainsString('Rekening tujuan 1111-2222-33 tidak terdaftar', $event->last_error);

        // Kirim ulang → jawaban sama; donasi berikutnya tetap masuk.
        $this->postJson('/api/webhooks/km/settlements', $payload, $this->headers())
            ->assertStatus(202)->assertJson(['already_pending' => true]);
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 124, 'ref' => 'KM-DON-26071502', 'vihara_ulid' => self::ULID_A,
        ]), $this->headers())->assertStatus(201);

        $this->loginAdmin();
        $list = $this->getJson('/api/km-pending')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame($vvg->id, $list[0]['linked_vihara']['id']);
        $this->assertSame(1, $list[0]['failed_count']);

        // Rekening yang tidak aktif tetap tidak diterima.
        $rek = ViharaBankAccount::create([
            'entity_id' => $vvg->entity_id, 'bank_name' => 'Bank BRI', 'account_number' => '1111222233',
            'account_name' => $vvg->name, 'coa_account_code' => '1130', 'type' => 'bank', 'active' => false,
        ]);
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $vvg->id])
            ->assertOk()->assertJson(['processed' => 0, 'failed' => 1]);
        $this->assertSame(0, KmSettlement::count());

        // Rekening dibereskan di Master Rekening → proses ulang berhasil.
        $rek->update(['active' => true]);
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $vvg->id])
            ->assertOk()->assertJson(['processed' => 1, 'failed' => 0]);
        $settlement = KmSettlement::where('ref', 'GRP-26071501')->firstOrFail();
        $this->assertSame($rek->id, $settlement->bank_account_id);
        $this->assertSame(KmDonation::STATUS_DITRANSFER, KmDonation::where('km_donation_id', 123)->value('status'));
    }

    public function test_settlement_hanya_muncul_di_rekonsiliasi_rekening_tujuannya(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload(), $this->headers())
            ->assertStatus(201);
        $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-26071502',
            'vihara_code' => 'VVG',
            'bank_account_number' => '6280-3488-88', // BCA VVG
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())->assertStatus(201);

        $this->loginAdmin();
        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $settlementDiRun = function (string $nomor) use ($vvg): array {
            $rek = ViharaBankAccount::where('entity_id', $vvg->entity_id)->where('account_number', $nomor)->firstOrFail();
            $run = $this->postJson('/api/reconciliation', ['bank_account_id' => $rek->id, 'period_month' => '2026-07'])
                ->assertStatus(201)->json('id');

            return collect($this->getJson("/api/reconciliation/{$run}")->assertOk()->json('system_rows'))
                ->where('type', 'km_settlement')->pluck('ref')->values()->all();
        };

        $this->assertSame(['GRP-26071502'], $settlementDiRun('6280-3488-88'));
        $this->assertSame([], $settlementDiRun('1570-0122-5555-4')); // Mandiri VVG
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
            ->assertJson(['vihara_code' => 'VBM', 'vihara_linked' => false]);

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
            ->assertJson(['vihara_code' => 'VVG', 'vihara_linked' => true]);

        $this->assertSame(self::ULID_A, Vihara::where('code', 'VVG')->value('km_ulid'));
        $this->assertSame($jumlahVihara, Vihara::count()); // tak ada vihara baru
    }

    private function settlementPayload(array $overrides = []): array
    {
        return ['settlement' => array_merge([
            'ref' => 'GRP-26120001',
            'vihara_ulid' => self::ULID_B,
            'vihara_code' => 'V-002',
            'vihara_name' => 'Vihāra Dhammacakkhu',
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'bank_account_number' => '0099-1234-56',
            'settled_at' => '2026-07-15T17:00:00+07:00',
            'km_donation_ids' => [123],
        ], $overrides)];
    }

    private function yayasanKedua(): Entity
    {
        return Entity::create(['code' => 'YP', 'legal_name' => 'Yayasan Pariyatti', 'active' => true]);
    }

    public function test_unknown_organisation_is_held_not_registered(): void
    {
        $jumlahVihara = Vihara::count();

        // Kode sama, nama lain: bukan organisasi yang sama → ditahan.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_B,
            'vihara_code' => 'VVG',
            'vihara_name' => 'Vihāra Dhammacakkhu',
        ]), $this->headers())
            ->assertStatus(202)
            ->assertJson(['pending' => true, 'already_pending' => false]);

        $this->assertSame($jumlahVihara, Vihara::count());
        $this->assertSame(0, KmDonation::count());
        $this->assertSame(0, JournalEntry::count());
        $this->assertNull(Vihara::where('code', 'VVG')->value('km_ulid'));

        $event = KmPendingEvent::firstOrFail();
        $this->assertSame(self::ULID_B, $event->km_ulid);
        $this->assertSame('menunggu', $event->status);
        $this->assertSame('500000.00', (string) $event->amount);

        // KM mengirim ulang → jawaban sama, tidak dobel.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_B, 'vihara_code' => 'VVG', 'vihara_name' => 'Vihāra Dhammacakkhu',
        ]), $this->headers())
            ->assertStatus(202)
            ->assertJson(['already_pending' => true, 'pending_event_id' => $event->id]);
        $this->assertSame(1, KmPendingEvent::count());
    }

    public function test_settlement_waits_behind_held_donation_and_new_organisation_is_mapped_to_chosen_yayasan(): void
    {
        $yp = $this->yayasanKedua();

        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_B, 'vihara_code' => 'V-002', 'vihara_name' => 'Vihāra Dhammacakkhu',
        ]), $this->headers())->assertStatus(202);
        $this->postJson('/api/webhooks/km/settlements', $this->settlementPayload(), $this->headers())
            ->assertStatus(202);

        $this->loginAdmin();
        $list = $this->getJson('/api/km-pending')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame(self::ULID_B, $list[0]['km_ulid']);
        $this->assertSame('Vihāra Dhammacakkhu', $list[0]['km_name']);
        $this->assertSame(1, $list[0]['donation_count']);
        $this->assertSame(1, $list[0]['settlement_count']);
        $this->assertEquals(500000, $list[0]['donation_total']);

        // Organisasi baru belum punya rekening: donasinya diproses,
        // settlement-nya tertahan sampai rekening tujuannya terdaftar.
        $res = $this->postJson('/api/km-pending/' . strtolower(self::ULID_B) . '/map', [
            'entity_id' => $yp->id,
            'name' => 'Vihāra Dhammacakkhu',
        ])->assertOk()->assertJson(['processed' => 1, 'failed' => 1]);

        $baru = Vihara::where('km_ulid', self::ULID_B)->firstOrFail();
        ViharaBankAccount::create([
            'entity_id' => $yp->id, 'bank_name' => 'Bank BCA', 'account_number' => '0099123456',
            'account_name' => $baru->name, 'coa_account_code' => '1130', 'type' => 'bank', 'active' => true,
        ]);
        $this->postJson('/api/km-pending/' . self::ULID_B . '/map', ['vihara_id' => $baru->id])
            ->assertOk()->assertJson(['processed' => 1, 'failed' => 0]);
        $this->assertSame($yp->id, $baru->entity_id);
        $this->assertSame($baru->id, $res->json('vihara.id'));

        $donasi = KmDonation::firstOrFail();
        $this->assertSame($baru->id, $donasi->vihara_id);
        $this->assertSame(KmDonation::STATUS_DITRANSFER, $donasi->status);
        $penerimaan = Penerimaan::findOrFail($donasi->penerimaan_id);
        $this->assertSame($yp->id, $penerimaan->entity_id);
        $this->assertSame($yp->id, JournalEntry::findOrFail($penerimaan->journal_entry_id)->entity_id);
        $this->assertSame($baru->id, KmSettlement::where('ref', 'GRP-26120001')->value('vihara_id'));
        $this->assertSame(0, KmPendingEvent::whereIn('status', KmPendingEvent::OPEN)->count());
        $this->assertSame([], $this->getJson('/api/km-pending')->json('data'));

        // Donasi berikutnya langsung masuk, tidak ditahan lagi.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 124, 'ref' => 'KM-DON-26071502',
            'vihara_ulid' => self::ULID_B, 'vihara_code' => 'V-002',
        ]), $this->headers())
            ->assertStatus(201)
            ->assertJson(['vihara_code' => $baru->code]);
    }

    public function test_held_organisation_can_be_linked_to_existing_one(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A, 'vihara_code' => 'V-001', 'vihara_name' => 'Pariyatti Dhamma',
        ]), $this->headers())->assertStatus(202);

        $vbm = Vihara::where('code', 'VBM')->firstOrFail();
        $this->loginAdmin();
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $vbm->id])
            ->assertOk()->assertJson(['processed' => 1, 'vihara' => ['id' => $vbm->id, 'km_ulid' => self::ULID_A]]);

        $this->assertSame($vbm->id, KmDonation::firstOrFail()->vihara_id);

        // ULID yang sudah tertaut tidak bisa dipindah lewat pemetaan.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 200, 'ref' => 'KM-DON-X', 'vihara_ulid' => self::ULID_B, 'vihara_code' => 'V-009',
        ]), $this->headers())->assertStatus(202);
        $this->postJson('/api/km-pending/' . self::ULID_B . '/map', ['vihara_id' => $vbm->id])
            ->assertStatus(422)->assertJsonValidationErrors(['vihara_id']);
    }

    public function test_failed_replay_stays_open_and_can_be_retried(): void
    {
        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A, 'vihara_code' => 'V-001', 'vihara_name' => 'Pariyatti Dhamma',
        ]), $this->headers())->assertStatus(202);

        $periode = AccountingPeriod::create(['entity_id' => $vvg->entity_id, 'year' => 2026, 'month' => 7, 'status' => 'closed']);

        $this->loginAdmin();
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $vvg->id])
            ->assertOk()->assertJson(['processed' => 0, 'failed' => 1]);
        $event = KmPendingEvent::firstOrFail();
        $this->assertSame('gagal', $event->status);
        $this->assertStringContainsString('tutup buku', $event->last_error);
        $this->assertSame(0, KmDonation::count());

        // Event yang gagal tidak menahan donasi baru organisasi yang sudah tertaut.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 124, 'ref' => 'KM-DON-26080101', 'vihara_ulid' => self::ULID_A,
            'paid_at' => '2026-08-01T08:00:00+07:00',
        ]), $this->headers())->assertStatus(201);

        // Pemetaan ulang memproses yang tadi gagal.
        $periode->update(['status' => 'open']);
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $vvg->id])
            ->assertOk()->assertJson(['processed' => 1, 'failed' => 0]);
        $this->assertSame(2, KmDonation::where('vihara_id', $vvg->id)->count());
    }

    public function test_single_bad_event_can_be_rejected_alone(): void
    {
        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A, 'vihara_code' => 'V-001',
        ]), $this->headers())->assertStatus(202);
        // Settlement rusak: gross tidak sama dengan total donasi.
        $this->postJson('/api/webhooks/km/settlements', $this->settlementPayload([
            'vihara_ulid' => self::ULID_A, 'gross' => 600000, 'net' => 595000,
        ]), $this->headers())->assertStatus(202);

        $this->loginAdmin();
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $vvg->id])
            ->assertOk()->assertJson(['processed' => 1, 'failed' => 1]);
        $rusak = KmPendingEvent::where('event_type', 'settlement')->firstOrFail();
        $this->assertSame('gagal', $rusak->status);

        $this->postJson("/api/km-pending/events/{$rusak->id}/reject")->assertOk();
        $this->assertSame('ditolak', $rusak->fresh()->status);
        $this->assertSame(KmDonation::STATUS_PAID, KmDonation::firstOrFail()->status);
        $this->assertSame([], $this->getJson('/api/km-pending')->json('data'));

        // KM mengirim ulang event yang ditolak → jawaban jujur, bukan "akan diproses".
        $this->postJson('/api/webhooks/km/settlements', $this->settlementPayload([
            'vihara_ulid' => self::ULID_A, 'gross' => 600000, 'net' => 595000,
        ]), $this->headers())
            ->assertStatus(202)
            ->assertJson(['pending_status' => 'ditolak'])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'ditolak'));
    }

    public function test_cannot_map_to_unit_umum(): void
    {
        $umum = Entity::where('code', 'YDI')->firstOrFail()->pastikanUnitUmum();
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A, 'vihara_code' => 'V-001',
        ]), $this->headers())->assertStatus(202);

        $this->loginAdmin();
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => $umum->id])
            ->assertStatus(422)->assertJsonValidationErrors(['vihara_id']);
        $this->assertNull($umum->fresh()->km_ulid);
    }

    public function test_mapping_and_rejecting_need_the_right_access(): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'vihara_ulid' => self::ULID_A, 'vihara_code' => 'V-001',
        ]), $this->headers())->assertStatus(202);

        // Hanya operator sistem (km.map). Admin milik klien — termasuk
        // admin_teratas yang memegang masters.manage — tidak melihatnya.
        foreach (['yayasan@ydi.test', 'admin.teratas@ydi.test'] as $email) {
            Sanctum::actingAs(User::where('email', $email)->firstOrFail());
            $this->getJson('/api/km-pending')->assertStatus(403);
            $this->postJson('/api/km-pending/' . self::ULID_A . '/reject')->assertStatus(403);
            $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => Vihara::first()->id])->assertStatus(403);
        }

        $this->loginAdmin();
        $this->postJson('/api/km-pending/' . self::ULID_A . '/reject')
            ->assertOk()->assertJson(['rejected' => 1]);
        $this->assertSame('ditolak', KmPendingEvent::firstOrFail()->status);
        $this->assertSame([], $this->getJson('/api/km-pending')->json('data'));
        $this->postJson('/api/km-pending/' . self::ULID_A . '/map', ['vihara_id' => Vihara::first()->id])
            ->assertStatus(404);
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
            'bank_account_number' => '6280-3488-88',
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

    public function test_donor_phone_is_stored_and_shown_in_dana_umat(): void
    {
        $res = $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'donor_phone' => '0812-3456-7890',
        ]), $this->headers())->assertStatus(201);

        $this->assertSame('0812-3456-7890', Penerimaan::findOrFail($res->json('penerimaan_id'))->source_phone);
        $this->assertSame('0812-3456-7890', KmDonation::where('km_donation_id', 123)->value('donor_phone'));

        // Payload lama tanpa donor_phone tetap diterima.
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 124, 'ref' => 'KM-DON-26071502',
        ]), $this->headers())->assertStatus(201);
        $this->assertNull(KmDonation::where('km_donation_id', 124)->value('donor_phone'));

        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'km_donation_id' => 125, 'ref' => 'KM-DON-26071503', 'donor_phone' => str_repeat('9', 31),
        ]), $this->headers())->assertStatus(422);

        $this->loginAdmin();
        $rows = collect($this->getJson('/api/dana-umat?mode=ytd&year=2026')->assertOk()->json('categories'))
            ->firstWhere('category', 'dana_bhikkhu')['rows'];
        $this->assertSame(
            ['0812-3456-7890', null],
            collect($rows)->sortBy('id')->pluck('donor_phone')->values()->all(),
        );

        // Penerimaan manual: nomor bisa diisi/diubah lewat form.
        $p = Penerimaan::findOrFail($res->json('penerimaan_id'));
        $p->update(['status' => 'draft']);
        $this->patchJson("/api/penerimaan/{$p->id}", ['source_phone' => '021-555-0101'])->assertOk();
        $this->assertSame('021-555-0101', $p->fresh()->source_phone);
    }

    public function test_rekening_organisasi_untuk_km(): void
    {
        $url = fn (string $ulid) => "/api/webhooks/km/organizations/{$ulid}/bank-accounts";

        $this->getJson($url(self::ULID_A))->assertStatus(401);
        $this->getJson($url(self::ULID_A), ['Authorization' => 'Bearer wrong-token'])->assertStatus(401);
        $this->getJson($url('bukan-ulid'), $this->headers())->assertStatus(422);

        // Belum tertaut → tidak menautkan otomatis.
        $this->getJson($url(self::ULID_A), $this->headers())
            ->assertOk()->assertExactJson(['mapped' => false, 'accounts' => []]);
        $this->assertNull(Vihara::where('km_ulid', self::ULID_A)->first());

        $vvg = Vihara::where('code', 'VVG')->firstOrFail();
        $vvg->update(['km_ulid' => self::ULID_A]);
        // Rekening nonaktif dan rekening yayasan lain tidak ikut.
        ViharaBankAccount::create([
            'entity_id' => $vvg->entity_id, 'bank_name' => 'Bank BRI', 'account_number' => '9999-0000-11',
            'account_name' => $vvg->name, 'coa_account_code' => '1130', 'type' => 'bank', 'active' => false,
        ]);
        ViharaBankAccount::create([
            'entity_id' => $this->yayasanKedua()->id, 'bank_name' => 'Bank BNI', 'account_number' => '7777-0000-22',
            'account_name' => 'Yayasan Lain', 'coa_account_code' => '1130', 'type' => 'bank', 'active' => true,
        ]);

        $res = $this->getJson($url(strtolower(self::ULID_A)), $this->headers())
            ->assertOk()
            ->assertJson(['mapped' => true, 'vihara_code' => 'VVG']);
        $nomor = collect($res->json('accounts'))->pluck('account_number')->sort()->values()->all();
        $this->assertSame(['1570-0122-5555-4', '6280-3488-88'], $nomor);
        $this->assertSame(
            ['bank_name', 'account_number', 'account_holder'],
            array_keys($res->json('accounts.0')),
        );

        // Setiap rekening di daftar ini diterima sebagai tujuan settlement.
        foreach ($nomor as $n) {
            $this->assertNotNull(\App\Services\KmWebhookProcessor::matchBankAccount($vvg, $n));
        }
    }

    public function test_waktu_bayar_dan_settlement_tersimpan_pada_saat_yang_sama(): void
    {
        // Malam hari WIB: kalau zona waktunya terbuang saat disimpan, server
        // database berzona UTC membacanya 7 jam lebih maju (sudah besok).
        $this->postJson('/api/webhooks/km/donations/paid', $this->donationPayload([
            'paid_at' => '2026-07-15T20:30:00+07:00',
        ]), $this->headers())->assertStatus(201);
        $res = $this->postJson('/api/webhooks/km/settlements', ['settlement' => [
            'ref' => 'GRP-26071501',
            'vihara_code' => 'VVG',
            'bank_account_number' => '6280-3488-88',
            'gross' => 500000,
            'komisi' => 5000,
            'net' => 495000,
            'settled_at' => '2026-07-15T21:00:00+07:00',
            'km_donation_ids' => [123],
        ]], $this->headers())->assertStatus(201);

        $epoch = fn (string $tabel, string $kolom) => (int) DB::table($tabel)->selectRaw("EXTRACT(EPOCH FROM {$kolom}) AS e")->value('e');
        $this->assertSame(strtotime('2026-07-15T20:30:00+07:00'), $epoch('km_donations', 'paid_at'));
        $this->assertSame(strtotime('2026-07-15T21:00:00+07:00'), $epoch('km_settlements', 'settled_at'));

        $settlement = KmSettlement::findOrFail($res->json('settlement_id'));
        $this->assertSame('2026-07-15 21:00:00', $settlement->settled_at->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s'));
    }
}
