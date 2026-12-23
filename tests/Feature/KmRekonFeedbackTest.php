<?php

namespace Tests\Feature;

use App\Models\KmDonation;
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
    private const SELESAI = ['konfirmasi_selisih' => true, 'notes' => 'uji'];

    private const WEBHOOK_TOKEN = 'test-km-webhook-token';

    private const KM_URL = 'https://km.test';

    private const KM_TOKEN = 'token-ke-km';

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
    private function settlementSiapRekon(bool $terapkan = true): array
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
        if ($terapkan) {
            $this->postJson("/api/reconciliation/{$runId}/apply-matches")->assertSuccessful();
        }

        return [$settlement, $runId];
    }

    public function test_rekon_selesai_mengirim_kabar_ke_km(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['matched' => 2, 'unknown' => [], 'orders_completed' => 2])]);
        [$settlement, $runId] = $this->settlementSiapRekon();

        // Baru dicocokkan (belum selesai) → belum ada kabar.
        Http::assertNothingSent();
        $this->assertSame(0, KmRekonOutbox::count());

        $this->selesaikan($runId)->assertSuccessful();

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

        $this->selesaikan($runId)->assertSuccessful();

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

        $this->selesaikan($runId)->assertSuccessful();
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
        $this->selesaikan($runId)->assertSuccessful();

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

        $this->selesaikan($runId)->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('pending', KmRekonOutbox::firstOrFail()->status);
        $this->assertSame(0, DB::table('km_rekon_outbox')->value('attempts'));
    }

    private function saldoAkun(string $kode): float
    {
        return (float) DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', 'posted')->where('l.account_code', $kode)
            ->selectRaw('COALESCE(SUM(l.debit) - SUM(l.credit), 0) AS s')->value('s');
    }

    public function test_approve_memposting_tanpa_selesai_dan_batal_approve_membalik_semuanya(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['ok' => true])]);
        [$settlement, $runId] = $this->settlementSiapRekon();
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id');
        $this->assertEqualsWithDelta(750000, $this->saldoAkun('1160'), 0.001);

        // Approve: jurnal komisi + uang masuk, donasi settled, kabar ke KM —
        // tanpa menyelesaikan rekonsiliasi.
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [['line_id' => $lineId]]])
            ->assertOk()->assertJsonPath('approved', 1);
        $settlement->refresh();
        $this->assertSame('settled', $settlement->status);
        $this->assertSame('in_progress', DB::table('reconciliation_runs')->where('id', $runId)->value('status'));
        $this->assertSame(2, KmDonation::where('status', 'settled')->count());
        $this->assertEqualsWithDelta(0, $this->saldoAkun('1160'), 0.001);
        $this->assertEqualsWithDelta(10000, $this->saldoAkun('7140'), 0.001);
        $this->assertNotNull(DB::table('bank_statement_lines')->where('id', $lineId)->value('approved_at'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/donations/reconciled'));
        $komisiLama = $settlement->komisi_pembayaran_id;
        $jurnalLama = $settlement->journal_entry_id;

        // Sudah di-approve → tidak bisa dilepas; batal approve wajib beralasan.
        $this->postJson("/api/reconciliation/{$runId}/unmatch", ['line_id' => $lineId])->assertStatus(422);
        $this->postJson("/api/reconciliation/{$runId}/batal-approve", ['line_id' => $lineId])
            ->assertStatus(422)->assertJsonValidationErrors('alasan');

        $this->postJson("/api/reconciliation/{$runId}/batal-approve", [
            'line_id' => $lineId, 'alasan' => 'Salah pasangan transfer',
        ])->assertOk()->assertJsonPath('line.approved_at', null)->assertJsonPath('line.matched_type', 'km_settlement');

        // Semua kembali: jurnal dibalik (asli tetap ada), status settlement &
        // donasi, saldo 1160 & 7140, dan KM dikabari pembatalannya.
        $settlement->refresh();
        $this->assertSame('menunggu_rekon', $settlement->status);
        $this->assertNull($settlement->journal_entry_id);
        $this->assertNull($settlement->komisi_pembayaran_id);
        $this->assertSame(2, KmDonation::where('status', 'ditransfer')->whereNull('settled_at')->count());
        $this->assertSame('cancelled', DB::table('pembayaran')->where('id', $komisiLama)->value('status'));
        $this->assertNotNull(DB::table('journal_entries')->where('id', $jurnalLama)->value('voided_at'));
        $this->assertSame(1, DB::table('journal_entries')->where('reference_type', 'km_settlement_void')->count());
        $this->assertEqualsWithDelta(750000, $this->saldoAkun('1160'), 0.001);
        $this->assertEqualsWithDelta(0, $this->saldoAkun('7140'), 0.001);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/donations/unreconciled')
            && $r['ref'] === 'GRP-26120001' && $r['km_donation_ids'] === [123, 124]
            && $r['reason'] === 'Salah pasangan transfer');
        $this->assertSame(['reconciled', 'unreconciled'], DB::table('km_rekon_outbox')->orderBy('id')->pluck('jenis')->all());

        // Approve ulang → diposting lagi, kabar "direkon" dikirim lagi.
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [['line_id' => $lineId]]])->assertOk();
        $settlement->refresh();
        $this->assertSame('settled', $settlement->status);
        $this->assertNotSame($komisiLama, $settlement->komisi_pembayaran_id);
        $this->assertEqualsWithDelta(0, $this->saldoAkun('1160'), 0.001);
        $this->assertEqualsWithDelta(10000, $this->saldoAkun('7140'), 0.001);
        $this->assertSame(['reconciled', 'unreconciled', 'reconciled'], DB::table('km_rekon_outbox')->orderBy('id')->pluck('jenis')->all());

        // Buku besar tetap seimbang.
        $this->assertEqualsWithDelta(
            (float) DB::table('journal_lines')->sum('debit'),
            (float) DB::table('journal_lines')->sum('credit'),
            0.001,
        );
    }

    public function test_batal_approve_sebelum_kabar_terkirim_cukup_membuang_kabarnya(): void
    {
        config(['services.km_api.recon_feedback_enabled' => false]);
        Http::fake();
        [, $runId] = $this->settlementSiapRekon();
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id');

        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [['line_id' => $lineId]]])->assertOk();
        $this->assertSame(1, DB::table('km_rekon_outbox')->where('status', 'pending')->count());

        $this->postJson("/api/reconciliation/{$runId}/batal-approve", ['line_id' => $lineId, 'alasan' => 'Uji batal'])->assertOk();
        $this->assertSame(0, DB::table('km_rekon_outbox')->count());
        Http::assertNothingSent();
    }

    public function test_saran_bisa_langsung_di_approve_atau_dilepas(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['ok' => true])]);
        [$settlement, $runId] = $this->settlementSiapRekon(terapkan: false);
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id');

        $saran = $this->getJson("/api/reconciliation/{$runId}")->assertOk()->json('preview.matched');
        $this->assertCount(1, $saran);

        // Saran dilepas → tidak disarankan lagi.
        $this->postJson("/api/reconciliation/{$runId}/tolak-saran", [
            'line_id' => $lineId, 'matched_type' => 'km_settlement', 'matched_id' => $settlement->id,
        ])->assertOk();
        $detail = $this->getJson("/api/reconciliation/{$runId}")->assertOk();
        $this->assertSame([], $detail->json('preview.matched'));
        $this->assertCount(1, $detail->json('preview.only_koran'));

        // Tetap bisa dipasangkan & di-approve langsung dari pilihan admin.
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [[
            'line_id' => $lineId, 'matched_type' => 'km_settlement', 'matched_id' => $settlement->id,
        ]]])->assertOk()->assertJsonPath('approved', 1);
        $this->assertSame('settled', $settlement->fresh()->status);

        // Pasangan yang sudah berubah ditolak (data layar sudah basi).
        $this->postJson("/api/reconciliation/{$runId}/batal-approve", ['line_id' => $lineId, 'alasan' => 'Uji ulang'])->assertOk();
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [[
            'line_id' => $lineId, 'matched_type' => 'penerimaan', 'matched_id' => 999,
        ]]])->assertStatus(409);
        $this->assertSame('menunggu_rekon', $settlement->fresh()->status);
    }

    public function test_donasi_km_tidak_bisa_dibatalkan_dari_daftar_transaksi(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['ok' => true])]);
        [, $runId] = $this->settlementSiapRekon();
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id');
        $donasi = KmDonation::where('ref', 'KM-DON-1')->firstOrFail();

        // Sebelum approve (uang masih di KM / ditransfer).
        $this->postJson("/api/penerimaan/{$donasi->penerimaan_id}/void", ['reason' => 'Coba batalkan'])
            ->assertStatus(422)->assertJsonFragment(['message' => \App\Services\TransaksiKm::TOLAK_DONASI]);
        $this->assertEqualsWithDelta(750000, $this->saldoAkun('1160'), 0.001);

        // Sesudah approve: tanpa penolakan, piutang KM jadi minus.
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [['line_id' => $lineId]]])->assertOk();
        $this->postJson("/api/penerimaan/{$donasi->penerimaan_id}/void", ['reason' => 'Coba batalkan'])->assertStatus(422);
        $this->assertEqualsWithDelta(0, $this->saldoAkun('1160'), 0.001);
        $this->assertSame('posted', DB::table('penerimaan')->where('id', $donasi->penerimaan_id)->value('status'));
    }

    public function test_komisi_km_hanya_bisa_dibatalkan_lewat_rekonsiliasi(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['ok' => true])]);
        [$settlement, $runId] = $this->settlementSiapRekon();
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id');
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [['line_id' => $lineId]]])->assertOk();
        $komisi = $settlement->fresh()->komisi_pembayaran_id;

        $this->postJson("/api/pembayaran/{$komisi}/void", ['reason' => 'Coba batalkan'])
            ->assertStatus(422)->assertJsonFragment(['message' => \App\Services\TransaksiKm::TOLAK_KOMISI]);
        $this->assertEqualsWithDelta(0, $this->saldoAkun('1160'), 0.001);
        $this->assertEqualsWithDelta(10000, $this->saldoAkun('7140'), 0.001);

        // Jalur resminya tetap jalan.
        $this->postJson("/api/reconciliation/{$runId}/batal-approve", ['line_id' => $lineId, 'alasan' => 'Salah pasangan'])->assertOk();
        $this->assertSame('cancelled', DB::table('pembayaran')->where('id', $komisi)->value('status'));
        $this->assertEqualsWithDelta(750000, $this->saldoAkun('1160'), 0.001);
    }

    public function test_daftar_transaksi_menandai_baris_yang_dikelola_km(): void
    {
        Http::fake([self::KM_URL.'/*' => Http::response(['ok' => true])]);
        [$settlement, $runId] = $this->settlementSiapRekon();
        $lineId = (int) DB::table('bank_statement_lines')->where('reconciliation_run_id', $runId)->value('id');
        $this->postJson("/api/reconciliation/{$runId}/approve", ['pairs' => [['line_id' => $lineId]]])->assertOk();
        $manual = $this->penerimaanManual((int) $settlement->vihara_id);

        $baris = collect($this->getJson('/api/transactions?per_page=50')->assertOk()->json('data'));

        $this->assertSame([true, true], $baris->where('source', 'km')->pluck('dikelola_km')->all());
        $this->assertSame([true], $baris->where('category', 'komisi_platform')->pluck('dikelola_km')->all());
        $this->assertSame([false], $baris->where('tipe', 'Penerimaan')->where('id', $manual)->pluck('dikelola_km')->all());

        // Transaksi yang dicatat sendiri tetap bisa dibatalkan.
        $this->postJson("/api/penerimaan/{$manual}/void", ['reason' => 'Salah ketik'])->assertOk();
    }

    /** Kotak dana tunai yang dicatat langsung oleh admin (bukan lewat KM). */
    private function penerimaanManual(int $viharaId): int
    {
        $id = (int) $this->postJson('/api/penerimaan', [
            'date' => '2026-07-16', 'method' => 'tunai', 'category' => 'dana_operasional',
            'name' => 'Dana Amisa Puja dan Puja dana', 'amount' => 50000, 'vihara_id' => $viharaId,
        ])->assertStatus(201)->json('id');
        $this->postJson("/api/penerimaan/{$id}/post")->assertOk();

        return $id;
    }
}
