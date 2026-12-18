<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saldo akhir rekening koran diambil dari file yang diunggah, bukan diketik:
 * tanggal saldo itu (mutasi terakhir di file s/d akhir periode) dan nama
 * filenya disimpan supaya sumbernya bisa ditunjukkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reconciliation_runs', function (Blueprint $table) {
            $table->date('bank_balance_date')->nullable()->after('bank_closing_balance');
            $table->string('bank_balance_file', 255)->nullable()->after('bank_balance_date');
        });
    }

    public function down(): void
    {
        Schema::table('reconciliation_runs', function (Blueprint $table) {
            $table->dropColumn(['bank_balance_date', 'bank_balance_file']);
        });
    }
};
