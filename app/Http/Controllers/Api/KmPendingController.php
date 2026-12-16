<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KmPendingEvent;
use App\Models\Vihara;
use App\Services\KmViharaResolver;
use App\Services\KmWebhookProcessor;
use App\Services\ViharaScopeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Organisasi KM yang belum dipetakan (km_pending_events).
 *
 * Operator sistem (izin km.map, hanya superadmin) melihat daftar ULID KM yang event-nya tertahan, lalu
 * memetakannya: tautkan ke organisasi yang sudah ada, atau buat organisasi
 * baru di yayasan yang dipilih. Setelah itu event diproses ulang sesuai
 * urutan masuk dan jurnalnya masuk ke yayasan organisasi tsb. Admin yayasan
 * hanya boleh memetakan ke yayasannya sendiri; menolak (bukan organisasi
 * environment ini) hanya admin tingkat global.
 */
class KmPendingController extends Controller
{
    private const ULID_RULE = '/^[0-9A-HJKMNP-TV-Z]{26}$/';

    public function index(Request $request): JsonResponse
    {
        $events = KmPendingEvent::query()
            ->whereIn('status', KmPendingEvent::OPEN)
            ->orderBy('id')
            ->get();

        $visible = ViharaScopeService::visibleViharasQuery($request->user())
            ->with('entity:id,code,legal_name')
            ->where('active', true)
            ->get(['id', 'code', 'name', 'entity_id', 'km_ulid', 'is_umum']);

        $groups = $events->groupBy('km_ulid')->map(function ($rows, $ulid) use ($visible) {
            $last = $rows->last();
            $name = $rows->pluck('vihara_name')->filter()->last();
            $code = $rows->pluck('vihara_code')->filter()->last();
            $linked = Vihara::with('entity:id,code,legal_name')->where('km_ulid', $ulid)->first(['id', 'code', 'name', 'entity_id']);
            $donations = $rows->where('event_type', KmPendingEvent::TYPE_DONATION_PAID);

            return [
                'km_ulid' => $ulid,
                'km_name' => $name,
                'km_code' => $code,
                'linked_vihara' => $linked,
                'donation_count' => $donations->count(),
                'donation_total' => round((float) $donations->sum(fn ($e) => (float) $e->amount), 2),
                'settlement_count' => $rows->where('event_type', KmPendingEvent::TYPE_SETTLEMENT)->count(),
                'failed_count' => $rows->where('status', KmPendingEvent::STATUS_GAGAL)->count(),
                'first_at' => $rows->first()->created_at,
                'last_at' => $last->created_at,
                'suggestions' => $linked ? [] : $this->suggestions($visible, $name, $code),
                'events' => $rows->map(fn (KmPendingEvent $e) => [
                    'id' => $e->id,
                    'event_type' => $e->event_type,
                    'ref' => $e->ref,
                    'amount' => $e->amount,
                    'status' => $e->status,
                    'last_error' => $e->last_error,
                    'created_at' => $e->created_at,
                ])->values(),
            ];
        })->values();

        return response()->json(['data' => $groups]);
    }

