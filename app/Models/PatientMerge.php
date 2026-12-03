<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Unificación de expedientes = ALIAS (nunca borrado). El expediente `source` queda como alias del
 * `target` mientras `is_active` sea true. Revertir lo marca NULL (patrón interpretations.is_current)
 * y conserva el renglón como bitácora. La lista exacta de lo movido vive en `items`.
 */
class PatientMerge extends Model
{
    protected $fillable = [
        'source_patient_id',
        'target_patient_id',
        'is_active',
        'reason',
        'score',
        'match_reasons',
        'source_snapshot',
        'summary',
        'merged_by',
        'reverted_at',
        'reverted_by',
        'revert_reason',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'match_reasons' => 'array',
            'source_snapshot' => 'array',
            'summary' => 'array',
            'reverted_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'source_patient_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Patient::class, 'target_patient_id');
    }

    public function mergedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'merged_by');
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PatientMergeItem::class);
    }

    public function pacsRelocations(): HasMany
    {
        return $this->hasMany(PacsRelocation::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Anota registros en la lista de lo movido. Es el punto que usan también los participantes
     * externos (p. ej. la tarjeta de puntos de Caja) para que su parte se pueda revertir.
     *
     * @param  iterable<int>  $ids
     */
    public function recordItems(string $table, iterable $ids, string $mode = PatientMergeItem::DIRECT, ?string $note = null): int
    {
        $now = now();
        $rows = [];
        foreach ($ids as $id) {
            $rows[] = [
                'patient_merge_id' => $this->id,
                'table_name' => $table,
                'record_id' => (int) $id,
                'mode' => $mode,
                'from_patient_id' => $this->source_patient_id,
                'to_patient_id' => $this->target_patient_id,
                'note' => $note,
                'created_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('patient_merge_items')->insert($chunk);
        }

        return count($rows);
    }

    /** Ids anotados como movidos (direct) de una tabla que aún no se han revertido. */
    public function pendingDirectIds(string $table): array
    {
        return $this->items()
            ->where('table_name', $table)
            ->where('mode', PatientMergeItem::DIRECT)
            ->whereNull('reverted_at')
            ->pluck('record_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Marca como revertidos los items (direct) de una tabla. */
    public function markItemsReverted(string $table, array $ids): void
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $this->items()
                ->where('table_name', $table)
                ->where('mode', PatientMergeItem::DIRECT)
                ->whereIn('record_id', $chunk)
                ->update(['reverted_at' => now()]);
        }
    }
}
