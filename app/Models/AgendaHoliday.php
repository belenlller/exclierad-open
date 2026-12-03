<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Día festivo de la agenda (matriz 2, renglón 54); `branch_id` NULL = toda la instalación. */
class AgendaHoliday extends Model
{
    protected $fillable = ['date', 'branch_id', 'name', 'created_by'];

    protected $casts = ['date' => 'date'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
