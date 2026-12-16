<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Webhook KM yang ditahan karena organisasinya belum dipetakan
 * (lihat migration km_pending_events).
 */
class KmPendingEvent extends Model
{
    public const TYPE_DONATION_PAID = 'donation.paid';
    public const TYPE_SETTLEMENT = 'settlement';

    public const STATUS_MENUNGGU = 'menunggu';
    public const STATUS_DIPROSES = 'diproses';
    public const STATUS_GAGAL = 'gagal';
    public const STATUS_DITOLAK = 'ditolak';

    /** Status yang masih menunggu tindakan admin. */
    public const OPEN = [self::STATUS_MENUNGGU, self::STATUS_GAGAL];

    protected $fillable = [
        'event_type', 'ref', 'km_ulid', 'vihara_code', 'vihara_name', 'amount',
        'payload', 'status', 'last_error', 'vihara_id', 'handled_by_user_id', 'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'amount' => 'decimal:2',
            'processed_at' => 'datetime',
        ];
    }

    public function vihara(): BelongsTo
    {
        return $this->belongsTo(Vihara::class);
    }

    /** Masih ada event ULID ini yang menunggu → event baru ikut antre (jaga urutan). */
    public static function hasOpen(string $ulid): bool
    {
        return self::query()->where('km_ulid', $ulid)->whereIn('status', self::OPEN)->exists();
    }
}
