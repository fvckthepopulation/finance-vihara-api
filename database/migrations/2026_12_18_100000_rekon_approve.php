<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rekonsiliasi: posting per pasangan lewat Approve (bukan saat run selesai).
 *
 * - bank_statement_lines.approved_at/by: pasangan yang sudah di-approve —
 *   jurnalnya (settlement KM, setoran, penyesuaian) sudah diposting.
 *   Pasangan di run yang sudah selesai dianggap sudah di-approve.
 * - rekon_saran_ditolak: saran otomatis yang dilepas admin, supaya tidak
 *   disarankan lagi.
 * - km_rekon_outbox: satu settlement bisa punya beberapa kabar
 *   (direkon → dibatalkan → direkon lagi), dibedakan lewat `jenis`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable()->after('matched_journal_line_id');
            $table->foreignId('approved_by_user_id')->nullable()->after('approved_at')
                ->constrained('users')->nullOnDelete();
        });

        DB::statement("
            UPDATE bank_statement_lines l
            SET approved_at = COALESCE(r.completed_at, r.updated_at)
            FROM reconciliation_runs r
            WHERE r.id = l.reconciliation_run_id
              AND r.status = 'completed'
              AND l.matched_type IS NOT NULL
        ");

        Schema::create('rekon_saran_ditolak', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_statement_line_id')->constrained('bank_statement_lines')->cascadeOnDelete();
            $table->string('matched_type', 30);
            $table->unsignedBigInteger('matched_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['bank_statement_line_id', 'matched_type', 'matched_id'], 'rekon_saran_ditolak_unik');
        });

        Schema::table('km_rekon_outbox', function (Blueprint $table) {
            $table->dropUnique(['km_settlement_id']);
            $table->index('km_settlement_id');
            $table->string('jenis', 20)->default('reconciled')->after('ref'); // reconciled | unreconciled
        });
    }

    public function down(): void
    {
        Schema::table('km_rekon_outbox', function (Blueprint $table) {
            $table->dropColumn('jenis');
            $table->dropIndex(['km_settlement_id']);
            $table->unique('km_settlement_id');
        });
        Schema::dropIfExists('rekon_saran_ditolak');
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by_user_id');
            $table->dropColumn('approved_at');
        });
    }
};
