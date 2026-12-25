<?php

namespace App\Services;

use App\Models\KmDonation;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kabar WhatsApp ke admin: ada donasi KM yang sudah dibayar.
 *
 * Dibaca dari km_donations oleh penjadwal, bukan dipicu webhook, jadi gagal
 * kirim tidak pernah menyentuh pencatatan donasinya. Supaya tidak jadi spam,
 * tiap penerima mendapat satu rangkuman per jeda (3 jam) dan tidak ada kiriman
 * malam (21.00–07.00): paling banyak 5 pesan sehari, berapa pun donasinya.
 */
class KabarDonasiMasuk
{
    /** Layanan WA gagal → dicoba lagi setelah sekian menit. */
    private const COBA_LAGI_MENIT = 15;

    /** Donasi yang belum sempat dikabarkan selama ini tidak disusulkan lagi. */
    private const BATAS_JAM = 24;

    /** Organisasi yang ditulis satu per satu; sisanya diringkas. */
    private const MAKS_ORGANISASI = 5;

    public function __construct(private WhatsApp $wa) {}

    public static function aktif(): bool
    {
        return (bool) config('services.wa_donasi.aktif');
    }

    /** @return int jumlah pesan terkirim */
    public function kirim(): int
    {
        $kini = now();
        if (! self::aktif() || self::jamTenang($kini)) {
            return 0;
        }

        $n = 0;
        User::query()->where('active', true)->whereNotNull('no_wa')->whereNotNull('wa_donasi_sejak')->orderBy('id')
            ->each(function (User $u) use ($kini, &$n) {
                if ($this->kirimKe($u, $kini)) {
                    $n++;
                }
            });

        return $n;
    }

    private function kirimKe(User $u, CarbonInterface $kini): bool
    {
        if ($u->wa_donasi_gagal_at?->gt($kini->copy()->subMinutes(self::COBA_LAGI_MENIT))) {
            return false;
        }
        $terakhir = DB::table('wa_notif_donasi')->where('user_id', $u->id)->max('terkirim_at');
        $jeda = (int) config('services.wa_donasi.jeda_menit', 180);
        if ($terakhir !== null && Carbon::parse($terakhir)->gt($kini->copy()->subMinutes($jeda))) {
            return false;
        }
        if (! $u->can('penerimaan.view')) {
            return false;
        }
        $donasi = $this->belumDikabarkan($u, $kini);
        if ($donasi->isEmpty()) {
            return false;
        }

        if (! $this->wa->kirim($u->no_wa, self::pesan($donasi, $kini))) {
            DB::table('users')->where('id', $u->id)->update(['wa_donasi_gagal_at' => $kini]);

            return false;
        }
        DB::transaction(function () use ($u, $donasi, $kini) {
            foreach ($donasi->chunk(500) as $bagian) {
                DB::table('wa_notif_donasi')->insertOrIgnore($bagian->map(fn (KmDonation $d) => [
                    'user_id' => $u->id, 'km_donation_id' => $d->id, 'terkirim_at' => $kini,
                ])->values()->all());
            }
            DB::table('users')->where('id', $u->id)->update(['wa_donasi_gagal_at' => null]);
        });

        return true;
    }

    /** @return Collection<int, KmDonation> donasi di organisasi yang SEKARANG boleh dilihat pengguna ini */
    private function belumDikabarkan(User $u, CarbonInterface $kini): Collection
    {
        $viharaIds = $u->allowedViharaIds();

        return KmDonation::query()
            ->with('vihara:id,name')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->where('created_at', '>=', $u->wa_donasi_sejak->max($kini->copy()->subHours(self::BATAS_JAM)))
            ->whereHas('penerimaan', fn ($q) => $q->where('status', 'posted'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('wa_notif_donasi as w')
                ->whereColumn('w.km_donation_id', 'km_donations.id')->where('w.user_id', $u->id))
            ->orderBy('id')
            ->get(['id', 'vihara_id', 'amount', 'komisi', 'status', 'paid_at']);
    }

    /**
     * Tanpa nama atau nomor donatur: pesannya lewat layanan pihak ketiga.
     *
     * @param  Collection<int, KmDonation>  $donasi
     */
    public static function pesan(Collection $donasi, CarbonInterface $kini): string
    {
        $organisasi = $donasi->groupBy('vihara_id')->sortByDesc(fn (Collection $d) => $d->sum('amount'))->values();
        $tampil = $organisasi->take(self::MAKS_ORGANISASI);
        $sisa = $organisasi->slice(self::MAKS_ORGANISASI);

        $judul = $donasi->count().' donasi baru sudah dibayar';
        if ($donasi->count() > 1) {
            $judul .= ' sejak '.self::waktu($donasi->min('paid_at'), $kini);
        }
        if ($organisasi->count() > 1) {
            $judul .= ', total '.self::rp((float) $donasi->sum('amount'));
        }

        $baris = ['*Finance Organisasi*', $judul];
        foreach ($tampil as $d) {
            $baris[] = '• '.($d->first()->vihara?->name ?? 'Organisasi').': '.self::ringkas($d);
        }
        if ($sisa->isNotEmpty()) {
            $baris[] = "• {$sisa->count()} organisasi lain: ".self::ringkas($sisa->flatten(1));
        }
        if ($donasi->every(fn (KmDonation $d) => $d->status === KmDonation::STATUS_PAID)) {
            $baris[] = 'Uangnya masih di KalyanaMitta, belum masuk rekening.';
        }
        $baris[] = 'Cek di menu Penerimaan Dana Umat.';

        return implode("\n", $baris);
    }

    /** Neto hanya ditulis bila potongan semua donasinya sudah diketahui. */
    private static function ringkas(Collection $d): string
    {
        $total = (float) $d->sum('amount');
        $neto = $d->contains(fn (KmDonation $x) => $x->komisi === null)
            ? '' : ' (neto '.self::rp($total - (float) $d->sum('komisi')).')';

        return "{$d->count()} donasi, ".self::rp($total).$neto;
    }

    private static function waktu(CarbonInterface $t, CarbonInterface $kini): string
    {
        $t = $t->copy()->setTimezone(config('app.timezone'));

        return match (true) {
            $t->isSameDay($kini) => $t->format('H.i'),
            $t->isSameDay($kini->copy()->subDay()) => 'kemarin '.$t->format('H.i'),
            default => $t->format('d-m-Y H.i'),
        };
    }

    private static function jamTenang(CarbonInterface $kini): bool
    {
        $mulai = (int) config('services.wa_donasi.tenang_mulai', 21);
        $selesai = (int) config('services.wa_donasi.tenang_selesai', 7);
        $jam = (int) $kini->format('G');

        return $mulai > $selesai ? ($jam >= $mulai || $jam < $selesai) : ($jam >= $mulai && $jam < $selesai);
    }

    private static function rp(float $n): string
    {
        return 'Rp '.number_format($n, 0, ',', '.');
    }
}
