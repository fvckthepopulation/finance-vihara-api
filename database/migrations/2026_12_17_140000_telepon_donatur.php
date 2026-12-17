<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nomor telepon donatur, ditampilkan di kolom Donatur menu Penerimaan Dana
 * Umat. Donasi KalyanaMitta membawanya lewat webhook (`donor_phone`);
 * penerimaan manual mengisinya dari form. Opsional: data lama tetap kosong.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('penerimaan', function (Blueprint $table) {
            $table->string('source_phone', 30)->nullable()->after('source_name');
        });
        Schema::table('km_donations', function (Blueprint $table) {
            $table->string('donor_phone', 30)->nullable()->after('donor_name');
        });
    }

    public function down(): void
    {
        Schema::table('km_donations', function (Blueprint $table) {
            $table->dropColumn('donor_phone');
        });
        Schema::table('penerimaan', function (Blueprint $table) {
            $table->dropColumn('source_phone');
        });
    }
};
