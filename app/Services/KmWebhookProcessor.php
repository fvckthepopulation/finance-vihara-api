<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\KmDonation;
use App\Models\KmPendingEvent;
use App\Models\KmSettlement;
use App\Models\Penerimaan;
use App\Models\Vihara;
use App\Models\ViharaBankAccount;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Memproses webhook KM yang sudah divalidasi untuk organisasi yang sudah
 * diketahui. Dipakai oleh webhook (langsung) dan oleh pemetaan organisasi
 * KM (memproses ulang event yang tadinya ditahan).
 *
 * Mengembalikan [status HTTP, body]. Pelanggaran periode tutup buku
 * dilempar sebagai ValidationException (PeriodLockService).
 */
class KmWebhookProcessor
{
    /**
     * Field error untuk rekening tujuan settlement yang tidak terdaftar.
     * Webhook menahan event dengan error ini (bukan menolaknya), supaya
     * admin bisa memperbaiki master rekening lalu memproses ulang.
     */
    public const FIELD_REKENING = 'settlement.bank_account_number';

    /**
     * Donasi ini sudah pernah dicatat? null = belum. Kiriman ulang (nomor DAN
     * kode sama) → 200 "already_processed". Hanya salah satunya yang sama =
     * donasi lain yang kebetulan memakai kode/nomor itu (mis. data KM diulang
     * dari awal) → 422, supaya tidak dianggap terkirim padahal tidak tercatat.
     *
     * @return array{0: int, 1: array}|null
     */
    public static function donasiTercatat(array $data): ?array
    {
        $tercatat = KmDonation::query()
            ->where('km_donation_id', $data['km_donation_id'])
            ->orWhere('ref', $data['ref'])
            ->get();
        if ($tercatat->isEmpty()) {
            return null;
        }

        foreach ($tercatat as $d) {
            if ((int) $d->km_donation_id === (int) $data['km_donation_id'] && $d->ref === $data['ref']) {
                return [200, [
                    'already_processed' => true,
                    'km_donation_id' => (int) $d->km_donation_id,
                    'penerimaan_id' => $d->penerimaan_id,
                ]];
            }
        }

        $kodeSama = $tercatat->firstWhere('ref', $data['ref']);

        return $kodeSama !== null
            ? self::kodeDonasiBentrok($data, (int) $kodeSama->km_donation_id)
            : self::bentrok('donation.km_donation_id', "Donasi KM nomor {$data['km_donation_id']} sudah tercatat dengan kode "
                . "{$tercatat->first()->ref}, bukan {$data['ref']}. Donasi ini tidak dicatat; periksa datanya di Finance KM.");
    }

    /**
     * Settlement (group) ini sudah pernah dicatat? null = belum. Kode sama
     * dengan donasi yang sama → 200; donasinya lain → group lain → 422.
     *
     * @return array{0: int, 1: array}|null
     */
    public static function settlementTercatat(array $data): ?array
    {
        $existing = KmSettlement::where('ref', $data['ref'])->first();
        if ($existing === null) {
            return null;
        }
        if (! self::donasiSama($existing->donations()->pluck('km_donation_id')->all(), $data['km_donation_ids'])) {
            return self::kodeSettlementBentrok($data);
        }

        return [200, [
            'already_processed' => true,
            'settlement_id' => $existing->id,
            'journal_entry_id' => $existing->journal_entry_id,
            'komisi_pembayaran_id' => $existing->komisi_pembayaran_id,
        ]];
    }

    /**
     * Event berkode sama yang masih ditahan ternyata donasi/group lain?
     * null = memang kiriman ulang event itu.
     *
     * @return array{0: int, 1: array}|null
     */
    public static function bentrokDenganTertahan(KmPendingEvent $held, array $data): ?array
    {
        if ($held->event_type === KmPendingEvent::TYPE_SETTLEMENT) {
            return self::donasiSama($held->payload['km_donation_ids'] ?? [], $data['km_donation_ids'])
                ? null : self::kodeSettlementBentrok($data);
        }
        $nomor = (int) ($held->payload['km_donation_id'] ?? 0);

        return $nomor === (int) $data['km_donation_id'] ? null : self::kodeDonasiBentrok($data, $nomor);
    }

