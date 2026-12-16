<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Kunci nama program KM yang sudah dibersihkan → kelompoknya. */
class KmProgramAlias extends Model
{
    protected $fillable = ['key', 'group_id'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(KmProgramGroup::class, 'group_id');
    }
}
