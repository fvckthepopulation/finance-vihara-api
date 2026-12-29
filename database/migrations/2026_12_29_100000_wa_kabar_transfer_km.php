<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kabar WhatsApp dikirim saat Finance KM sudah mentransfer & settle, bukan
 * saat umat membayar. Catatan "sudah dikabarkan" jadi per transfer; catatan
 * lama per donasi tidak dipakai lagi (belum pernah ada kiriman).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('wa_notif_donasi');
        Schema::create('wa_notif_transfer', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('km_settlement_id')->constrained('km_settlements')->cascadeOnDelete();
            $table->timestamp('terkirim_at');
            $table->primary(['user_id', 'km_settlement_id']);
            $table->index(['user_id', 'terkirim_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_notif_transfer');
        Schema::create('wa_notif_donasi', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('km_donation_id')->constrained('km_donations')->cascadeOnDelete();
            $table->timestamp('terkirim_at');
            $table->primary(['user_id', 'km_donation_id']);
            $table->index(['user_id', 'terkirim_at']);
        });
    }
};