    private static function donasiSama(array $a, array $b): bool
    {
        $rapi = fn (array $ids) => collect($ids)->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();

        return $rapi($a) === $rapi($b);
    }

    /** @return array{0: int, 1: array} */
    private static function kodeDonasiBentrok(array $data, int $nomorLama): array
    {
        return self::bentrok('donation.ref', "Kode {$data['ref']} sudah dipakai donasi KM lain (nomor {$nomorLama}). "
            . "Donasi nomor {$data['km_donation_id']} tidak dicatat; periksa kodenya di Finance KM.");
    }

    /** @return array{0: int, 1: array} */
    private static function kodeSettlementBentrok(array $data): array
    {
        return self::bentrok('settlement.ref', "Kode group {$data['ref']} sudah dipakai settlement lain dengan donasi yang berbeda. "
            . 'Settlement ini tidak dicatat; periksa kodenya di Finance KM.');
    }

    /** @return array{0: int, 1: array} */
    private static function bentrok(string $field, string $pesan): array
    {
        Log::warning("KM webhook ditolak: {$pesan}");

        return self::unprocessable($field, $pesan);
    }

    /** @return array{0: int, 1: array} */
    public static function donation(array $data, Vihara $vihara): array
    {
        if ($tercatat = self::donasiTercatat($data)) {
            return $tercatat;
        }

        // Jurnal & penerimaan masuk buku yayasan milik organisasi itu.
        $entityId = (int) ($vihara->entity_id ?? Entity::query()->orderBy('id')->value('id'));

        // Program KM dikelompokkan otomatis (KmProgramGrouper). Nama
        // Penerimaan diisi dari master bila nama mentah / kelompoknya cocok
        // dengan master pada kategori yang sama; selain itu dikosongkan dan
        // nama mentah tetap tersimpan di km_donations.
        $rawName = isset($data['name']) && $data['name'] !== '' ? $data['name'] : null;
        $group = KmProgramGrouper::groupFor($rawName);
        $masterName = KmProgramGrouper::transactionNameFor($rawName, $group, $data['category'], (int) $vihara->id);
        $nameMatched = $masterName !== null;

        // Tanggal buku = tanggal paid_at dalam WIB (app timezone Asia/Jakarta).
        $paidAt = Carbon::parse($data['paid_at']);
        $bookDate = $paidAt->copy()->setTimezone(config('app.timezone'))->toDateString();

        PeriodLockService::guard($entityId, $bookDate, 'donation.paid_at');

        $donation = DB::transaction(function () use ($data, $vihara, $entityId, $rawName, $masterName, $group, $paidAt, $bookDate) {
            $creditCode = Penerimaan::creditCodeFor($data['category'], 'auto_credit');
            $donorLabel = $data['donor_name'] ?? 'Anonim';
            $nameLabel = $rawName
                ?? (Penerimaan::CATEGORIES[$data['category']]['label'] ?? $data['category']);
            $description = "KalyanaMitta | {$nameLabel} | {$donorLabel} | Paid";

            // Penerimaan auto_credit ke 1160 Piutang KalyanaMitta — alur yang sama
            // dengan input manual bendahara, tapi created/posted by system
            // (created_by_user_id & posted_by_user_id null).
            $penerimaan = Penerimaan::create([
                'code' => self::nextPenerimaanCode(),
                'date' => $bookDate,
                'method' => 'auto_credit',
                'destination_account_code' => '1160',
                'category' => $data['category'],
                'name' => $masterName,
                'entity_id' => $entityId,
                'vihara_id' => $vihara->id,
                'source_name' => $data['donor_name'] ?? null,
                'source_phone' => $data['donor_phone'] ?? null,
                'credit_account_code' => $creditCode,
                'reference' => $data['ref'],
                'amount' => $data['amount'],
                'description' => $description,
                'status' => 'draft',
                'created_by_user_id' => null,
            ]);

            $journal = KmSettlementPosting::postJournal(
                $entityId, $vihara->id, $bookDate, 'penerimaan', $penerimaan->id,
                "Penerimaan {$penerimaan->code} — {$description}", '1160', $creditCode, (float) $data['amount'],
            );

            $penerimaan->update([
                'status' => 'posted',
                'posted_at' => now(),
                'posted_by_user_id' => null,
                'journal_entry_id' => $journal->id,
            ]);

            return KmDonation::create([
                'km_donation_id' => $data['km_donation_id'],
                'ref' => $data['ref'],
                'vihara_id' => $vihara->id,
                'category' => $data['category'],
                'name' => $rawName,
                'program_group_id' => $group?->id,
                'donor_name' => $data['donor_name'] ?? null,
                'donor_phone' => $data['donor_phone'] ?? null,
                'amount' => $data['amount'],
                'status' => 'paid',
                'paid_at' => $paidAt,
                'penerimaan_id' => $penerimaan->id,
            ]);
        });

        return [201, [
            'km_donation_id' => (int) $donation->km_donation_id,
            'penerimaan_id' => $donation->penerimaan_id,
            'journal_entry_id' => $donation->penerimaan->journal_entry_id,
            'name_matched' => $nameMatched,
            'program' => $group?->name,
            'vihara_code' => $vihara->code,
        ]];
    }

