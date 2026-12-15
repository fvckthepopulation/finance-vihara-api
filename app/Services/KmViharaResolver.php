<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\Vihara;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Menentukan vihara Vihara Finance untuk satu webhook KM.
 *
 * Kunci utamanya `vihara_ulid` (ULID organisasi di KalyanaMitta), karena kode
 * V-NNN dinomori sendiri-sendiri oleh Finance KM dan Vihara Finance: "V-002"
 * di dua sistem bisa vihara yang berbeda. Urutannya:
 *
 *  1. ULID sudah tertaut (viharas.km_ulid) → vihara itu. Kode dari KM diabaikan.
 *  2. ULID belum tertaut, tapi ada vihara dengan kode DAN nama yang sama dan
 *     belum tertaut ke ULID lain → vihara itu, lalu ULID-nya ditautkan.
 *     Kode saja tidak cukup (bisa kebetulan sama untuk vihara lain).
 *  3. Selain itu → vihara baru didaftarkan otomatis: kode V-NNN dari
 *     penomoran Vihara Finance, nama dari KM, yayasan pertama, belum
 *     diverifikasi. Uangnya memang sudah diterima, jadi donasi tetap dicatat;
 *     admin merapikan yayasan & memverifikasi di Master Vihara.
 *
 * Payload lama tanpa `vihara_ulid` tetap dicari lewat kode (masa peralihan).
 */
class KmViharaResolver
{
    /**
     * @return array{vihara: ?Vihara, registered: bool, linked: bool}
     */
    public static function resolve(?string $ulid, ?string $code, ?string $name): array
    {
        $ulid = $ulid !== null && trim($ulid) !== '' ? strtoupper(trim($ulid)) : null;
        $code = $code !== null && trim($code) !== '' ? trim($code) : null;

        if ($ulid === null) {
            $vihara = $code !== null ? Vihara::where('code', $code)->first() : null;

            return ['vihara' => $vihara, 'registered' => false, 'linked' => false];
        }

        if ($vihara = Vihara::where('km_ulid', $ulid)->first()) {
            return ['vihara' => $vihara, 'registered' => false, 'linked' => false];
        }

        if ($code !== null && $name !== null) {
            $candidate = Vihara::where('code', $code)->whereNull('km_ulid')->first();
            if ($candidate && self::sameName($candidate->name, $name)) {
                $candidate->update(['km_ulid' => $ulid]);
                Log::info('KM webhook: vihara ditautkan ke ULID KM', [
                    'vihara_id' => $candidate->id, 'code' => $candidate->code, 'km_ulid' => $ulid,
                ]);

                return ['vihara' => $candidate, 'registered' => false, 'linked' => true];
            }
        }

        try {
            $vihara = DB::transaction(fn () => Vihara::create([
                'entity_id' => Entity::query()->orderBy('id')->value('id'),
                'code' => Vihara::nextCode(),
                'km_ulid' => $ulid,
                'name' => $name !== null && trim($name) !== '' ? trim($name) : "Organisasi KM {$ulid}",
                'active' => true,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Webhook lain baru saja mendaftarkan ULID yang sama.
            return ['vihara' => Vihara::where('km_ulid', $ulid)->first(), 'registered' => false, 'linked' => false];
        }

        Log::warning('KM webhook: vihara baru didaftarkan otomatis — rapikan yayasan & verifikasi di Master Vihara', [
            'vihara_id' => $vihara->id, 'code' => $vihara->code, 'km_ulid' => $ulid, 'name' => $vihara->name,
        ]);

        return ['vihara' => $vihara, 'registered' => true, 'linked' => false];
    }

    private static function sameName(string $a, string $b): bool
    {
        $norm = fn (string $v) => preg_replace('/\s+/u', ' ', mb_strtolower(trim($v)));

        return $norm($a) === $norm($b);
    }
}
