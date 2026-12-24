<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jurnal pelepasan yang dibuat karena donasi dipindahkan ke dana terikat:
 * dibalik lagi bila donasinya dikeluarkan dari dana itu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('km_program_kategori', fn (Blueprint $table) => $table->jsonb('jurnal_pelepasan')->nullable()->after('total'));
    }

    public function down(): void
    {
        Schema::table('km_program_kategori', fn (Blueprint $table) => $table->dropColumn('jurnal_pelepasan'));
    }
};
