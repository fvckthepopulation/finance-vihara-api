<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settlement KM baru dianggap selesai setelah DIREKONSILIASI vihara.
 *
 * Alur lama: webhook settlement dari KM Finance langsung membuat jurnal
 * komisi + jurnal uang masuk bank dan menandai donasi settled — padahal
 * vihara belum melihat uangnya di rekening koran.
 *
 * Alur baru:
 *  - donasi paid      → km_donations.status = paid       (Di KalyanaMitta)
 *  - webhook settle   → km_settlements.status = menunggu_rekon, donasi = ditransfer
 *                       (belum ada jurnal)
 *  - rekon selesai    → baris rekening koran (berita berisi kode group)
 *                       dicocokkan ke settlement; jurnal komisi + bank dibuat,
 *                       settlement & donasi = settled.
 *
 * Settlement lama yang sudah berjurnal ditandai settled apa adanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('km_settlements', function (Blueprint $table) {
            $table->string('status', 20)->default('menunggu_rekon')->after('net');
            $table->timestampTz('reconciled_at')->nullable()->after('settled_at');
            $table->foreignId('bank_statement_line_id')->nullable()->after('reconciled_at')
                ->constrained('bank_statement_lines')->nullOnDelete();
            $table->index('status');
        });

        // Settlement yang sudah ada = sudah dijurnal oleh alur lama.
        DB::table('km_settlements')->update(['status' => 'settled']);

        // km_donations.status: enum (paid, settled) → tambah 'ditransfer'.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE km_donations DROP CONSTRAINT IF EXISTS km_donations_status_check');
            DB::statement("ALTER TABLE km_donations ADD CONSTRAINT km_donations_status_check CHECK (status IN ('paid', 'ditransfer', 'settled'))");
        } else {
            Schema::table('km_donations', function (Blueprint $table) {
                $table->string('status', 20)->default('paid')->change();
            });
        }
    }

    public function down(): void
    {
        DB::table('km_donations')->where('status', 'ditransfer')->update(['status' => 'paid']);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE km_donations DROP CONSTRAINT IF EXISTS km_donations_status_check');
            DB::statement("ALTER TABLE km_donations ADD CONSTRAINT km_donations_status_check CHECK (status IN ('paid', 'settled'))");
        }

        Schema::table('km_settlements', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropConstrainedForeignId('bank_statement_line_id');
            $table->dropColumn(['status', 'reconciled_at']);
        });
    }
};
