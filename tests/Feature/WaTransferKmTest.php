<?php

namespace Tests\Feature;

use App\Models\KmSettlement;
use App\Models\User;
use App\Models\Vihara;
use App\Models\ViharaBankAccount;
use App\Services\KmWebhookProcessor;
use App\Services\WhatsApp;
use Database\Seeders\BaselineEntityCoaSeeder;
use Database\Seeders\RbacSeeder;
use Database\Seeders\TransactionNameSeeder;
use Database\Seeders\ViharaBankAccountSeeder;
use Database\Seeders\ViharaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Kabar WhatsApp ke admin saat Finance KM sudah mentransfer & settle. Donasi
 * yang baru dibayar umat tidak dikabarkan. Settle yang berdekatan digabung,
 * tidak ada kiriman malam, dan hanya untuk organisasi yang boleh dilihat.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class WaTransferKmTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-km-webhook-token';

    /** Jawaban MaxChat tiruan; diubah oleh tes yang menguji kegagalan. */
    private int $http = 200;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.km.webhook_token' => self::TOKEN,
            'services.km_api.recon_feedback_enabled' => false,
            'services.maxchat.url' => 'https://maxchat.test/messages',
            'services.maxchat.token' => 'token-uji',
            'services.wa_donasi.aktif' => true,
        ]);
        Http::preventStrayRequests();
        Http::fake(['maxchat.test/*' => fn () => Http::response(
            $this->http === 200 ? ['status' => 'pending'] : ['message' => 'gagal'], $this->http,
        )]);
        $this->seed([
            BaselineEntityCoaSeeder::class, ViharaSeeder::class, TransactionNameSeeder::class,
            ViharaBankAccountSeeder::class, RbacSeeder::class,
        ]);
        $this->travelTo('2026-08-20 10:00:00');
    }

    private function penerima(string $email = 'admin@vihara.test', string $nomor = '6281200000001'): User
    {
        $u = User::where('email', $email)->firstOrFail();
        $u->forceFill(['no_wa' => $nomor, 'wa_donasi_sejak' => now()])->save();

        return $u;
    }

    private function donasi(int $id, int $nominal = 100000, string $organisasi = 'VVG'): void
    {
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => $organisasi,
            'category' => 'dana_operasional', 'name' => 'Puja Bakti', 'donor_name' => 'Umat Rahasia', 'donor_phone' => '081299998888',
            'amount' => $nominal, 'komisi' => 0, 'paid_at' => now()->toIso8601String(),
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertSuccessful();
    }

    /**
     * Finance KM mentransfer & settle satu grup.
     *
     * @param  array<int, int>  $donasi  id donasi KM => nominal
     */
    private function settle(string $ref, array $donasi, int $komisi = 0, string $organisasi = 'VVG', array $lain = []): ?KmSettlement
    {
        foreach ($donasi as $id => $nominal) {
            $this->donasi($id, $nominal, $organisasi);
        }
        $gross = array_sum($donasi);
        $this->postJson('/api/webhooks/km/settlements', ['settlement' => $lain + [
            'ref' => $ref, 'vihara_code' => $organisasi, 'gross' => $gross, 'komisi' => $komisi, 'net' => $gross - $komisi,
            'bank_account_number' => KmWebhookProcessor::rekeningSettlement($this->kode($organisasi))->first()->account_number,
            'settled_at' => now()->toIso8601String(), 'km_donation_ids' => array_keys($donasi),
        ]], ['Authorization' => 'Bearer '.self::TOKEN]);

        return KmSettlement::where('ref', $ref)->first();
    }

    private function jalankan(): void
    {
        $this->artisan('wa:kabar-transfer')->assertSuccessful();
    }

    /** @return list<array{to: string, text: string}> */
    private function pesan(): array
    {
        return Http::recorded()->map(fn ($r) => ['to' => $r[0]['to'], 'text' => $r[0]['text']])->values()->all();
    }

    private function kode(string $kode): Vihara
    {
        return Vihara::where('code', $kode)->firstOrFail();
    }

    public function test_donasi_dibayar_umat_tidak_dikabarkan(): void
    {
        $this->penerima();
        $this->donasi(1, 500000);
        $this->jalankan();
        $this->travel(1)->days();
        $this->jalankan();

        $this->assertSame([], $this->pesan());
    }

    public function test_transfer_km_langsung_dikabarkan_tanpa_data_donatur(): void
    {
        $this->penerima();
        $this->settle('GRP-26080001', [1 => 100000, 2 => 50000], 7500);
        $this->jalankan();

        $this->assertCount(1, $this->pesan());
        $this->assertSame('6281200000001', $this->pesan()[0]['to']);
        $this->assertSame(implode("\n", [
            '*Finance Organisasi*',
            'KalyanaMitta sudah mentransfer Rp 142.500',
            '• '.$this->kode('VVG')->name.': GRP-26080001, 2 donasi Rp 150.000, komisi Rp 7.500',
            'Ke rekening BCA ••••8888',
            'Cek rekening korannya, lalu cocokkan di menu Rekonsiliasi.',
        ]), $this->pesan()[0]['text']);
    }

    public function test_tanpa_komisi_tidak_menulis_komisi(): void
    {
        $this->penerima();
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();

        $this->assertStringContainsString("GRP-1, 1 donasi Rp 100.000\n", $this->pesan()[0]['text']);
        $this->assertStringNotContainsString('komisi', $this->pesan()[0]['text']);
    }

    public function test_transfer_yang_sama_tidak_dikabarkan_dua_kali(): void
    {
        $this->penerima();
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->settle('GRP-1', [1 => 100000]); // KM mengirim ulang settle yang sama
        $this->travel(2)->hours();
        $this->jalankan();

        $this->assertCount(1, $this->pesan());
    }

    public function test_settle_berdekatan_digabung_jadi_satu_pesan(): void
    {
        $this->penerima();
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->travelTo('2026-08-20 10:10:00');
        $this->settle('GRP-2', [2 => 200000], 10000);
        $this->travelTo('2026-08-20 10:29:00');
        $this->settle('GRP-3', [3 => 300000, 4 => 100000], 20000);
        $this->jalankan();
        $this->assertCount(1, $this->pesan(), 'Masih dalam jeda 30 menit.');

        $this->travelTo('2026-08-20 10:30:00');
        $this->jalankan();
        $this->assertCount(2, $this->pesan());
        $nama = $this->kode('VVG')->name;
        $this->assertSame(implode("\n", [
            '*Finance Organisasi*',
            'KalyanaMitta sudah mengirim 2 transfer, total Rp 570.000',
            "• {$nama}: GRP-2, masuk Rp 190.000 ke BCA ••••8888 (1 donasi Rp 200.000, komisi Rp 10.000)",
            "• {$nama}: GRP-3, masuk Rp 380.000 ke BCA ••••8888 (2 donasi Rp 400.000, komisi Rp 20.000)",
            'Cek rekening korannya, lalu cocokkan di menu Rekonsiliasi.',
        ]), $this->pesan()[1]['text']);
    }

    public function test_settle_malam_dikabarkan_jam_tujuh(): void
    {
        $this->penerima();
        $this->travelTo('2026-08-20 21:00:00');
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->travelTo('2026-08-21 06:59:00');
        $this->jalankan();
        $this->assertCount(0, $this->pesan());

        $this->travelTo('2026-08-21 07:00:00');
        $this->jalankan();
        $this->assertCount(1, $this->pesan());
        $this->assertStringContainsString('GRP-1', $this->pesan()[0]['text']);
    }

    public function test_sudah_dicocokkan_sebelum_pesan_terkirim_tidak_dikabarkan(): void
    {
        $this->penerima();
        $this->settle('GRP-1', [1 => 100000])->update(['status' => KmSettlement::STATUS_SETTLED]);
        $this->jalankan();

        $this->assertSame([], $this->pesan());
    }

    public function test_rekening_tidak_terdaftar_baru_dikabarkan_setelah_dibereskan(): void
    {
        $this->penerima();
        $vvg = $this->kode('VVG');
        $ulid = '01J0000000000000000000000A';
        $vvg->update(['km_ulid' => $ulid]);
        $this->assertNull($this->settle('GRP-1', [1 => 100000], 0, 'VVG', ['vihara_ulid' => $ulid, 'bank_account_number' => '9999-0000-11']));
        $this->jalankan();
        $this->assertSame([], $this->pesan());

        // Rekeningnya didaftarkan, lalu settle yang tertahan diproses ulang.
        ViharaBankAccount::create([
            'entity_id' => $vvg->entity_id, 'bank_name' => 'Bank BCA', 'account_number' => '9999-0000-11',
            'account_name' => $vvg->name, 'coa_account_code' => '1130', 'type' => 'bank', 'active' => true,
        ]);
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
        $this->postJson("/api/km-pending/{$ulid}/map", ['vihara_id' => $vvg->id])->assertOk()->assertJson(['processed' => 1]);
        $this->jalankan();

        $this->assertCount(1, $this->pesan());
        $this->assertStringContainsString('BCA ••••0011', $this->pesan()[0]['text']);
    }

    public function test_hanya_organisasi_yang_boleh_dilihat(): void
    {
        $lain = $this->kode('VBM');
        $u = $this->penerima('admin@vihara.test', '6281200000001');
        $terbatas = User::factory()->create(['scope_type' => User::SCOPE_VIHARA, 'active' => true]);
        $terbatas->syncRoles(['admin_vihara']);
        $terbatas->viharas()->sync([$lain->id]);
        $terbatas->forceFill(['no_wa' => '6281200000002', 'wa_donasi_sejak' => now()])->save();

        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->assertSame([$u->no_wa], array_column($this->pesan(), 'to'), 'Transfer VVG bukan urusan admin organisasi lain.');

        $this->travel(30)->minutes();
        $this->settle('GRP-2', [2 => 700000], 0, 'VBM');
        $this->settle('GRP-3', [3 => 100000]);
        $this->jalankan();
        $semua = collect($this->pesan())->slice(1)->keyBy('to');
        $this->assertStringContainsString('GRP-2', $semua['6281200000002']['text']);
        $this->assertStringNotContainsString('GRP-3', $semua['6281200000002']['text']);
        $this->assertStringContainsString('2 transfer, total Rp 800.000', $semua['6281200000001']['text']);
    }

    public function test_akun_nonaktif_tanpa_hak_atau_tanpa_centang_tidak_dikabari(): void
    {
        $this->penerima()->forceFill(['active' => false])->save();
        $tanpaHak = User::factory()->create(['scope_type' => User::SCOPE_GLOBAL, 'active' => true]);
        $tanpaHak->forceFill(['no_wa' => '6281200000003', 'wa_donasi_sejak' => now()])->save();
        $tanpaCentang = User::where('email', '!=', 'admin@vihara.test')->whereKeyNot($tanpaHak->id)->firstOrFail();
        $tanpaCentang->forceFill(['no_wa' => '6281200000004', 'active' => true])->save();

        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_transfer_sebelum_dicentang_tidak_ikut(): void
    {
        $this->settle('GRP-1', [1 => 100000]);
        $this->travel(5)->minutes();
        $this->penerima();
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_gagal_kirim_dicoba_lagi_dan_tetap_digabung(): void
    {
        $this->penerima();
        $this->http = 503;
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->travel(1)->minutes();
        $this->jalankan();
        $this->assertCount(1, $this->pesan(), 'Tidak dicoba tiap menit.');

        $this->settle('GRP-2', [2 => 100000]);
        $this->http = 200;
        $this->travel(14)->minutes();
        $this->jalankan();
        $this->assertCount(2, $this->pesan());
        $this->assertStringContainsString('2 transfer', $this->pesan()[1]['text']);
        $this->assertSame(2, KmSettlement::count(), 'Transfernya tetap tercatat.');
    }

    public function test_layanan_wa_mati_lama_disusulkan_paling_lama_seminggu(): void
    {
        $this->penerima();
        $this->http = 503;
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->travel(4)->days();
        $this->settle('GRP-2', [2 => 100000]);
        $this->http = 200;
        $this->travel(4)->days();
        $this->jalankan();

        $this->assertCount(2, $this->pesan());
        $this->assertStringContainsString('GRP-2', $this->pesan()[1]['text']);
        $this->assertStringNotContainsString('GRP-1', $this->pesan()[1]['text']);
    }

    public function test_saklar_mati_tidak_mengirim_apa_pun(): void
    {
        config(['services.wa_donasi.aktif' => false]);
        $this->penerima();
        $this->settle('GRP-1', [1 => 100000]);
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_banyak_transfer_ditulis_lima_sisanya_diringkas(): void
    {
        $this->penerima();
        for ($i = 1; $i <= 7; $i++) {
            $this->settle("GRP-{$i}", [$i => $i * 100000]);
        }
        $this->jalankan();

        $teks = $this->pesan()[0]['text'];
        $this->assertStringContainsString('7 transfer, total Rp 2.800.000', $teks);
        $this->assertStringContainsString('GRP-5', $teks);
        $this->assertStringNotContainsString('GRP-6', $teks);
        $this->assertStringContainsString('• 2 transfer lain, masuk Rp 1.300.000', $teks);
    }

    public function test_admin_mengisi_nomor_dan_centang_dari_halaman_pengguna(): void
    {
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
        $u = User::where('email', '!=', 'admin@vihara.test')->orderBy('id')->firstOrFail();

        $this->patchJson("/api/admin/users/{$u->id}", ['no_wa' => '0812-3456 7890', 'wa_donasi' => true])
            ->assertOk()->assertJsonPath('no_wa', '6281234567890')->assertJsonPath('wa_donasi', true);
        $sejak = $u->fresh()->wa_donasi_sejak;
        $this->assertNotNull($sejak);

        // Kedua bentuk daftar memuat nomornya; kalau tidak, formulir Edit kosong dan menimpanya.
        foreach (['?paginate=1&per_page=100' => 'data', '' => null] as $query => $kunci) {
            $baris = collect($this->getJson('/api/admin/users'.$query)->assertOk()->json($kunci))->firstWhere('id', $u->id);
            $this->assertSame(['6281234567890', true], [$baris['no_wa'], $baris['wa_donasi']]);
        }

        // Menyimpan ulang tanpa mengubah centang tidak menggeser awalnya; klien lama tidak menghapus nomor.
        $this->travel(1)->hours();
        $this->patchJson("/api/admin/users/{$u->id}", ['no_wa' => '6281234567890', 'wa_donasi' => true])->assertOk();
        $this->patchJson("/api/admin/users/{$u->id}", ['name' => 'Nama Baru'])->assertOk()->assertJsonPath('no_wa', '6281234567890');
        $this->assertTrue($sejak->eq($u->fresh()->wa_donasi_sejak));

        $this->patchJson("/api/admin/users/{$u->id}", ['wa_donasi' => false])->assertOk()->assertJsonPath('wa_donasi', false);
        $this->assertSame('6281234567890', $u->fresh()->no_wa);
    }

    public function test_nomor_tidak_sah_ganda_atau_kosong_ditolak(): void
    {
        Sanctum::actingAs(User::where('email', 'admin@vihara.test')->firstOrFail());
        [$a, $b] = User::where('email', '!=', 'admin@vihara.test')->orderBy('id')->limit(2)->get();

        $this->patchJson("/api/admin/users/{$a->id}", ['no_wa' => 'bukan nomor'])->assertStatus(422)->assertJsonValidationErrors('no_wa');
        $this->patchJson("/api/admin/users/{$a->id}", ['wa_donasi' => true])->assertStatus(422)->assertJsonValidationErrors('no_wa');
        $this->patchJson("/api/admin/users/{$a->id}", ['no_wa' => '081234567890', 'wa_donasi' => true])->assertOk();
        $this->patchJson("/api/admin/users/{$b->id}", ['no_wa' => '+62 812 3456 7890'])->assertStatus(422)->assertJsonValidationErrors('no_wa');
        $this->patchJson("/api/admin/users/{$a->id}", ['no_wa' => null, 'wa_donasi' => true])->assertStatus(422);
        $this->patchJson("/api/admin/users/{$a->id}", ['no_wa' => ''])->assertStatus(422);
        $this->patchJson("/api/admin/users/{$a->id}", ['no_wa' => '', 'wa_donasi' => false])->assertOk()->assertJsonPath('no_wa', null);

        $baru = ['name' => 'Baru', 'email' => 'baru@vihara.test', 'password' => 'rahasia-uji', 'role' => 'viewer', 'scope_type' => 'global'];
        $this->postJson('/api/admin/users', $baru + ['no_wa' => 'x'])->assertStatus(422);
        $this->postJson('/api/admin/users', $baru + ['no_wa' => '081234567890', 'wa_donasi' => true])
            ->assertStatus(201)->assertJsonPath('no_wa', '6281234567890')->assertJsonPath('wa_donasi', true);
    }

    public function test_nomor_tidak_ikut_terkirim_di_luar_halaman_pengguna(): void
    {
        $u = $this->penerima();
        $this->assertArrayNotHasKey('no_wa', $u->fresh()->toArray());
        Sanctum::actingAs($u);
        $this->assertStringNotContainsString($u->no_wa, $this->getJson('/api/auth/me')->getContent());
    }

    public function test_di_komputer_pengembang_tidak_ada_pesan_keluar(): void
    {
        $this->app['env'] = 'local';
        $this->assertTrue((new WhatsApp)->kirim('6281200000001', 'uji'));
        $this->app['env'] = 'testing';
        $this->assertSame([], $this->pesan());
    }
}
