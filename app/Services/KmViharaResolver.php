<?php

namespace App\Services;

use App\Models\Vihara;
use Illuminate\Support\Facades\Log;

/**
 * Menentukan organisasi Finance Organisasi untuk satu webhook KM.
 *
 * Kunci utamanya `vihara_ulid` (ULID organisasi di KalyanaMitta), karena kode
 * V-NNN dinomori sendiri-sendiri oleh Finance KM dan Finance Organisasi:
 * "V-002" di dua sistem bisa organisasi yang berbeda. Urutannya:
 *
 *  1. ULID sudah tertaut (viharas.km_ulid) → organisasi itu. Kode KM diabaikan.
 *  2. ULID belum tertaut, tapi ada organisasi dengan kode DAN nama yang sama
 *     dan belum tertaut ke ULID lain → organisasi itu, lalu ULID-nya
 *     ditautkan. Kode saja tidak cukup (bisa kebetulan sama).
 *  3. Selain itu → null. Satu environment bisa berisi beberapa yayasan dan
 *     data KM tidak menyebut yayasan, jadi organisasi TIDAK dibuat otomatis:
 *     webhook-nya ditahan dan admin memetakannya (KmPendingController).
 *
 * Payload lama tanpa `vihara_ulid` tetap dicari lewat kode (masa peralihan).
 */
class KmViharaResolver
{
    /**
     * @return array{vihara: ?Vihara, linked: bool}
     */
    public static function resolve(?string $ulid, ?string $code, ?string $name): array
    {
        $ulid = $ulid !== null && trim($ulid) !== '' ? strtoupper(trim($ulid)) : null;
        $code = $code !== null && trim($code) !== '' ? trim($code) : null;

        if ($ulid === null) {
            $vihara = $code !== null ? Vihara::where('code', $code)->first() : null;

            return ['vihara' => $vihara, 'linked' => false];
        }

        if ($vihara = Vihara::where('km_ulid', $ulid)->first()) {
            return ['vihara' => $vihara, 'linked' => false];
        }

        if ($code !== null && $name !== null) {
            $candidate = Vihara::where('code', $code)->whereNull('km_ulid')->first();
            if ($candidate && self::sameName($candidate->name, $name)) {
                $candidate->update(['km_ulid' => $ulid]);
                Log::info('KM webhook: organisasi ditautkan ke ULID KM', [
                    'vihara_id' => $candidate->id, 'code' => $candidate->code, 'km_ulid' => $ulid,
                ]);

                return ['vihara' => $candidate, 'linked' => true];
            }
        }

        return ['vihara' => null, 'linked' => false];
    }

    public static function sameName(string $a, string $b): bool
    {
        return self::normName($a) === self::normName($b);
    }

    public static function normName(string $v): string
    {
        return preg_replace('/\s+/u', ' ', mb_strtolower(trim($v)));
    }
}
