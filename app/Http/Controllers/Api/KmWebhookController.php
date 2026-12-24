<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\KmPendingEvent;
use App\Models\Vihara;
use App\Services\KmViharaResolver;
use App\Services\KmWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Webhook receiver KM Finance (KalyanaMitta) — Phase 7.
 *
 * Dua event M2M (auth: Bearer KM_WEBHOOK_TOKEN, lihat VerifyKmWebhookToken):
 *
 * 1. POST /api/webhooks/km/donations/paid — donasi dibayar di KM.
 *    Membuat km_donations + penerimaan posted (method auto_credit,
 *    Dr 1160 Piutang KalyanaMitta / Kr 4110 (TP) atau 4120 (DP) — donasi via KM).
 * 2. POST /api/webhooks/km/settlements — KM sudah mentransfer net ke
 *    rekening organisasi. Membuat km_settlements berstatus menunggu_rekon dan
 *    menandai donasinya `ditransfer` — TANPA jurnal. Jurnal komisi
 *    (Dr 7140 / Kr 1160) + uang masuk (Dr rekening / Kr 1160) dibuat saat
 *    rekonsiliasi bank yang mencocokkan transfernya (berita = kode group)
 *    diselesaikan; baru di situ donasi menjadi settled.
 *
 * Rekening tujuan settlement harus rekening aktif organisasi itu di Master
 * Rekening. Tidak cocok → settlement ditahan (status gagal + alasannya) dan
 * tidak dicatat sampai admin membereskan rekeningnya lalu memproses ulang.
 *
 * Organisasi KM yang belum dipetakan (ULID tidak dikenal) → event ditahan
 * di km_pending_events dan dijawab 202; diproses saat admin memetakannya
 * (KmPendingController). Selama masih ada event ULID itu yang menunggu,
 * event baru ikut ditahan supaya urutan paid → settlement terjaga.
 * Penolakan berlaku per event, bukan per ULID: donasi baru dari organisasi
 * yang pernah ditolak tetap ditahan dan muncul lagi di panel, supaya tidak
 * ada uang masuk yang hilang diam-diam.
 *
 * Keduanya idempotent (unique km_donation_id / ref) — retry aman.
 * Dokumen kontrak: docs/km-webhook-spec.md.
 */
class KmWebhookController extends Controller
{
    /** Kategori dana yang KM boleh kirim — suspense 2310 tidak diizinkan. */
    private const ALLOWED_CATEGORIES = [
        'dana_operasional', 'dana_paramita', 'dana_bhikkhu', 'dana_perayaan',
    ];

    public function donationPaid(Request $request): JsonResponse
    {
        $data = $request->validate([
            'donation' => ['required', 'array'],
            'donation.km_donation_id' => ['required', 'integer', 'min:1'],
            'donation.ref' => ['required', 'string', 'max:100'],
            'donation.vihara_ulid' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/i'],
            'donation.vihara_code' => ['required_without:donation.vihara_ulid', 'nullable', 'string', 'max:50'],
            'donation.vihara_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'donation.category' => ['required', 'string', Rule::in(self::ALLOWED_CATEGORIES)],
            'donation.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'donation.donor_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'donation.donor_phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'donation.amount' => ['required', 'numeric', 'gt:0'],
            'donation.paid_at' => ['required', 'date'],
            // Tanpa aturan: nilai tidak wajar dikosongkan, bukan menolak donasinya.
            'donation.komisi' => ['sometimes', 'nullable'],
        ])['donation'];
        $data['komisi'] = KmWebhookProcessor::komisiDonasi($data);

        // Idempotensi: km_donation_id / ref sudah pernah diproses → 200.
        if ($done = KmWebhookProcessor::alreadyDonation($data)) {
            return response()->json($done);
        }

        return $this->route(KmPendingEvent::TYPE_DONATION_PAID, $data, (float) $data['amount'], 'donation.vihara_code',
            fn ($vihara) => KmWebhookProcessor::donation($data, $vihara));
    }