    /**
     * Petakan ULID KM: `vihara_id` (tautkan ke organisasi yang ada) atau
     * `entity_id` + `name` (buat organisasi baru), lalu proses ulang event.
     */
    public function map(Request $request, string $ulid): JsonResponse
    {
        $ulid = $this->ulid($ulid);
        $data = $request->validate([
            'vihara_id' => ['required_without:entity_id', 'nullable', 'integer', 'exists:viharas,id'],
            'entity_id' => ['required_without:vihara_id', 'nullable', 'integer', 'exists:entities,id'],
            'name' => ['required_with:entity_id', 'nullable', 'string', 'max:255'],
        ]);

        if (! KmPendingEvent::hasOpen($ulid)) {
            abort(404, 'Tidak ada event KM yang menunggu untuk ULID ini.');
        }

        $linkedElsewhere = Vihara::where('km_ulid', $ulid)->first();

        if (! empty($data['vihara_id'])) {
            $vihara = Vihara::findOrFail($data['vihara_id']);
            ViharaScopeService::guardRecord($request, (int) $vihara->id);
            if ($linkedElsewhere && $linkedElsewhere->id !== $vihara->id) {
                throw ValidationException::withMessages([
                    'vihara_id' => ["ULID ini sudah tertaut ke {$linkedElsewhere->code} — {$linkedElsewhere->name}."],
                ]);
            }
            if ($vihara->km_ulid !== null && $vihara->km_ulid !== $ulid) {
                throw ValidationException::withMessages([
                    'vihara_id' => ["{$vihara->code} sudah tertaut ke organisasi KM lain ({$vihara->km_ulid})."],
                ]);
            }
            if (! $vihara->active) {
                throw ValidationException::withMessages(['vihara_id' => ["{$vihara->code} tidak aktif."]]);
            }
            if ($vihara->is_umum) {
                throw ValidationException::withMessages([
                    'vihara_id' => ["{$vihara->code} adalah unit Umum/Pusat yayasan, bukan organisasi KM."],
                ]);
            }
            $vihara->update(['km_ulid' => $ulid]);
        } else {
            if ($linkedElsewhere) {
                throw ValidationException::withMessages([
                    'entity_id' => ["ULID ini sudah tertaut ke {$linkedElsewhere->code} — {$linkedElsewhere->name}."],
                ]);
            }
            ViharaScopeService::guardEntity($request, (int) $data['entity_id']);
            $vihara = Vihara::create([
                'entity_id' => (int) $data['entity_id'],
                'code' => Vihara::nextCode(),
                'name' => trim($data['name']),
                'km_ulid' => $ulid,
                'active' => true,
            ]);
        }

        Log::info('Organisasi KM dipetakan', [
            'km_ulid' => $ulid, 'vihara_id' => $vihara->id, 'code' => $vihara->code,
            'entity_id' => $vihara->entity_id, 'user_id' => $request->user()->id,
        ]);

        $result = $this->replay($ulid, $vihara, (int) $request->user()->id);

        return response()->json([
            'vihara' => $vihara->fresh()->load('entity:id,code,legal_name'),
            'processed' => $result['processed'],
            'failed' => $result['failed'],
            'events' => $result['events'],
        ]);
    }

