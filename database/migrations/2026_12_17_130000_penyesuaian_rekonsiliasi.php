<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jurnal penyesuaian dari rekonsiliasi bank: baris rekening koran tanpa
 * dokumen di aplikasi (biaya admin, bunga, tarik tunai) ditandai dengan akun
 * lawannya. Seperti setoran kas tunai, jurnalnya baru dibuat saat
 * rekonsiliasi diselesaikan, jadi penandaan masih bisa dibatalkan tanpa jejak
 * di buku besar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->string('penyesuaian_account_code', 10)->nullable();
            $table->foreignId('penyesuaian_vihara_id')->nullable()->constrained('viharas')->nullOnDelete();
            $table->foreignId('penyesuaian_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('penyesuaian_journal_entry_id');
            $table->dropConstrainedForeignId('penyesuaian_vihara_id');
            $table->dropColumn('penyesuaian_account_code');
        });
    }
};
