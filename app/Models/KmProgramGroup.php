<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kelompok program donasi KM (lihat migration km_program_groups). */
class KmProgramGroup extends Model
{
    protected $fillable = ['name', 'transaction_name_id'];

    public function aliases(): HasMany
    {
        return $this->hasMany(KmProgramAlias::class, 'group_id');
    }

    public function donations(): HasMany
    {
        return $this->hasMany(KmDonation::class, 'program_group_id');
    }

    public function transactionName(): BelongsTo
    {
        return $this->belongsTo(TransactionName::class);
    }
}
