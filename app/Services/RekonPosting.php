<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BankStatementLine;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\KmSettlement;
use App\Models\ReconciliationRun;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Posting rekonsiliasi per pasangan.
 *
 * Approve = pasangan baris koran ↔ transaksi dikonfirmasi admin. Saat itu
 * juga jurnal yang LAHIR dari rekonsiliasi diposting:
 *  - settlement KM  → komisi + uang masuk, donasi settled, kabar ke KM
 *                     (KmSettlementPosting);
 *  - setoran tunai  → Dr rekening / Kr 1115;
 *  - penyesuaian    → biaya admin, bunga, dll. lawan akun pilihan.
 * Penerimaan/pembayaran/jurnal biasa sudah berjurnal sendiri; approve hanya
 * menguncinya sebagai "sudah direkonsiliasi".
 *
 * Batal approve membalik semuanya lewat JURNAL PEMBALIK bertanggal sama
 * (jejak tetap utuh) dan mengembalikan status di tempat lain, lalu pasangan
 * kembali ke "tersimpan" — boleh dilepas atau di-approve ulang.
 */
class RekonPosting
{
    public static function approve(ReconciliationRun $run, BankStatementLine $line, ?User $user): void
    {
        if ($line->approved_at !== null) {
            return;
        }
        if ($line->matched_type === null) {
            abort(422, 'Baris rekening koran ini belum punya pasangan.');
        }

        DB::transaction(function () use ($run, $line, $user) {
            match ($line->matched_type) {
                BankStatementLine::TIPE_KM_SETTLEMENT => self::postSettlementKm($run, $line, $user),
                BankStatementLine::TIPE_SETORAN_TUNAI => self::postSetoranTunai($run, $line, $user),
                BankStatementLine::TIPE_PENYESUAIAN => self::postPenyesuaian($run, $line, $user),
                default => null,
            };
            $line->update(['approved_at' => now(), 'approved_by_user_id' => $user?->id]);
        });
    }

    public static function batalkan(ReconciliationRun $run, BankStatementLine $line, User $user, string $alasan): void
    {
        if ($line->approved_at === null) {
            abort(422, 'Pasangan ini belum di-approve.');
        }

        DB::transaction(function () use ($line, $user, $alasan) {
            switch ($line->matched_type) {
                case BankStatementLine::TIPE_KM_SETTLEMENT:
                    $settlement = KmSettlement::query()->lockForUpdate()->find($line->matched_id);
                    if ($settlement !== null && $settlement->status === KmSettlement::STATUS_SETTLED) {
                        KmSettlementPosting::batalkan($settlement, $user, $alasan);
                    }
                    break;
                case BankStatementLine::TIPE_SETORAN_TUNAI:
                    if ($line->setoran_journal_entry_id !== null) {
                        self::balikJurnal(JournalEntry::findOrFail($line->setoran_journal_entry_id), $user, $alasan);
                        $line->setoran_journal_entry_id = null;
                    }
                    break;
                case BankStatementLine::TIPE_PENYESUAIAN:
                    if ($line->penyesuaian_journal_entry_id !== null) {
                        self::balikJurnal(JournalEntry::findOrFail($line->penyesuaian_journal_entry_id), $user, $alasan);
                        $line->penyesuaian_journal_entry_id = null;
                    }
                    break;
            }
            $line->approved_at = null;
            $line->approved_by_user_id = null;
            $line->save();
        });
    }

    /**
     * Jurnal pembalik untuk jurnal yang lahir dari rekonsiliasi: debit/kredit
     * ditukar (rekening ikut), bertanggal sama dengan aslinya. Jurnal asli
     * tetap posted dan ditandai voided — buku besar netral, sedangkan saldo
     * per rekening (RekeningJurnal) mengabaikan keduanya.
     */
    public static function balikJurnal(JournalEntry $asal, User $user, string $alasan): JournalEntry
    {
        if ($asal->voided_at !== null) {
            return JournalEntry::findOrFail($asal->void_journal_entry_id);
        }
        $tanggal = Carbon::parse($asal->entry_date)->toDateString();
        PeriodLockService::guard((int) $asal->entity_id, $tanggal, 'date');

        $desc = mb_substr("Pembalik JE#{$asal->id} — {$alasan}", 0, 255);
        $pembalik = JournalEntry::create([
            'entity_id' => $asal->entity_id,
            'vihara_id' => $asal->vihara_id,
            'entry_date' => $tanggal,
            'reference_type' => ($asal->reference_type ?? 'jurnal') . '_void',
            'reference_id' => $asal->reference_id ?? $asal->id,
            'description' => $desc,
            'total_debit' => $asal->total_credit,
            'total_credit' => $asal->total_debit,
            'status' => 'posted',
            'posted_at' => now(),
            'posted_by_user_id' => $user->id,
            'created_by_user_id' => $user->id,
        ]);
        foreach ($asal->lines as $baris) {
            JournalLine::create([
                'journal_entry_id' => $pembalik->id,
                'account_code' => $baris->account_code,
                'bank_account_id' => $baris->bank_account_id,
                'debit' => $baris->credit,
                'credit' => $baris->debit,
                'description' => $desc,
            ]);
        }
        $asal->forceFill([
            'voided_at' => now(),
            'voided_by_user_id' => $user->id,
            'void_reason' => mb_substr($alasan, 0, 255),
            'void_journal_entry_id' => $pembalik->id,
        ])->save();

        return $pembalik;
    }

