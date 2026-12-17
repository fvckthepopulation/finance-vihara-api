<?php

namespace App\Services;

use App\Models\KmRekonOutbox;
use App\Models\KmSettlement;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kabar ke KM API: settlement KM sudah direkon vihara → donasinya tampil
 * "Selesai" di aplikasi KM.
 *
 *  - enqueue()       dipanggil KmSettlementPosting saat settlement dibukukan
 *                    (approve rekonsiliasi, dalam transaksi yang sama).
 *  - batalkan()      dipanggil saat approve-nya dibatalkan: kabar yang belum
 *                    terkirim dibuang, yang sudah terkirim disusul kabar
 *                    "unreconciled" (PATH_BATAL).
 *  - kirimTertunda() mengirim baris pending; dipanggil sesudah approve /
 *                    batal approve dan oleh command km:kirim-kabar-rekon.
 *  - backfill()      mengantrekan settlement settled yang belum punya baris.
 *
 * Saklar services.km_api.recon_feedback_enabled (KM_RECON_FEEDBACK_ENABLED,
 * default mati): selama mati, kabar hanya diantrekan. Gagal kirim tidak pernah
 * menggagalkan rekonsiliasi; baris tetap pending dan dicoba lagi.
 */
class KmRekonNotifier
{
    public const PATH = '/api/v1/vihara-finance/donations/reconciled';

    /** Kabar pembatalan: donasinya kembali "belum selesai" di aplikasi KM. */
    public const PATH_BATAL = '/api/v1/vihara-finance/donations/unreconciled';

    public static function enqueue(KmSettlement $settlement, string $reconciledDate): ?KmRekonOutbox
    {
        $terakhir = self::terakhir($settlement);
        // Dibatalkan lalu di-approve lagi sebelum pembatalannya terkirim:
        // keduanya saling meniadakan — KM tetap tahu "sudah direkon".
        if ($terakhir?->jenis === KmRekonOutbox::JENIS_BATAL && $terakhir->status === KmRekonOutbox::STATUS_PENDING) {
            $terakhir->delete();

            return null;
        }
        if ($terakhir?->jenis === KmRekonOutbox::JENIS_REKON && $terakhir->status === KmRekonOutbox::STATUS_PENDING) {
            return $terakhir;
        }

        return KmRekonOutbox::create([
            'km_settlement_id' => $settlement->id,
            'ref' => $settlement->ref,
            'jenis' => KmRekonOutbox::JENIS_REKON,
            'payload' => [
                'ref' => $settlement->ref,
                'km_donation_ids' => self::donasi($settlement),
                'reconciled_at' => $reconciledDate,
            ],
            'status' => KmRekonOutbox::STATUS_PENDING,
            'attempts' => 0,
        ]);
    }

    /**
     * Rekon settlement dibatalkan. Kabar "sudah direkon" yang belum terkirim
     * cukup dibuang; yang sudah terkirim disusul kabar pembatalan.
     */
    public static function batalkan(KmSettlement $settlement, string $alasan): ?KmRekonOutbox
    {
        $terakhir = self::terakhir($settlement);
        if ($terakhir === null || $terakhir->jenis === KmRekonOutbox::JENIS_BATAL) {
            return null;
        }
        if ($terakhir->status === KmRekonOutbox::STATUS_PENDING) {
            $terakhir->delete();

            return null;
        }

        return KmRekonOutbox::create([
            'km_settlement_id' => $settlement->id,
            'ref' => $settlement->ref,
            'jenis' => KmRekonOutbox::JENIS_BATAL,
            'payload' => [
                'ref' => $settlement->ref,
                'km_donation_ids' => self::donasi($settlement),
                'reason' => mb_substr($alasan, 0, 255),
            ],
            'status' => KmRekonOutbox::STATUS_PENDING,
            'attempts' => 0,
        ]);
    }

    private static function terakhir(KmSettlement $settlement): ?KmRekonOutbox
    {
        return KmRekonOutbox::query()->where('km_settlement_id', $settlement->id)->orderByDesc('id')->first();
    }

    /** @return array<int, int> */
    private static function donasi(KmSettlement $settlement): array
    {
        return $settlement->donations()->pluck('km_donation_id')
            ->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    public static function backfill(): int
    {
        $n = 0;
        KmSettlement::query()
            ->where('status', KmSettlement::STATUS_SETTLED)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('km_rekon_outbox')
                ->whereColumn('km_rekon_outbox.km_settlement_id', 'km_settlements.id'))
            ->with('bankStatementLine')
            ->orderBy('id')
            ->each(function (KmSettlement $s) use (&$n) {
                $date = $s->bankStatementLine?->date?->toDateString()
                    ?? ($s->reconciled_at ?? $s->updated_at)->toDateString();
                self::enqueue($s, $date);
                $n++;
            });

        return $n;
    }

    public static function aktif(): bool
    {
        return (bool) config('services.km_api.recon_feedback_enabled')
            && (string) config('services.km_api.url') !== ''
            && (string) config('services.km_api.token') !== '';
    }

    /** @return int jumlah baris yang terkirim */
    public static function kirimTertunda(int $limit = 50): int
    {
        if (! self::aktif()) {
            return 0;
        }

        $sent = 0;
        $rows = KmRekonOutbox::query()
            ->where('status', KmRekonOutbox::STATUS_PENDING)
            ->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            if (self::kirim($row)) {
                $sent++;
            }
        }

        return $sent;
    }

    private static function kirim(KmRekonOutbox $row): bool
    {
        $path = $row->jenis === KmRekonOutbox::JENIS_BATAL ? self::PATH_BATAL : self::PATH;
        $url = rtrim((string) config('services.km_api.url'), '/').$path;
        $row->attempts = $row->attempts + 1;
        try {
            $res = Http::withToken((string) config('services.km_api.token'))
                ->acceptJson()
                ->timeout((int) config('services.km_api.timeout', 10))
                ->post($url, $row->payload);

            $row->last_response = $res->json() ?? ['body' => mb_substr($res->body(), 0, 500)];
            if ($res->successful()) {
                $row->status = KmRekonOutbox::STATUS_SENT;
                $row->sent_at = now();
                $row->last_error = null;
                $row->save();

                return true;
            }
            // 422 = isi ditolak KM; dicoba ulang pun tetap ditolak.
            if ($res->status() === 422) {
                $row->status = KmRekonOutbox::STATUS_FAILED;
            }
            $row->last_error = 'HTTP '.$res->status();
        } catch (Throwable $e) {
            $row->last_error = mb_substr($e->getMessage(), 0, 500);
        }
        $row->save();
        Log::warning('KmRekonNotifier: kabar rekon gagal dikirim', [
            'ref' => $row->ref, 'attempts' => $row->attempts, 'error' => $row->last_error,
        ]);

        return false;
    }
}
