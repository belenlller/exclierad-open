<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un registro de la lista exacta de lo movido por una unificación (para revertir). */
class PatientMergeItem extends Model
{
    public const UPDATED_AT = null;

    /** Se reasignó su patient_id al expediente final. */
    public const DIRECT = 'direct';

    /** Viaja con su estudio (interpretación, pago, token, imagen): no cambia nada propio. */
    public const DERIVED = 'derived';

    /** No se movió: el expediente final ya tenía el mismo vínculo (unique). Se queda en el alias. */
    public const SKIPPED = 'skipped';

    protected $fillable = [
        'patient_merge_id',
        'table_name',
        'record_id',
        'mode',
        'from_patient_id',
        'to_patient_id',
        'reverted_at',
        'note',
    ];

    protected function casts(): array
    {
        return ['reverted_at' => 'datetime'];
    }

    public function merge(): BelongsTo
    {
        return $this->belongsTo(PatientMerge::class, 'patient_merge_id');
    }
}
