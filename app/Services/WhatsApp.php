<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Pengirim WhatsApp lewat MaxChat (layanan yang sama dengan aplikasi KM). */
class WhatsApp
{
    /** @param string $nomor hasil {@see self::rapikan()} */
    public function kirim(string $nomor, string $pesan): bool
    {
        // Di komputer pengembang tidak ada pesan sungguhan yang keluar; isinya dibaca dari log.
        if (app()->environment('local') && ! config('services.maxchat.kirim_di_lokal')) {
            Log::info('WA (lokal, tidak dikirim) ke '.self::samarkan($nomor).': '.$pesan);

            return true;
        }
        $url = (string) config('services.maxchat.url');
        $token = (string) config('services.maxchat.token');
        if ($url === '' || $token === '') {
            Log::warning('WA: MAXCHAT_ID_API_MESSAGE / MAXCHAT_ID_TOKEN belum diatur.');

            return false;
        }

        // Isi pesan dan nomor lengkap tidak pernah ditulis ke log di luar lokal.
        try {
            $r = Http::withToken($token)->acceptJson()->timeout((int) config('services.maxchat.timeout', 10))
                ->post($url, ['to' => $nomor, 'type' => 'text', 'text' => $pesan, 'useTyping' => false]);
        } catch (\Throwable $e) {
            Log::warning('WA: gagal menghubungi layanan', ['error' => $e::class]);

            return false;
        }
        if ($r->successful() && (in_array($r->json('status'), ['pending', 'delivered', 'queue'], true) || $r->json('success') === true)) {
            return true;
        }
        Log::warning('WA: ditolak layanan', ['http' => $r->status(), 'status' => $r->json('status')]);

        return false;
    }

    /** "0812-3456 7890" / "+62 812…" → "6281234567890"; null bila bukan nomor yang sah. */
    public static function rapikan(?string $nomor): ?string
    {
        $raw = trim((string) $nomor);
        if (! preg_match('/^\+?[\d\s().-]+$/', $raw)) {
            return null;
        }
        $d = preg_replace('/\D+/', '', $raw);
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        } elseif (str_starts_with($d, '0')) {
            $d = '62'.substr($d, 1);
        }

        return preg_match('/^[1-9]\d{8,14}$/', $d) ? $d : null;
    }

    /** "6281234567890" → "08••••••7890". */
    public static function samarkan(string $nomor): string
    {
        $depan = str_starts_with($nomor, '62') ? '0'.substr($nomor, 2, 1) : '+'.substr($nomor, 0, 2);

        return $depan.'••••••'.substr($nomor, -4);
    }
}