    public function settlement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'settlement' => ['required', 'array'],
            'settlement.ref' => ['required', 'string', 'max:100'],
            'settlement.vihara_ulid' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-HJKMNP-TV-Z]{26}$/i'],
            'settlement.vihara_code' => ['required_without:settlement.vihara_ulid', 'nullable', 'string', 'max:50'],
            'settlement.vihara_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'settlement.bank_account_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'settlement.gross' => ['required', 'numeric', 'gt:0'],
            'settlement.komisi' => ['required', 'numeric', 'gte:0'],
            'settlement.net' => ['required', 'numeric', 'gte:0'],
            'settlement.settled_at' => ['required', 'date'],
            'settlement.km_donation_ids' => ['required', 'array', 'min:1'],
            'settlement.km_donation_ids.*' => ['integer', 'min:1'],
        ])['settlement'];

        // Idempotensi by ref.
        if ($done = KmWebhookProcessor::alreadySettlement($data)) {
            return response()->json($done);
        }

        return $this->route(KmPendingEvent::TYPE_SETTLEMENT, $data, (float) $data['net'], 'settlement.vihara_code',
            fn ($vihara) => KmWebhookProcessor::settlement($data, $vihara));
    }

    /**
     * GET /api/webhooks/km/organizations/{ulid}/bank-accounts — rekening
     * resmi organisasi untuk Finance KM: KM memakainya untuk mengisi rekening
     * organisasinya dan mengecek rekening tujuan sebelum grouping/settle.
     * Isinya persis rekening yang diterima sebagai tujuan settlement.
     * Hanya ULID yang sudah tertaut; tidak pernah menautkan otomatis.
     */
    public function bankAccounts(string $ulid): JsonResponse
    {
        $ulid = strtoupper(trim($ulid));
        if (! preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $ulid)) {
            $pesan = 'vihara_ulid tidak valid.';

            return response()->json(['message' => $pesan, 'errors' => ['vihara_ulid' => [$pesan]]], 422);
        }

        $vihara = Vihara::query()->where('km_ulid', $ulid)->first();
        if (! $vihara) {
            return response()->json(['mapped' => false, 'accounts' => []]);
        }

        return response()->json([
            'mapped' => true,
            'vihara_code' => $vihara->code,
            'vihara_name' => $vihara->name,
            'accounts' => KmWebhookProcessor::rekeningSettlement($vihara)
                ->map(fn ($a) => [
                    'bank_name' => $a->bank_name,
                    'account_number' => $a->account_number,
                    'account_holder' => $a->account_name,
                ])
                ->values(),
        ]);
    }

    // ------------------------------------------------------------------

    /**
     * Tentukan organisasi tujuan lalu proses, atau tahan event-nya.
     *
     * @param  callable(\App\Models\Vihara): array{0: int, 1: array}  $process
     */
    private function route(string $type, array $data, float $amount, string $codeField, callable $process): JsonResponse
    {
        $ulid = isset($data['vihara_ulid']) && trim((string) $data['vihara_ulid']) !== ''
            ? strtoupper(trim($data['vihara_ulid'])) : null;

        if ($ulid === null) {
            // Payload lama tanpa ULID: dicari lewat kode; tak dikenal → tolak
            // (tidak bisa dipetakan nanti).
            $vihara = KmViharaResolver::resolve(null, $data['vihara_code'] ?? null, null)['vihara'];
            [$status, $body] = $vihara
                ? $process($vihara)
                : KmWebhookProcessor::unprocessable($codeField, 'Organisasi tidak terdaftar di Finance Organisasi.');

            return response()->json($body, $status);
        }

        // Keputusan tahan/proses di bawah kunci ULID yang sama dengan replay
        // pemetaan, supaya event yang ditahan tidak terlewat replay.
        return DB::transaction(function () use ($type, $data, $ulid, $amount, $process) {
            KmPendingEvent::lockUlid($ulid);

            // Event yang sama sudah ditahan (KM mengirim ulang) → jawab sama.
            $held = KmPendingEvent::query()->where('event_type', $type)->where('ref', $data['ref'])->first();
            if ($held) {
                $this->lengkapiKomisi($held, $data);

                return $this->heldResponse($held, true);
            }

            $resolved = KmViharaResolver::resolve($ulid, $data['vihara_code'] ?? null, $data['vihara_name'] ?? null);
            $vihara = $resolved['vihara'];

            if (! $vihara || KmPendingEvent::hasWaiting($ulid)) {
                return $this->hold($type, $data, $ulid, $amount);
            }

            [$status, $body] = $process($vihara);

            // Rekening tujuan settlement tidak terdaftar: tahan dengan
            // alasannya (bukan tolak), supaya admin bisa memperbaiki master
            // rekening lalu memproses ulang dari panel event tertahan.
            if ($status === 422 && isset($body['errors'][KmWebhookProcessor::FIELD_REKENING])) {
                return $this->hold($type, $data, $ulid, $amount, $vihara, $body['message']);
            }

            if ($status === 201) {
                $body['vihara_linked'] = $resolved['linked'];
            }

            return response()->json($body, $status);
        });
    }

    /** Donasi yang masih tertahan dikirim ulang dengan potongannya → isi bila masih kosong. */
    private function lengkapiKomisi(KmPendingEvent $held, array $data): void
    {
        $lama = $held->payload;
        if ($held->event_type === KmPendingEvent::TYPE_DONATION_PAID
            && in_array($held->status, KmPendingEvent::OPEN, true)
            && isset($data['komisi']) && ! isset($lama['komisi'])
            && KmWebhookProcessor::donasiSama($data, $lama['km_donation_id'], $lama['ref'], $lama['amount'])) {
            $held->update(['payload' => ['komisi' => $data['komisi']] + $lama]);
        }
    }

    /**
     * Simpan event di km_pending_events. Tanpa $alasan: organisasinya belum
     * dipetakan (status menunggu). Dengan $alasan: organisasinya dikenal
     * tetapi datanya perlu dibereskan admin dulu (status gagal + alasannya;
     * tidak menahan event lain organisasi itu).
     */
    private function hold(string $type, array $data, string $ulid, float $amount, ?Vihara $vihara = null, ?string $alasan = null): JsonResponse
    {
        try {
            // Savepoint: bentrok unik (ref sama dikirim bersamaan) tidak
            // merusak transaksi luar.
            $event = DB::transaction(fn () => KmPendingEvent::create([
                'event_type' => $type,
                'ref' => $data['ref'],
                'km_ulid' => $ulid,
                'vihara_code' => $data['vihara_code'] ?? null,
                'vihara_name' => $data['vihara_name'] ?? null,
                'amount' => $amount,
                'payload' => $data,
                'status' => $alasan === null ? KmPendingEvent::STATUS_MENUNGGU : KmPendingEvent::STATUS_GAGAL,
                'last_error' => $alasan,
                'vihara_id' => $vihara?->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            $existing = KmPendingEvent::query()->where('event_type', $type)->where('ref', $data['ref'])->firstOrFail();

            return $this->heldResponse($existing, true);
        }

        Log::warning($alasan === null
            ? 'KM webhook ditahan: organisasi KM belum dipetakan — petakan di Master Organisasi'
            : 'KM webhook ditahan: ' . $alasan, [
            'event_type' => $type, 'ref' => $data['ref'], 'km_ulid' => $ulid,
            'vihara_code' => $event->vihara_code, 'vihara_name' => $event->vihara_name,
        ]);

        return $this->heldResponse($event, false);
    }

    private function heldResponse(KmPendingEvent $event, bool $already): JsonResponse
    {
        return response()->json([
            'pending' => true,
            'already_pending' => $already,
            'pending_event_id' => $event->id,
            'pending_status' => $event->status,
            'message' => match (true) {
                $event->status === KmPendingEvent::STATUS_DITOLAK => 'Event ini ditolak admin Finance Organisasi (organisasi/datanya bukan milik environment ini) dan tidak akan dicatat.',
                $event->last_error !== null => 'Event ditahan Finance Organisasi: ' . $event->last_error,
                default => 'Organisasi KM belum dipetakan di Finance Organisasi; event disimpan dan diproses setelah dipetakan.',
            },
        ], 202);
    }
}
