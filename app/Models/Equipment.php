<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Equipo/sala físico (TAC, RM, RX, USG). Unidad de capacidad de la agenda:
 * cada equipo es una columna en la vista por recurso.
 */
class Equipment extends Model
{
    use HasFactory;

    // "equipment" es incontable: fijamos la tabla para no depender del pluralizador.
    protected $table = 'equipment';

    protected $fillable = [
        'branch_id',
        'modality_id',
        'name',
        'code',
        'manufacturer',
        'model',
        'ae_title',
        'station_name',
        'serial_number',
        'ip_address',
        'dicom_port',
        'dicom_enabled',
        'mwl_enabled',
        'capacity',
        'sort_order',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'sort_order' => 'integer',
            'active' => 'boolean',
            'dicom_port' => 'integer',
            'dicom_enabled' => 'boolean',
            'mwl_enabled' => 'boolean',
        ];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function modality(): BelongsTo
    {
        return $this->belongsTo(Modality::class);
    }

    /**
     * Tipos de estudio asociados a la sala (cédula 89). Sin asociaciones, la sala hace todos los de su
     * modalidad (App\Domain\Agenda\RoomFinder).
     */
    public function studyTypes(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(StudyType::class, 'equipment_study_type');
    }

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
