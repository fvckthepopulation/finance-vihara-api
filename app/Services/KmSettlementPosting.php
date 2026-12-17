<?php

namespace App\Services;

use App\Models\BankStatementLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\KmDonation;
use App\Models\KmSettlement;
use App\Models\Pembayaran;
use App\Models\ReconciliationRun;
use Illuminate\Support\Facades\DB;

/**
 * Pembukuan settlement KM yang transfernya sudah terbukti di rekening koran.
 *
 * Dipanggil saat rekonsiliasi bank diselesaikan, untuk tiap baris rekening
 * koran yang dicocokkan ke settlement KM (matched_type = km_settlement):
 *
 *  1. Komisi platform → pembayaran posted, JE Dr 7140 / Kr 1160.
 *  2. Uang masuk rekening → JE Dr akun COA rekening yang direkonsiliasi /
 *     Kr 1160, bertanggal sesuai rekening koran.
 *  3. Settlement & seluruh donasinya → settled.
 *
 * Setelah ini saldo 1160 (Piutang KalyanaMitta) untuk donasi group
 * tersebut kembali nol: gross yang diakui saat paid = komisi + net.
 */
class KmSettlementPosting
{
    public const ACCOUNT_TITIPAN_KM = '1160';

    public static function post(KmSettlement $settlement, BankStatementLine $line, ReconciliationRun $run, ?int $userId): void
    {
        if ($settlement->status === KmSettlement::STATUS_SETTLED) {
            return; // sudah dibukukan — idempoten
        }

        $rekening = $run->bankAccount;
        $akunBank = $rekening?->coa_account_code;
        if (! $akunBank) {
            abort(422, 'Rekening rekonsiliasi belum punya akun COA, jadi settlement KM tidak bisa dijurnal.');
        }

        $entityId = (int) ($rekening->entity_id ?? DB::table('entities')->value('id'));
        $bookDate = $line->date->toDateString();
        PeriodLockService::guard($entityId, $bookDate, 'settlement.tanggal_rekening_koran');

        $komisi = round((float) $settlement->komisi, 2);
        $net = round((float) $settlement->net, 2);
        $jumlahDonasi = $settlement->donations()->count();

        DB::transaction(function () use ($settlement, $line, $rekening, $akunBank, $entityId, $bookDate, $komisi, $net, $jumlahDonasi, $userId) {
            $pembayaranId = null;
            if ($komisi > 0) {
                $desc = "Komisi KM settlement {$settlement->ref} — {$jumlahDonasi} donasi";
                $pembayaran = Pembayaran::create([
                    'code' => self::nextPembayaranCode(),
                    'date' => $bookDate,
                    'method' => 'auto_debit',
                    'source_account_code' => self::ACCOUNT_TITIPAN_KM,
                    'category' => 'komisi_platform',
                    'entity_id' => $entityId,
                    'vihara_id' => $settlement->vihara_id,
                    'payee_name' => 'KalyanaMitta',
                    'debit_account_code' => Pembayaran::CATEGORIES['komisi_platform']['default_debit'],
                    'reference' => $settlement->ref,
                    'amount' => $komisi,
                    'description' => $desc,
                    'status' => 'draft',
                    'created_by_user_id' => null,
                ]);
                $journal = self::postJournal(
                    entityId: $entityId,
                    viharaId: $settlement->vihara_id,
                    entryDate: $bookDate,
                    referenceType: 'pembayaran',
                    referenceId: $pembayaran->id,
                    description: "Pembayaran {$pembayaran->code} — {$desc}",
                    debitCode: $pembayaran->debit_account_code,
                    creditCode: self::ACCOUNT_TITIPAN_KM,
                    amount: $komisi,
                    userId: $userId,
                );
                $pembayaran->update([
                    'status' => 'posted',
                    'posted_at' => now(),
                    'posted_by_user_id' => $userId,
                    'journal_entry_id' => $journal->id,
                ]);
                $pembayaranId = $pembayaran->id;
            }

            $netJournalId = null;
            if ($net > 0) {
                $netJournal = self::postJournal(
                    entityId: $entityId,
                    viharaId: $settlement->vihara_id,
                    entryDate: $bookDate,
                    referenceType: 'km_settlement',
                    referenceId: $settlement->id,
                    description: "Settlement KM {$settlement->ref} → {$rekening->label()}",
                    debitCode: $akunBank,
                    creditCode: self::ACCOUNT_TITIPAN_KM,
                    amount: $net,
                    userId: $userId,
                );
                $netJournalId = $netJournal->id;
            }

            $settlement->update([
                'status' => KmSettlement::STATUS_SETTLED,
                'bank_account_id' => $rekening->id,
                'bank_statement_line_id' => $line->id,
                'reconciled_at' => now(),
                'journal_entry_id' => $netJournalId,
                'komisi_pembayaran_id' => $pembayaranId,
            ]);

            KmDonation::query()->where('settlement_id', $settlement->id)->update([
                'status' => KmDonation::STATUS_SETTLED,
                'settled_at' => $line->date->copy()->startOfDay(),
                'updated_at' => now(),
            ]);

            // Kabari KM bahwa donasi ini sudah direkon (dikirim sesudah rekon selesai).
            KmRekonNotifier::enqueue($settlement, $line->date->toDateString());
        });
    }

    /** JE posted 2 baris (Dr/Kr). userId null = dibuat sistem. */
    public static function postJournal(
        int $entityId,
        int $viharaId,
        string $entryDate,
        string $referenceType,
        int $referenceId,
        string $description,
        string $debitCode,
        string $creditCode,
        float $amount,
        ?int $userId = null,
    ): JournalEntry {
        $journal = JournalEntry::create([
            'entity_id' => $entityId,
            'vihara_id' => $viharaId,
            'entry_date' => $entryDate,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'description' => $description,
            'total_debit' => $amount,
            'total_credit' => $amount,
            'posted_at' => now(),
            'posted_by_user_id' => $userId,
        ]);
        JournalLine::create([
            'journal_entry_id' => $journal->id,
            'account_code' => $debitCode,
            'debit' => $amount,
            'credit' => 0,
            'description' => $description,
        ]);
        JournalLine::create([
            'journal_entry_id' => $journal->id,
            'account_code' => $creditCode,
            'debit' => 0,
            'credit' => $amount,
            'description' => $description,
        ]);

        return $journal;
    }

    /** Sama dengan PembayaranController::nextCode — PAY-YYMMNNN. */
    public static function nextPembayaranCode(): string
    {
        $prefix = 'PAY-' . now()->format('ym');
        $last = Pembayaran::query()->where('code', 'like', "$prefix%")->orderByDesc('id')->value('code');
        $n = $last ? ((int) substr($last, -3)) + 1 : 1;

        return $prefix . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
    }
}
