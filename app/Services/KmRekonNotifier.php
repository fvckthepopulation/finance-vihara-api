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
 *                    (dalam transaksi yang sama) — satu baris per settlement.
 *  - kirimTertunda() mengirim baris pending; dipanggil sesudah rekonsiliasi
 *                    selesai dan oleh command km:kirim-kabar-rekon (terjadwal).
 *  - backfill()      mengantrekan settlement settled yang belum punya baris.
 *
 * Saklar services.km_api.recon_feedback_enabled (KM_RECON_FEEDBACK_ENABLED,
 * default mati): selama mati, kabar hanya diantrekan. Gagal kirim tidak pernah
 * menggagalkan rekonsiliasi; baris tetap pending dan dicoba lagi.
 */
class KmRekonNotifier
{
    public const PATH = '/api/v1/vihara-finance/donations/reconciled';

    public static function enqueue(KmSettlement $settlement, string $reconciledDate): KmRekonOutbox
    {
        $ids = $settlement->donations()->pluck('km_donation_id')
            ->map(fn ($v) => (int) $v)->sort()->values()->all();

        return KmRekonOutbox::firstOrCreate(
            ['km_settlement_id' => $settlement->id],
            [
                'ref' => $settlement->ref,
                'payload' => [
                    'ref' => $settlement->ref,
                    'km_donation_ids' => $ids,
                    'reconciled_at' => $reconciledDate,
                ],
                'status' => KmRekonOutbox::STATUS_PENDING,
                'attempts' => 0,
            ],
        );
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
        $url = rtrim((string) config('services.km_api.url'), '/').self::PATH;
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
