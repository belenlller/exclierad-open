<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Patient extends Model
{
    use HasFactory;
    use Concerns\HasLegacyData;
    use Searchable; // Búsqueda vía Scout (Meilisearch en prod, database como fallback)

    // Exponer accesores derivados en la serialización a Inertia/JSON.
    protected $appends = ['full_name', 'age'];

    protected $fillable = [
        'first_name',
        'paternal_last_name',
        'maternal_last_name',
        'gender',
        'curp',
        'curp_verified_at',
        'birth_date',
        'state',
        'municipality',
        'address',
        'phone_primary',
        'phone_secondary',
        'occupation',
        'civil_status',
        'email',
        'referred_by',
        'medical_history',
        'is_unidentified',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'curp_verified_at' => 'datetime',
        'is_unidentified' => 'boolean',
        'medical_history' => 'array', // Auto JSON cast
    ];

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function allergies(): HasMany
    {
        return $this->hasMany(PatientAllergy::class);
    }

    public function antecedents(): HasMany
    {
        return $this->hasMany(PatientAntecedent::class);
    }

    public function clinicalNotes(): HasMany
    {
        return $this->hasMany(ClinicalNote::class);
    }

    public function clinicalFiles(): HasMany
    {
        return $this->hasMany(ClinicalFile::class);
    }

    /** Tarjeta de cliente frecuente (una por expediente). */
    public function loyaltyCard(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(LoyaltyCard::class);
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    // ── Unificación de expedientes (alias) ───────────────────────────────────

    /** Unificaciones donde este expediente fue absorbido (activa = es alias). */
    public function mergesAsSource(): HasMany
    {
        return $this->hasMany(PatientMerge::class, 'source_patient_id');
    }

    /** Unificaciones donde este expediente se conservó. */
    public function mergesAsTarget(): HasMany
    {
        return $this->hasMany(PatientMerge::class, 'target_patient_id');
    }

    /**
     * Expedientes vigentes: excluye los alias (absorbidos por una unificación activa). La verdad es
     * patient_merges, no una bandera en patients. Subconsulta portable (SQLite y MySQL).
     */
    public function scopeVigentes(Builder $query): Builder
    {
        return $query->whereNotExists(fn ($sub) => $sub->selectRaw('1')
            ->from('patient_merges')
            ->whereColumn('patient_merges.source_patient_id', 'patients.id')
            ->where('patient_merges.is_active', true));
    }

    /**
     * Búsqueda por nombre (y, con $columns, por contacto e identidad): cada palabra en cualquier orden y sin
     * importar acentos. Ver App\Support\PatientSearch (BM-01).
     */
    public function scopeBuscar(Builder $query, ?string $term, array $columns = \App\Support\PatientSearch::NAME_COLUMNS): Builder
    {
        \App\Support\PatientSearch::apply($query, $term, $columns, $this->getTable());

        return $query;
    }

    /**
     * ¿El buscador general usa Scout? Solo con Meilisearch (ya busca por palabras y sin acentos). Con el engine
     * `database`/`collection` el LIKE de Scout compara la frase completa contra cada columna y no encuentra
     * «nombre apellido» (BM-01), así que los buscadores usan scopeBuscar.
     */
    public static function searchUsesScout(): bool
    {
        return config('scout.driver') === 'meilisearch';
    }

    /** La unificación activa que hace de este expediente un alias (null si es vigente). */
    public function activeMergeAsSource(): ?PatientMerge
    {
        return PatientMerge::where('source_patient_id', $this->id)->where('is_active', true)->first();
    }

    public function isAlias(): bool
    {
        return PatientMerge::where('source_patient_id', $this->id)->where('is_active', true)->exists();
    }

    /**
     * Id del expediente vigente para un número de expediente (sigue la cadena de alias:
     * A → B → C devuelve C). Para un expediente vigente devuelve el mismo id.
     */
    public static function currentIdFor(int $id): int
    {
        $seen = [];
        while (! isset($seen[$id])) {
            $seen[$id] = true;
            $next = PatientMerge::where('source_patient_id', $id)->where('is_active', true)->value('target_patient_id');
            if (! $next) {
                return $id;
            }
            $id = (int) $next;
        }

        return $id;
    }

    /**
     * «Apellidos, Nombre» sin huecos (BM-09, BX-11): sin apellido materno no queda «BETA , PRUEBA».
     * Igual que lastFirst() de resources/js/lib/patientName.js y la nota de venta.
     */
    public static function lastFirst(?self $p): string
    {
        if (! $p) {
            return '';
        }
        $last = implode(' ', array_filter(array_map(fn ($s) => trim((string) $s), [$p->paternal_last_name, $p->maternal_last_name]), 'strlen'));

        return implode(', ', array_filter([$last, trim((string) $p->first_name)], 'strlen'));
    }

    protected function fullName(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->first_name} {$this->paternal_last_name} {$this->maternal_last_name}")
        );
    }

    /** Edad en años cumplidos, derivada de birth_date (null si no hay fecha). */
    protected function age(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->birth_date ? $this->birth_date->age : null
        );
    }

    /** Un alias no se indexa en el buscador (Meilisearch); con el engine database lo filtra vigentes(). */
    public function shouldBeSearchable(): bool
    {
        return ! $this->exists || ! $this->isAlias();
    }

    /**
     * Documento que se indexa en el motor de búsqueda. Sólo campos buscables
     * (texto): el resto (edad, conteo de estudios) se calcula al hidratar el modelo.
     */
    public function toSearchableArray(): array
    {
        // Sólo columnas REALES y de texto: el engine `database` (fallback de prod)
        // hace LIKE sobre cada clave, así que no puede incluir accesores como
        // full_name. Meilisearch matchea igual a través de los campos de nombre.
        return [
            'first_name' => $this->first_name,
            'paternal_last_name' => $this->paternal_last_name,
            'maternal_last_name' => $this->maternal_last_name,
            'curp' => $this->curp,
            'email' => $this->email,
            'phone_primary' => $this->phone_primary,
            'phone_secondary' => $this->phone_secondary,
        ];
    }
}
