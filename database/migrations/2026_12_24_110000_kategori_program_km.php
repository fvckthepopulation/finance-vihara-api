<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kategori dana per program KM & organisasi. Hanya ditambah, tidak pernah
 * diubah: baris terakhir = pengaturan yang berlaku, sisanya riwayat.
 * kategori null = kembali mengikuti kategori dari KM.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('km_program_kategori', function (Blueprint $table) {
            $table->id();
            $table->foreignId('program_group_id')->nullable()->constrained('km_program_groups')->nullOnDelete();
            $table->string('program'); // nama saat diatur; tetap terbaca bila programnya digabung
            $table->foreignId('vihara_id')->constrained('viharas')->cascadeOnDelete();
            $table->string('kategori', 50)->nullable();
            $table->unsignedInteger('dipindahkan')->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['program_group_id', 'vihara_id']);
        });
        Schema::table('km_donations', function (Blueprint $table) {
            $table->string('kategori_km', 50)->nullable()->after('category');
        });
        DB::table('km_donations')->update(['kategori_km' => DB::raw('category')]);
    }

    public function down(): void
    {
        Schema::table('km_donations', fn (Blueprint $table) => $table->dropColumn('kategori_km'));
        Schema::dropIfExists('km_program_kategori');
    }
};
