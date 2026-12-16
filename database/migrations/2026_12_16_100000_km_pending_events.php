<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Webhook KM dari organisasi yang belum dipetakan.
 *
 * Satu environment Finance Organisasi bisa berisi beberapa yayasan, dan data
 * KM tidak menyebut yayasan. Jadi organisasi KM yang ULID-nya belum dikenal
 * TIDAK lagi didaftarkan otomatis ke yayasan pertama: webhook-nya disimpan di
 * sini (dijawab 202 ke Finance KM), lalu admin memetakannya ke organisasi &
 * yayasan yang benar. Saat dipetakan, event diproses ulang sesuai urutan id.
 *
 * Status: menunggu → diproses | gagal (bisa diproses ulang) | ditolak.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('km_pending_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_type', 30);
            $table->string('ref', 100);
            $table->string('km_ulid', 26)->index();
            $table->string('vihara_code', 50)->nullable();
            $table->string('vihara_name')->nullable();
            $table->decimal('amount', 18, 2)->nullable();
            $table->json('payload');
            $table->string('status', 20)->default('menunggu')->index();
            $table->text('last_error')->nullable();
            $table->foreignId('vihara_id')->nullable()->constrained('viharas')->nullOnDelete();
            $table->foreignId('handled_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['event_type', 'ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('km_pending_events');
    }
};
