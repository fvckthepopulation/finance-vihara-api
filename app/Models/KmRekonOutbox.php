<?php

namespace App\Models;

use App\Models\Concerns\SerializesDatesInAppTimezone;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Antrean kabar ke KM API bahwa settlement KM sudah direkon (lihat
 * KmRekonNotifier). pending → sent; failed hanya bila KM menolak isinya (422).
 */
#[Fillable([
    'km_settlement_id', 'ref', 'jenis', 'payload', 'status', 'attempts',
    'last_error', 'last_response', 'sent_at',
])]
class KmRekonOutbox extends Model
{
    use SerializesDatesInAppTimezone;

    public const STATUS_PENDING = 'pending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** Kabar "sudah direkon" / "rekonnya dibatalkan". */
    public const JENIS_REKON = 'reconciled';
    public const JENIS_BATAL = 'unreconciled';

    protected $table = 'km_rekon_outbox';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'last_response' => 'array',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(KmSettlement::class, 'km_settlement_id');
    }
}
