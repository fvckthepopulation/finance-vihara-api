<?php

namespace App\Services;

use App\Models\KmSettlement;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kabar WhatsApp ke admin: Finance KM sudah mentransfer & settle, jadi uangnya
 * perlu dicari di rekening koran. Donasi yang baru dibayar umat sengaja tidak
 * dikabarkan.
 *
 * Dibaca dari km_settlements oleh penjadwal, bukan dipicu webhook, jadi gagal
 * kirim tidak pernah menyentuh pencatatan transfernya. Settle yang berdekatan
 * digabung (jeda 30 menit) dan tidak ada kiriman malam (21.00–07.00).
 */
class KabarTransferKm
{
    /** Layanan WA gagal → dicoba lagi setelah sekian menit. */
    private const COBA_LAGI_MENIT = 15;

    /** Transfer yang belum sempat dikabarkan selama ini tidak disusulkan lagi. */
    private const BATAS_HARI = 7;

    /** Transfer yang ditulis satu per satu; sisanya diringkas. */
    private const MAKS_TRANSFER = 5;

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
        $terakhir = DB::table('wa_notif_transfer')->where('user_id', $u->id)->max('terkirim_at');
        $jeda = (int) config('services.wa_donasi.jeda_menit', 30);
        if ($terakhir !== null && Carbon::parse($terakhir)->gt($kini->copy()->subMinutes($jeda))) {
            return false;
        }
        if (! $u->can('penerimaan.view')) {
            return false;
        }
        $transfer = $this->belumDikabarkan($u, $kini);
        if ($transfer->isEmpty()) {
            return false;
        }

        if (! $this->wa->kirim($u->no_wa, self::pesan($transfer))) {
            DB::table('users')->where('id', $u->id)->update(['wa_donasi_gagal_at' => $kini]);

            return false;
        }
        DB::transaction(function () use ($u, $transfer, $kini) {
            DB::table('wa_notif_transfer')->insertOrIgnore($transfer->map(fn (KmSettlement $t) => [
                'user_id' => $u->id, 'km_settlement_id' => $t->id, 'terkirim_at' => $kini,
            ])->values()->all());
            DB::table('users')->where('id', $u->id)->update(['wa_donasi_gagal_at' => null]);
        });

        return true;
    }

    /** @return Collection<int, KmSettlement> transfer yang masih harus dicocokkan, di organisasi yang SEKARANG boleh dilihat pengguna ini */
    private function belumDikabarkan(User $u, CarbonInterface $kini): Collection
    {
        $viharaIds = $u->allowedViharaIds();

        return KmSettlement::query()
            ->with(['vihara:id,name', 'bankAccount:id,bank_name,account_number'])
            ->withCount('donations')
            ->when($viharaIds !== null, fn ($q) => $q->whereIn('vihara_id', $viharaIds))
            ->where('status', KmSettlement::STATUS_MENUNGGU_REKON)
            ->where('created_at', '>=', $u->wa_donasi_sejak->max($kini->copy()->subDays(self::BATAS_HARI)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('wa_notif_transfer as w')
                ->whereColumn('w.km_settlement_id', 'km_settlements.id')->where('w.user_id', $u->id))
            ->orderBy('id')
            ->get();
    }

    /**
     * Nominal utamanya neto: itu yang dicari di rekening koran. Tanpa nama
     * donatur dan nomor rekening lengkap: pesannya lewat layanan pihak ketiga.
     *
     * @param  Collection<int, KmSettlement>  $transfer
     */
    public static function pesan(Collection $transfer): string
    {
        $baris = ['*Finance Organisasi*'];
        $total = self::rp((float) $transfer->sum('net'));

        if ($transfer->count() === 1) {
            $t = $transfer->first();
            $baris[] = "KalyanaMitta sudah mentransfer {$total}";
            $baris[] = '• '.self::organisasi($t).": {$t->ref}, ".self::isi($t);
            if ($t->bankAccount) {
                $baris[] = 'Ke rekening '.self::rekening($t);
            }
        } else {
            $baris[] = "KalyanaMitta sudah mengirim {$transfer->count()} transfer, total {$total}";
            foreach ($transfer->take(self::MAKS_TRANSFER) as $t) {
                $baris[] = '• '.self::organisasi($t).": {$t->ref}, masuk ".self::rp((float) $t->net)
                    .($t->bankAccount ? ' ke '.self::rekening($t) : '').' ('.self::isi($t).')';
            }
            $sisa = $transfer->slice(self::MAKS_TRANSFER);
            if ($sisa->isNotEmpty()) {
                $baris[] = "• {$sisa->count()} transfer lain, masuk ".self::rp((float) $sisa->sum('net'));
            }
        }
        $baris[] = 'Cek rekening korannya, lalu cocokkan di menu Rekonsiliasi.';

        return implode("\n", $baris);
    }

    private static function organisasi(KmSettlement $t): string
    {
        return $t->vihara?->name ?? 'Organisasi';
    }

    /** "2 donasi Rp 150.000, komisi Rp 7.500" */
    private static function isi(KmSettlement $t): string
    {
        $komisi = (float) $t->komisi;

        return "{$t->donations_count} donasi ".self::rp((float) $t->gross)
            .($komisi > 0 ? ', komisi '.self::rp($komisi) : '');
    }

    /** "BCA ••••8888" */
    private static function rekening(KmSettlement $t): string
    {
        $bank = trim((string) preg_replace('/^bank\s+/i', '', (string) $t->bankAccount->bank_name));

        return trim($bank.' ••••'.substr((string) preg_replace('/\D+/', '', (string) $t->bankAccount->account_number), -4));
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
