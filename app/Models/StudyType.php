<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class StudyType extends Model
{
    use HasFactory;
    use Concerns\HasLegacyData;
    use Searchable; // Buscador de estudios en agenda/worklist (Meili o database según SCOUT_DRIVER)

    protected $fillable = [
        'modality_id',
        'name',
        'duration_minutes', // duración típica para proponer el fin de la cita (NULL = 30 min)
        'sat_product_key', // override de clave ProdServ (CFDI); el default vive en `emisores`
        'is_interpretable',
        // Biopsias: el tipo es un procedimiento intervencionista guiado por imagen (abre un caso).
        'is_interventional',
        'double_reading', // cédula 127: el reporte exige doble lectura (mastografía)
        'active',
        'points_percent', // % de puntos de cliente frecuente del servicio (default 2; 0 = no da)
    ];

    protected $casts = [
        'is_interpretable' => 'boolean',
        'is_interventional' => 'boolean',
        'double_reading' => 'boolean',
        'active' => 'boolean',
        'points_percent' => 'float',
        'duration_minutes' => 'integer',
    ];

    public function modality(): BelongsTo
    {
        return $this->belongsTo(Modality::class);
    }

    /** Protocolo del estudio (preparación, consentimiento, pasos del técnico). */
    public function protocol(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(StudyProtocol::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(PriceList::class);
    }

    public function feeRules(): HasMany
    {
        return $this->hasMany(FeeRule::class);
    }

    public function studies(): BelongsToMany
    {
        return $this->belongsToMany(Study::class, 'study_study_type');
    }

    public function studyCosts(): HasMany
    {
        return $this->hasMany(StudyCost::class);
    }

    public function interpretations(): HasMany
    {
        return $this->hasMany(Interpretation::class);
    }

    public function paymentCategories(): HasMany
    {
        return $this->hasMany(PaymentCategory::class);
    }

    /**
     * BOM de insumos del servicio (paridad con el sistema anterior: material necesario + cantidad).
     */
    public function materials(): BelongsToMany
    {
        return $this->belongsToMany(Material::class, 'study_type_materials')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    /**
     * Documento buscable. Solo columnas reales de texto (el engine `database`
     * hace LIKE sobre cada clave — mismo criterio que Patient).
     */
    public function toSearchableArray(): array
    {
        return [
            'name' => $this->name,
        ];
    }

    /** Solo estudios activos en el índice. */
    public function shouldBeSearchable(): bool
    {
        return (bool) $this->active;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * Servicios que se ofrecen en la unidad: todos si la unidad no tiene catálogo restringido (o no
     * se indica unidad); si lo tiene, solo los de su lista (branch_study_type).
     */
    public function scopeOfferedAt(Builder $query, ?int $branchId): Builder
    {
        if (! $branchId || ! Branch::whereKey($branchId)->where('catalog_restricted', true)->exists()) {
            return $query;
        }

        return $query->whereIn('study_types.id', fn ($q) => $q->select('study_type_id')->from('branch_study_type')->where('branch_id', $branchId));
    }

    public function scopeInterpretable(Builder $query): Builder
    {
        return $query->where('is_interpretable', true);
    }

    /** Biopsias: tipos intervencionistas (abren un caso en el módulo). */
    public function scopeInterventional(Builder $query): Builder
    {
        return $query->where('is_interventional', true);
    }
}
