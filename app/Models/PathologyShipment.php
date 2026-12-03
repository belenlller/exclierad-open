<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Envío de muestras a patología (hoja de envío) con el acuse de recepción del laboratorio. */
class PathologyShipment extends Model
{
    protected $fillable = [
        'biopsy_procedure_id', 'pathology_lab_id', 'folio', 'sent_at', 'sent_by', 'courier', 'notes',
        'received_at', 'received_by_name', 'reception_registered_by',
    ];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'received_at' => 'datetime'];
    }

    public function procedure(): BelongsTo
    {
        return $this->belongsTo(BiopsyProcedure::class, 'biopsy_procedure_id');
    }

    public function lab(): BelongsTo
    {
        return $this->belongsTo(PathologyLab::class, 'pathology_lab_id');
    }

    public function specimens(): HasMany
    {
        return $this->hasMany(BiopsySpecimen::class)->orderBy('sequence');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
