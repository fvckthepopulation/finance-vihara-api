<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kelompok program donasi KalyanaMitta.
 *
 * KM mengirim nama produk persis seperti ditulis ("Donasi Puja Bakti 10
 * Desember 2026", "Puja Bakti Minggu 6", …). Nama itu dibersihkan (tanggal,
 * tahun, "Minggu N", awalan "Donasi" dibuang) lalu dicocokkan ke kelompok:
 *
 *  - km_program_groups  : kelompok tampilan ("Puja Bakti"), opsional ditautkan
 *                         ke master Nama Penerimaan.
 *  - km_program_aliases : kunci nama bersih → kelompok. Penggabungan oleh
 *                         operator memindahkan alias, jadi donasi berikutnya
 *                         dengan penulisan yang sama ikut ke kelompok yang benar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('km_program_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('transaction_name_id')->nullable()->constrained('transaction_names')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('km_program_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->foreignId('group_id')->constrained('km_program_groups')->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::table('km_donations', function (Blueprint $table) {
            $table->foreignId('program_group_id')->nullable()->after('name')
                ->constrained('km_program_groups')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('km_donations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('program_group_id');
        });
        Schema::dropIfExists('km_program_aliases');
        Schema::dropIfExists('km_program_groups');
    }
};
