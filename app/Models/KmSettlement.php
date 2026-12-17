<?php

namespace App\Models;

use App\Models\Concerns\SerializesDatesInAppTimezone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Settlement/payout dari KM Finance — diterima via webhook
 * POST /api/webhooks/km/settlements. Satu settlement mencairkan sejumlah
 * km_donations (gross), memotong komisi platform, dan mentransfer net ke
 * rekening bank vihara.
 *
 * Saat webhook diterima statusnya `menunggu_rekon` dan BELUM ada jurnal.
 * Jurnal (JE Dr rekening / Kr 1160 untuk net + pembayaran komisi
 * Dr 7140 / Kr 1160) baru dibuat saat rekonsiliasi bank yang mencocokkan
 * transfernya diselesaikan — lihat KmSettlementPosting.
 */
#[Fillable([
    'ref', 'vihara_id', 'bank_account_id', 'gross', 'komisi', 'net', 'status',
    'settled_at', 'reconciled_at', 'bank_statement_line_id',
    'journal_entry_id', 'komisi_pembayaran_id',
])]
class KmSettlement extends Model
{
    public const STATUS_MENUNGGU_REKON = 'menunggu_rekon';
    public const STATUS_SETTLED = 'settled';

    use SerializesDatesInAppTimezone;

    protected function casts(): array
    {
        return [
            'gross' => 'decimal:2',
            'komisi' => 'decimal:2',
            'net' => 'decimal:2',
            'settled_at' => 'datetime',
            'reconciled_at' => 'datetime',
        ];
    }

    public function vihara(): BelongsTo
    {
        return $this->belongsTo(Vihara::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(ViharaBankAccount::class, 'bank_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function komisiPembayaran(): BelongsTo
    {
        return $this->belongsTo(Pembayaran::class, 'komisi_pembayaran_id');
    }

    public function bankStatementLine(): BelongsTo
    {
        return $this->belongsTo(BankStatementLine::class);
    }

    public function donations(): HasMany
    {
        return $this->hasMany(KmDonation::class, 'settlement_id');
    }
}
