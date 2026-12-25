<?php

namespace Tests\Feature;

use App\Models\KmDonation;
use App\Models\User;
use App\Models\Vihara;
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
 * Kabar WhatsApp ke admin saat donasi KM sudah dibayar: satu pesan ringkas,
 * dijeda, tidak malam hari, dan hanya untuk organisasi yang boleh dilihat.
 *
 * Migrasi khusus Postgres: DB_CONNECTION=pgsql DB_DATABASE=vihara_finance_test.
 */
class WaDonasiMasukTest extends TestCase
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

    private function donasi(int $id, int $nominal = 100000, ?int $komisi = 2500, array $lain = []): KmDonation
    {
        $this->postJson('/api/webhooks/km/donations/paid', ['donation' => $lain + [
            'km_donation_id' => $id, 'ref' => "KM-DON-{$id}", 'vihara_code' => 'VVG',
            'category' => 'dana_operasional', 'name' => 'Puja Bakti', 'donor_name' => 'Umat Rahasia', 'donor_phone' => '081299998888',
            'amount' => $nominal, 'komisi' => $komisi, 'paid_at' => now()->toIso8601String(),
        ]], ['Authorization' => 'Bearer '.self::TOKEN])->assertSuccessful();

        return KmDonation::where('km_donation_id', $id)->firstOrFail();
    }

    private function jalankan(): void
    {
        $this->artisan('wa:kabar-donasi')->assertSuccessful();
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

    public function test_donasi_pertama_langsung_dikabarkan_tanpa_data_donatur(): void
    {
        $this->penerima();
        $this->donasi(1, 500000, 10000);
        $this->jalankan();

        $this->assertCount(1, $this->pesan());
        $this->assertSame('6281200000001', $this->pesan()[0]['to']);
        $this->assertSame(implode("\n", [
            '*Finance Organisasi*',
            '1 donasi baru sudah dibayar',
            '• '.$this->kode('VVG')->name.': 1 donasi, Rp 500.000 (neto Rp 490.000)',
            'Uangnya masih di KalyanaMitta, belum masuk rekening.',
            'Cek di menu Penerimaan Dana Umat.',
        ]), $this->pesan()[0]['text']);
    }

    public function test_donasi_yang_sama_tidak_dikabarkan_dua_kali(): void
    {
        $this->penerima();
        $this->donasi(1);
        $this->jalankan();
        $this->donasi(1); // KM mengirim ulang donasi yang sama
        $this->travel(4)->hours();
        $this->jalankan();

        $this->assertCount(1, $this->pesan());
    }

    public function test_donasi_selama_jeda_digabung_jadi_satu_rangkuman(): void
    {
        $this->penerima();
        $this->donasi(1);
        $this->jalankan();
        $this->travelTo('2026-08-20 10:30:00');
        $this->donasi(2, 200000, 5000);
        $this->travelTo('2026-08-20 12:59:00');
        $this->donasi(3, 300000, 7500);
        $this->jalankan();
        $this->assertCount(1, $this->pesan(), 'Masih dalam jeda 3 jam.');

        $this->travelTo('2026-08-20 13:00:00');
        $this->jalankan();
        $this->assertCount(2, $this->pesan());
        $this->assertStringContainsString('2 donasi baru sudah dibayar sejak 10.30', $this->pesan()[1]['text']);
        $this->assertStringContainsString('2 donasi, Rp 500.000 (neto Rp 487.500)', $this->pesan()[1]['text']);
    }

    public function test_malam_tidak_ada_pesan_dan_dirangkum_jam_tujuh(): void
    {
        $this->penerima();
        $this->travelTo('2026-08-20 21:00:00');
        $this->donasi(1);
        $this->jalankan();
        $this->travelTo('2026-08-21 06:59:00');
        $this->donasi(2);
        $this->jalankan();
        $this->assertCount(0, $this->pesan());

        $this->travelTo('2026-08-21 07:00:00');
        $this->jalankan();
        $this->assertCount(1, $this->pesan());
        $this->assertStringContainsString('2 donasi baru sudah dibayar sejak kemarin 21.00', $this->pesan()[0]['text']);
    }

    public function test_seramai_apa_pun_paling_banyak_lima_pesan_sehari(): void
    {
        $this->penerima();
        $id = 0;
        for ($jam = Carbon::parse('2026-08-21 00:00:00'); $jam->lt('2026-08-22 00:00:00'); $jam = $jam->copy()->addMinutes(20)) {
            $this->travelTo($jam);
            $this->donasi(++$id);
            $this->jalankan();
        }

        $this->assertCount(5, $this->pesan());
    }

    public function test_hanya_organisasi_yang_boleh_dilihat(): void
    {
        $lain = Vihara::where('code', '!=', 'VVG')->orderBy('id')->firstOrFail();
        $u = $this->penerima('admin@vihara.test', '6281200000001');
        $terbatas = User::factory()->create(['scope_type' => User::SCOPE_VIHARA, 'active' => true]);
        $terbatas->syncRoles(['admin_vihara']);
        $terbatas->viharas()->sync([$lain->id]);
        $terbatas->forceFill(['no_wa' => '6281200000002', 'wa_donasi_sejak' => now()])->save();

        $this->donasi(1, 100000);
        $this->jalankan();
        $this->assertSame([$u->no_wa], array_column($this->pesan(), 'to'), 'Donasi VVG bukan urusan admin organisasi lain.');

        $this->travel(3)->hours();
        $this->donasi(2, 700000, 0, ['vihara_code' => $lain->code]);
        $this->donasi(3, 100000);
        $this->jalankan();
        $semua = collect($this->pesan())->slice(1)->keyBy('to');
        $this->assertStringContainsString($lain->name, $semua['6281200000002']['text']);
        $this->assertStringNotContainsString($this->kode('VVG')->name, $semua['6281200000002']['text']);
        $this->assertStringNotContainsString('total', $semua['6281200000002']['text']);
        // Yang melihat dua organisasi mendapat keduanya, terbesar dulu.
        $this->assertStringContainsString('2 donasi baru sudah dibayar sejak 13.00, total Rp 800.000', $semua['6281200000001']['text']);
        $this->assertLessThan(
            strpos($semua['6281200000001']['text'], $this->kode('VVG')->name),
            strpos($semua['6281200000001']['text'], $lain->name),
        );
    }

    public function test_akun_nonaktif_tanpa_hak_atau_tanpa_centang_tidak_dikabari(): void
    {
        $this->penerima()->forceFill(['active' => false])->save();
        $tanpaHak = User::factory()->create(['scope_type' => User::SCOPE_GLOBAL, 'active' => true]);
        $tanpaHak->forceFill(['no_wa' => '6281200000003', 'wa_donasi_sejak' => now()])->save();
        $tanpaCentang = User::where('email', '!=', 'admin@vihara.test')->whereKeyNot($tanpaHak->id)->firstOrFail();
        $tanpaCentang->forceFill(['no_wa' => '6281200000004', 'active' => true])->save();

        $this->donasi(1);
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_donasi_sebelum_dicentang_tidak_ikut(): void
    {
        $this->donasi(1);
        $this->travel(5)->minutes();
        $this->penerima();
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_donasi_yang_penerimaannya_dibatalkan_tidak_dikabarkan(): void
    {
        $this->penerima();
        $this->donasi(1)->penerimaan->update(['status' => 'cancelled']);
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_gagal_kirim_dicoba_lagi_dan_tetap_digabung(): void
    {
        $this->penerima();
        $this->http = 503;
        $this->donasi(1);
        $this->jalankan();
        $this->travel(1)->minutes();
        $this->jalankan();
        $this->assertCount(1, $this->pesan(), 'Tidak dicoba tiap menit.');

        $this->donasi(2);
        $this->http = 200;
        $this->travel(14)->minutes();
        $this->jalankan();
        $this->assertCount(2, $this->pesan());
        $this->assertStringContainsString('2 donasi baru', $this->pesan()[1]['text']);
        $this->assertSame(2, KmDonation::count(), 'Donasinya tetap tercatat.');
    }

    public function test_donasi_lebih_dari_sehari_tidak_disusulkan(): void
    {
        $this->penerima();
        $this->http = 503;
        $this->donasi(1);
        $this->jalankan();
        $this->http = 200;
        $this->travel(25)->hours();
        $this->jalankan();
        $this->assertCount(1, $this->pesan());
    }

    public function test_saklar_mati_tidak_mengirim_apa_pun(): void
    {
        config(['services.wa_donasi.aktif' => false]);
        $this->penerima();
        $this->donasi(1);
        $this->jalankan();
        $this->assertSame([], $this->pesan());
    }

    public function test_potongan_belum_diketahui_neto_tidak_ditebak(): void
    {
        $this->penerima();
        $this->donasi(1, 100000, 2500);
        $this->donasi(2, 100000, null);
        $this->jalankan();
        $this->assertStringContainsString('2 donasi, Rp 200.000'."\n", $this->pesan()[0]['text']);
        $this->assertStringNotContainsString('neto', $this->pesan()[0]['text']);
    }

    public function test_sudah_ditransfer_tidak_ditulis_masih_di_kalyanamitta(): void
    {
        $this->penerima();
        $this->donasi(1);
        $this->donasi(2)->update(['status' => KmDonation::STATUS_DITRANSFER]);
        $this->jalankan();
        $this->assertStringContainsString('2 donasi baru', $this->pesan()[0]['text']);
        $this->assertStringNotContainsString('Uangnya masih', $this->pesan()[0]['text']);
    }

    public function test_banyak_organisasi_diringkas_lima_terbesar(): void
    {
        $this->penerima();
        $asal = $this->kode('VVG');
        for ($i = 1; $i <= 7; $i++) {
            $v = $asal->replicate();
            $v->forceFill(['code' => "UJI-{$i}", 'name' => "Organisasi Uji {$i}", 'km_ulid' => null]);
            $v->save();
            $this->donasi($i, $i * 100000, 0)->update(['vihara_id' => $v->id]);
        }
        $this->jalankan();

        $teks = $this->pesan()[0]['text'];
        $this->assertSame(6, substr_count($teks, '•'));
        $this->assertStringContainsString('Organisasi Uji 3', $teks);
        $this->assertStringNotContainsString('Organisasi Uji 2:', $teks);
        $this->assertStringContainsString('• 2 organisasi lain: 2 donasi, Rp 300.000', $teks);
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