    /** Tolak: organisasi KM ini bukan milik environment ini. Hanya global. */
    public function reject(Request $request, string $ulid): JsonResponse
    {
        $ulid = $this->ulid($ulid);
        if (! $request->user()->isGlobalScope()) {
            abort(403, 'Hanya admin tingkat global yang boleh menolak organisasi KM.');
        }

        $n = KmPendingEvent::query()
            ->where('km_ulid', $ulid)
            ->whereIn('status', KmPendingEvent::OPEN)
            ->update([
                'status' => KmPendingEvent::STATUS_DITOLAK,
                'handled_by_user_id' => $request->user()->id,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);
        if ($n === 0) {
            abort(404, 'Tidak ada event KM yang menunggu untuk ULID ini.');
        }

        Log::warning('Organisasi KM ditolak', ['km_ulid' => $ulid, 'events' => $n, 'user_id' => $request->user()->id]);

        return response()->json(['rejected' => $n]);
    }

    /**
     * Tolak satu event (mis. settlement dengan angka rusak) tanpa ikut
     * membuang event lain organisasi itu. Hanya global.
     */
    public function rejectEvent(Request $request, KmPendingEvent $event): JsonResponse
    {
        if (! $request->user()->isGlobalScope()) {
            abort(403, 'Hanya admin tingkat global yang boleh menolak event KM.');
        }
        if (! in_array($event->status, KmPendingEvent::OPEN, true)) {
            abort(422, 'Event ini sudah selesai ditangani.');
        }

        $event->update([
            'status' => KmPendingEvent::STATUS_DITOLAK,
            'handled_by_user_id' => $request->user()->id,
            'processed_at' => now(),
        ]);
        Log::warning('Event KM ditolak', ['event_id' => $event->id, 'ref' => $event->ref, 'user_id' => $request->user()->id]);

        return response()->json(['rejected' => 1, 'event_id' => $event->id]);
    }

    // ------------------------------------------------------------------

    /**
     * Proses ulang event ULID ini sesuai urutan masuk. Event yang gagal
     * (mis. periode sudah tutup buku) tetap berstatus gagal beserta
     * alasannya dan bisa diproses lagi lewat pemetaan ulang.
     *
     * @return array{processed: int, failed: int, events: array<int, array>}
     */
    private function replay(string $ulid, Vihara $vihara, int $userId): array
    {
        // Satu transaksi dengan kunci ULID: webhook yang datang selama replay
        // menunggu kunci ini, lalu melihat antrean yang sudah kosong (atau
        // ditahan SEBELUM replay membaca antrean) — tidak ada yang tertinggal.
        return DB::transaction(function () use ($ulid, $vihara, $userId) {
            KmPendingEvent::lockUlid($ulid);

            $processed = 0;
            $failed = 0;
            $out = [];

            $events = KmPendingEvent::query()
                ->where('km_ulid', $ulid)
                ->whereIn('status', KmPendingEvent::OPEN)
                ->orderBy('id')
                ->get();

            foreach ($events as $event) {
                try {
                    [$status, $body] = DB::transaction(fn () => $event->event_type === KmPendingEvent::TYPE_SETTLEMENT
                        ? KmWebhookProcessor::settlement($event->payload, $vihara)
                        : KmWebhookProcessor::donation($event->payload, $vihara));
                    $error = $status >= 300 ? ($body['message'] ?? "HTTP {$status}") : null;
                } catch (ValidationException $e) {
                    $error = collect($e->errors())->flatten()->first() ?? $e->getMessage();
                } catch (\Throwable $e) {
                    // Error lain (mis. bentrok unik karena dua admin memetakan
                    // bersamaan) dicatat per event; savepoint-nya sudah
                    // di-rollback, event berikutnya tetap diproses.
                    report($e);
                    $error = 'Error sistem: ' . $e->getMessage();
                }

                $event->update([
                    'status' => $error === null ? KmPendingEvent::STATUS_DIPROSES : KmPendingEvent::STATUS_GAGAL,
                    'last_error' => $error !== null ? mb_substr($error, 0, 1000) : null,
                    'vihara_id' => $vihara->id,
                    'handled_by_user_id' => $userId,
                    'processed_at' => $error === null ? now() : null,
                ]);
                $error === null ? $processed++ : $failed++;
                $out[] = ['id' => $event->id, 'event_type' => $event->event_type, 'ref' => $event->ref,
                    'status' => $event->status, 'last_error' => $event->last_error];
            }

            return ['processed' => $processed, 'failed' => $failed, 'events' => $out];
        });
    }

    /**
     * Saran organisasi yang mungkin sama: nama mirip setelah kata umum
     * (vihara, yayasan, …) dibuang, atau kode sama. Hanya saran — admin
     * tetap memilih sendiri.
     */
    private function suggestions($visible, ?string $name, ?string $code): array
    {
        $target = $name !== null ? self::core($name) : '';

        return $visible
            ->filter(fn (Vihara $v) => $v->km_ulid === null && ! $v->is_umum)
            ->map(function (Vihara $v) use ($target, $code) {
                $score = 0.0;
                $other = self::core($v->name);
                if ($target !== '' && $other !== '') {
                    similar_text($target, $other, $pct);
                    $score = $pct;
                    if (str_contains($other, $target) || str_contains($target, $other)) {
                        $score = max($score, 85);
                    }
                }
                if ($code !== null && $v->code === $code) {
                    $score += 20;
                }

                return ['vihara' => $v, 'score' => $score];
            })
            ->filter(fn ($s) => $s['score'] >= 60)
            ->sortByDesc('score')
            ->take(3)
            ->map(fn ($s) => [
                'id' => $s['vihara']->id,
                'code' => $s['vihara']->code,
                'name' => $s['vihara']->name,
                'entity' => $s['vihara']->entity,
                'score' => (int) round(min($s['score'], 100)),
            ])
            ->values()
            ->all();
    }

    /** Nama tanpa kata umum & tanda baca: "Vihāra Pariyatti Dhamma" → "pariyatti dhamma". */
    private static function core(string $name): string
    {
        $n = KmViharaResolver::normName(strtr($name, ['ā' => 'a', 'Ā' => 'a', 'ī' => 'i', 'ū' => 'u']));
        $n = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $n);
        $n = preg_replace('/\b(vihara|wihara|cetiya|yayasan|organisasi|sti)\b/u', ' ', $n);

        return trim(preg_replace('/\s+/', ' ', $n));
    }

    private function ulid(string $ulid): string
    {
        $ulid = strtoupper(trim($ulid));
        if (! preg_match(self::ULID_RULE, $ulid)) {
            abort(404);
        }

        return $ulid;
    }
}