    /** @return array{0: int, 1: array} */
    public static function settlement(array $data, Vihara $vihara): array
    {
        if ($tercatat = self::settlementTercatat($data)) {
            return $tercatat;
        }

        $ids = array_values(array_unique(array_map('intval', $data['km_donation_ids'])));
        $donations = KmDonation::query()->whereIn('km_donation_id', $ids)->get();

        // Semua donasi harus dikenal, milik organisasi yang sama, dan masih paid.
        $missing = array_values(array_diff($ids, $donations->pluck('km_donation_id')->map(fn ($v) => (int) $v)->all()));
        if ($missing !== []) {
            return self::unprocessable('settlement.km_donation_ids', 'Donasi KM tidak dikenal: ' . implode(', ', $missing) . '.');
        }
        $foreign = $donations->where('vihara_id', '!=', $vihara->id)->pluck('km_donation_id');
        if ($foreign->isNotEmpty()) {
            return self::unprocessable('settlement.km_donation_ids', 'Donasi bukan milik organisasi ' . $vihara->code . ': ' . $foreign->implode(', ') . '.');
        }
        $notPaid = $donations->where('status', '!=', KmDonation::STATUS_PAID)->pluck('km_donation_id');
        if ($notPaid->isNotEmpty()) {
            return self::unprocessable('settlement.km_donation_ids', 'Donasi sudah masuk settlement lain: ' . $notPaid->implode(', ') . '.');
        }

        // Konsistensi angka: gross = Σ amount donasi; net = gross − komisi.
        $sum = round((float) $donations->sum(fn ($d) => (float) $d->amount), 2);
        if (round((float) $data['gross'], 2) !== $sum) {
            return self::unprocessable('settlement.gross', "Gross tidak sama dengan total donasi ({$sum}).");
        }
        if (round((float) $data['net'], 2) !== round((float) $data['gross'] - (float) $data['komisi'], 2)) {
            return self::unprocessable('settlement.net', 'Net harus sama dengan gross dikurangi komisi.');
        }

        // Rekening tujuan payout harus persis rekening aktif organisasi ini
        // di Master Rekening. Tidak cocok / tidak dikirim → jangan dicatat:
        // uangnya mungkin dikirim ke rekening yang salah. Settlement hanya
        // bisa direkonsiliasi di rekening tujuannya ini.
        $nomor = trim((string) ($data['bank_account_number'] ?? ''));
        $bankAccount = self::matchBankAccount($vihara, $nomor);
        if ($bankAccount === null) {
            $org = "{$vihara->code} — {$vihara->name}";

            return self::unprocessable(self::FIELD_REKENING, $nomor === ''
                ? "Finance KM tidak mengirim nomor rekening tujuan untuk {$data['ref']}. Settlement tidak dicatat sampai rekeningnya jelas."
                : "Rekening tujuan {$nomor} tidak terdaftar sebagai rekening aktif {$org} di Master Rekening. "
                    . 'Pastikan nomor rekening yang benar, perbaiki di Master Rekening atau di Finance KM, lalu proses ulang.');
        }

        $settledAt = Carbon::parse($data['settled_at']);
        $komisi = round((float) $data['komisi'], 2);
        $net = round((float) $data['net'], 2);

        // Belum ada jurnal di sini: organisasi baru mengakui uang masuk setelah
        // transfernya terlihat di rekening koran dan direkonsiliasi
        // (lihat ReconciliationController::complete → KmSettlementPosting).
        $settlement = DB::transaction(function () use ($data, $vihara, $donations, $bankAccount, $settledAt, $komisi, $net) {
            $settlement = KmSettlement::create([
                'ref' => $data['ref'],
                'vihara_id' => $vihara->id,
                'bank_account_id' => $bankAccount->id,
                'gross' => $data['gross'],
                'komisi' => $komisi,
                'net' => $net,
                'status' => KmSettlement::STATUS_MENUNGGU_REKON,
                'settled_at' => $settledAt,
            ]);

            KmDonation::whereIn('id', $donations->pluck('id'))->update([
                'status' => KmDonation::STATUS_DITRANSFER,
                'settlement_id' => $settlement->id,
                'updated_at' => now(),
            ]);

            return $settlement;
        });

        return [201, [
            'settlement_id' => $settlement->id,
            'status' => $settlement->status,
            'journal_entry_id' => null,
            'komisi_pembayaran_id' => null,
            'donations_ditransfer' => $donations->count(),
            'bank_matched' => true,
        ]];
    }

