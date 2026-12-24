<?php

namespace App\Models;

use App\Models\Concerns\SerializesDatesInAppTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pengaturan kategori dana per program & organisasi (lihat migrasinya). */
class KmProgramKategori extends Model
{
    use SerializesDatesInAppTimezone;

    protected $table = 'km_program_kategori';

    protected $fillable = ['program_group_id', 'program', 'vihara_id', 'kategori', 'dipindahkan', 'total', 'jurnal_pelepasan', 'user_id'];

    protected $casts = ['jurnal_pelepasan' => 'array'];

    public function vihara(): BelongsTo
    {
        return $this->belongsTo(Vihara::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
