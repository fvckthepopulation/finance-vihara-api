<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vihara dikenali lewat ULID KalyanaMitta, bukan kode V-NNN.
 *
 * Kode V-NNN dinomori sendiri-sendiri oleh Finance KM dan Vihara Finance,
 * jadi "V-002" di dua sistem bisa vihara yang berbeda. Webhook KM sekarang
 * membawa `vihara_ulid` (= ULID organisasi di KM) dan dicocokkan ke kolom ini.
 *
 * Kolom rekening lama di viharas dibuat boleh kosong: vihara yang didaftarkan
 * otomatis dari webhook KM belum punya rekening (rekening resmi ada di master
 * rekening yayasan). Form tambah vihara tetap mewajibkannya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('viharas', function (Blueprint $table) {
            $table->string('km_ulid', 26)->nullable()->unique()->after('code')
                ->comment('ULID organisasi di KalyanaMitta (Finance KM vihara.ulid)');
            $table->string('bank_name', 64)->nullable()->change();
            $table->string('bank_account_number', 32)->nullable()->change();
            $table->string('bank_account_holder')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('viharas', function (Blueprint $table) {
            $table->dropUnique(['km_ulid']);
            $table->dropColumn('km_ulid');
        });
    }
};
