<?php

namespace App\Models;

use App\Models\Concerns\SerializesDatesInAppTimezone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Donasi paid dari KM Finance (KalyanaMitta) — diterima via webhook
 * POST /api/webhooks/km/donations/paid. Setiap baris auto-membuat satu
 * penerimaan posted (Dr 1160 Piutang KalyanaMitta / Kr 4xxx).
 * Status: paid (uang masih di KM) → ditransfer (KM sudah settle, menunggu
 * rekonsiliasi vihara) → settled (transfernya cocok di rekening koran).
 */
#[Fillable([
    'km_donation_id', 'ref', 'vihara_id', 'category', 'kategori_km', 'name', 'program_group_id', 'donor_name', 'donor_phone',
    'amount', 'komisi', 'status', 'paid_at', 'settled_at', 'settlement_id', 'penerimaan_id',
])]
class KmDonation extends Model
{
    public const STATUS_PAID = 'paid';
    public const STATUS_DITRANSFER = 'ditransfer';
    public const STATUS_SETTLED = 'settled';

    public const STATUS_LABELS = [
        self::STATUS_PAID => 'Di KalyanaMitta',
        self::STATUS_DITRANSFER => 'Ditransfer KM',
        self::STATUS_SETTLED => 'Settled',
    ];

    use SerializesDatesInAppTimezone;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'komisi' => 'decimal:2',
            'paid_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function vihara(): BelongsTo
    {
        return $this->belongsTo(Vihara::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(KmSettlement::class, 'settlement_id');
    }

    public function programGroup(): BelongsTo
    {
        return $this->belongsTo(KmProgramGroup::class, 'program_group_id');
    }

    public function penerimaan(): BelongsTo
    {
        return $this->belongsTo(Penerimaan::class, 'penerimaan_id');
    }
}
