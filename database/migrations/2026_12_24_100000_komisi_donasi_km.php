<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Potongan KalyanaMitta per donasi (webhook `donation.komisi`), supaya kartu
 * "Di KalyanaMitta" bisa menampilkan neto sebelum donasinya ditransfer.
 * Hanya untuk tampilan: jurnal tetap memakai nominal penuh, dan setelah
 * ditransfer yang berlaku potongan transfernya. null = belum diketahui.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('km_donations', function (Blueprint $table) {
            $table->decimal('komisi', 18, 2)->nullable()->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('km_donations', function (Blueprint $table) {
            $table->dropColumn('komisi');
        });
    }
};
