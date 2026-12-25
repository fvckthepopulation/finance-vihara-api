<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kabar WhatsApp ke admin saat donasi KM sudah dibayar. Per pengguna, mati
 * sampai dicentang; `wa_notif_donasi` mencatat donasi yang sudah dikabarkan
 * ke siapa, supaya tidak pernah dikabarkan dua kali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('no_wa', 15)->nullable()->unique();
            // Kosong = tidak dikabari. Donasi sebelum waktu ini tidak ikut.
            $table->timestamp('wa_donasi_sejak')->nullable();
            $table->timestamp('wa_donasi_gagal_at')->nullable();
        });
        Schema::create('wa_notif_donasi', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('km_donation_id')->constrained('km_donations')->cascadeOnDelete();
            $table->timestamp('terkirim_at');
            $table->primary(['user_id', 'km_donation_id']);
            $table->index(['user_id', 'terkirim_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_notif_donasi');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['no_wa', 'wa_donasi_sejak', 'wa_donasi_gagal_at']));
    }
};