    /** @return array{0: int, 1: array} */
    public static function unprocessable(string $field, string $message): array
    {
        return [422, ['message' => $message, 'errors' => [$field => [$message]]]];
    }

    /**
     * Cocokkan nomor rekening payload ke rekening AKTIF yang boleh dipakai
     * organisasi itu (milik yayasannya, FV-36) — perbandingan digit-only,
     * "6280-3488-88" == "628034888 8". Harus sama persis; tidak ketemu /
     * tidak dikirim → null, dan settlement ditahan.
     */
    public static function matchBankAccount(Vihara $vihara, ?string $number): ?ViharaBankAccount
    {
        $digits = $number !== null ? preg_replace('/\D+/', '', $number) : '';
        if ($digits === '') {
            return null;
        }

        return self::rekeningSettlement($vihara)
            ->first(fn (ViharaBankAccount $a) => preg_replace('/\D+/', '', (string) $a->account_number) === $digits);
    }

    /**
     * Rekening yang sah sebagai tujuan settlement KM untuk organisasi ini:
     * rekening AKTIF yang boleh dipakai organisasi itu (milik yayasannya;
     * tanpa organisasi pengguna = semua organisasi yayasan). Himpunan yang
     * sama dibagikan ke Finance KM lewat endpoint rekening organisasi.
     *
     * @return Collection<int, ViharaBankAccount>
     */
    public static function rekeningSettlement(Vihara $vihara): Collection
    {
        return ViharaBankAccount::query()
            ->usableByVihara($vihara->id)
            ->where('active', true)
            ->orderBy('id')
            ->get();
    }

    /** Sama dengan PenerimaanController::nextCode — RCV-YYMMNNN. */
    private static function nextPenerimaanCode(): string
    {
        $prefix = 'RCV-' . now()->format('ym');
        $last = Penerimaan::query()->where('code', 'like', "$prefix%")->orderByDesc('id')->value('code');
        $n = $last ? ((int) substr($last, -3)) + 1 : 1;

        return $prefix . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }
}