    // ------------------------------------------------------------------

    private static function postSettlementKm(ReconciliationRun $run, BankStatementLine $line, ?User $user): void
    {
        $settlement = KmSettlement::query()->lockForUpdate()->find($line->matched_id);
        if ($settlement === null) {
            abort(422, 'Settlement KM pasangan baris ini tidak ditemukan.');
        }
        KmSettlementPosting::post($settlement, $line, $run, $user?->id);
    }

    /** Dr rekening / Kr 1115 — memindahkan kas tunai yang sudah diakui. */
    private static function postSetoranTunai(ReconciliationRun $run, BankStatementLine $line, ?User $user): void
    {
        if ($line->setoran_journal_entry_id !== null) {
            return;
        }
        $nominal = (float) $line->debit;
        if ($nominal <= 0) {
            return;
        }
        [$rekening, $akunBank] = self::rekening($run, 'setoran');
        PeriodLockService::guard((int) $rekening->entity_id, $line->date->toDateString(), 'date');

        $desc = mb_substr('Setoran kas tunai ke '.$rekening->label().' — '.$line->description, 0, 255);
        $jurnal = JournalEntry::create([
            // Run tidak punya entity_id; yayasannya dari rekening.
            'entity_id' => $rekening->entity_id,
            'vihara_id' => $line->setoran_vihara_id,
            'entry_date' => $line->date,
            'reference_type' => RekeningJurnal::SETORAN_TUNAI,
            'reference_id' => $line->id,
            'description' => $desc,
            'total_debit' => $nominal,
            'total_credit' => $nominal,
            'status' => 'posted',
            'posted_at' => now(),
            'posted_by_user_id' => $user?->id,
            'created_by_user_id' => $user?->id,
        ]);
        JournalLine::create([
            'journal_entry_id' => $jurnal->id,
            'account_code' => $akunBank,
            'bank_account_id' => $rekening->id,
            'debit' => $nominal,
            'credit' => 0,
            'description' => $desc,
        ]);
        JournalLine::create([
            'journal_entry_id' => $jurnal->id,
            'account_code' => '1115',
            'debit' => 0,
            'credit' => $nominal,
            'description' => $desc,
        ]);
        $line->setoran_journal_entry_id = $jurnal->id;
        $line->save();
    }

    /** Uang masuk Dr rekening / Kr lawan; uang keluar Dr lawan / Kr rekening. */
    private static function postPenyesuaian(ReconciliationRun $run, BankStatementLine $line, ?User $user): void
    {
        if ($line->penyesuaian_journal_entry_id !== null) {
            return;
        }
        $masuk = (float) $line->debit > 0;
        $nominal = $masuk ? (float) $line->debit : (float) $line->credit;
        if ($nominal <= 0) {
            return;
        }
        [$rekening, $akunBank] = self::rekening($run, 'penyesuaian');
        PeriodLockService::guard((int) $rekening->entity_id, $line->date->toDateString(), 'date');

        $lawan = $line->penyesuaian_account_code;
        $namaLawan = Account::query()->where('code', $lawan)->value('name') ?? $lawan;
        $desc = mb_substr('Penyesuaian rekonsiliasi '.$rekening->label().' — '.$namaLawan.' — '.$line->description, 0, 255);

        $jurnal = JournalEntry::create([
            'entity_id' => $rekening->entity_id,
            'vihara_id' => $line->penyesuaian_vihara_id,
            'entry_date' => $line->date,
            'reference_type' => RekeningJurnal::PENYESUAIAN,
            'reference_id' => $line->id,
            'description' => $desc,
            'total_debit' => $nominal,
            'total_credit' => $nominal,
            'status' => 'posted',
            'posted_at' => now(),
            'posted_by_user_id' => $user?->id,
            'created_by_user_id' => $user?->id,
        ]);
        JournalLine::create([
            'journal_entry_id' => $jurnal->id,
            'account_code' => $masuk ? $akunBank : $lawan,
            'bank_account_id' => $masuk ? $rekening->id : null,
            'debit' => $nominal,
            'credit' => 0,
            'description' => $desc,
        ]);
        JournalLine::create([
            'journal_entry_id' => $jurnal->id,
            'account_code' => $masuk ? $lawan : $akunBank,
            'bank_account_id' => $masuk ? null : $rekening->id,
            'debit' => 0,
            'credit' => $nominal,
            'description' => $desc,
        ]);
        $line->penyesuaian_journal_entry_id = $jurnal->id;
        $line->save();
    }

    /** @return array{0: \App\Models\ViharaBankAccount, 1: string} */
    private static function rekening(ReconciliationRun $run, string $untuk): array
    {
        $rekening = $run->bankAccount;
        $akunBank = $rekening?->coa_account_code;
        if (! $akunBank) {
            abort(422, "Rekening rekonsiliasi belum punya akun COA, jadi {$untuk} tidak bisa dijurnal.");
        }

        return [$rekening, $akunBank];
    }
}
