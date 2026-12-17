<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Antrean kabar "settlement KM sudah direkon" ke KM API
 * (POST {KM_API_URL}/api/v1/vihara-finance/donations/reconciled), supaya
 * donasinya tampil Selesai di aplikasi KM. Satu baris per settlement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('km_rekon_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('km_settlement_id')->unique()->constrained('km_settlements')->cascadeOnDelete();
            $table->string('ref', 100);
            $table->json('payload');
            $table->string('status', 20)->default('pending')->index(); // pending | sent | failed
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->json('last_response')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('km_rekon_outbox');
    }
};
