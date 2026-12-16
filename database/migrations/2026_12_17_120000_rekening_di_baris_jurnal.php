<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rekening fisik di baris jurnal yang menyentuh akun bank.
 *
 * Penerimaan, pembayaran, dan kas kecil sudah menyimpan rekeningnya di
 * dokumennya. Jurnal yang tidak punya dokumen — transfer antar rekening,
 * jurnal manual, setoran kas tunai — hanya menyebut akun COA, padahal satu
 * akun bisa dipakai beberapa rekening. Tanpa rekening, mutasi itu tidak bisa
 * muncul di rekonsiliasi rekening yang benar, dan saldo per rekening di Kas &
 * Bank tidak ikut menghitungnya.
 *
 * `saldo_awal`: jurnal manual pembuka saldo. Ikut saldo rekening, tetapi
 * tidak ikut rekonsiliasi karena bukan mutasi di rekening koran.
 *
 * Isi data lama: baris jurnal manual/transfer diberi rekening hanya bila
 * yayasannya punya TEPAT SATU rekening untuk akun itu; setoran tunai dari
 * rekening run-nya; jurnal manual berdeskripsi "saldo awal" ditandai.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->foreignId('bank_account_id')->nullable()->after('account_code')
                ->constrained('vihara_bank_accounts')->nullOnDelete();
        });
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->boolean('saldo_awal')->default(false)->after('reference');
        });

        // Rekening tunggal per (yayasan, akun COA).
        $tunggal = DB::table('vihara_bank_accounts')
            ->whereNotNull('coa_account_code')
            ->select('entity_id', 'coa_account_code', DB::raw('MIN(id) AS id'))
            ->groupBy('entity_id', 'coa_account_code')
            ->havingRaw('COUNT(*) = 1')
            ->get();
        foreach ($tunggal as $r) {
            DB::table('journal_lines')
                ->whereNull('bank_account_id')
                ->where('account_code', $r->coa_account_code)
                ->whereIn('journal_entry_id', DB::table('journal_entries')
                    ->select('id')
                    ->where('entity_id', $r->entity_id)
                    ->whereIn('reference_type', ['manual', 'transfer_rekening']))
                ->update(['bank_account_id' => $r->id]);
        }

        // Setoran kas tunai: rekeningnya = rekening rekonsiliasinya.
        $setoran = DB::table('bank_statement_lines as l')
            ->join('reconciliation_runs as r', 'r.id', '=', 'l.reconciliation_run_id')
            ->join('vihara_bank_accounts as b', 'b.id', '=', 'r.bank_account_id')
            ->whereNotNull('l.setoran_journal_entry_id')
            ->get(['l.setoran_journal_entry_id as je', 'b.id as bank', 'b.coa_account_code as coa']);
        foreach ($setoran as $s) {
            DB::table('journal_lines')
                ->where('journal_entry_id', $s->je)
                ->where('account_code', $s->coa)
                ->update(['bank_account_id' => $s->bank]);
        }

        DB::table('journal_entries')
            ->where('reference_type', 'manual')
            ->where('description', 'ilike', '%saldo awal%')
            ->update(['saldo_awal' => true]);
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropColumn('saldo_awal');
        });
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bank_account_id');
        });
    }
};
