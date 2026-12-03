<?php

namespace App\Models;

use App\Support\PatientSearch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Cobertura del paciente (matriz 2, renglones 57 y 58): convenio, número de afiliación de la credencial y el
 * titular del seguro cuando no es el paciente (cónyuge, hijo, otro).
 */
class PatientCoverage extends Model
{
    public const RELATIONSHIPS = ['titular' => 'El mismo paciente', 'conyuge' => 'Cónyuge', 'hijo' => 'Hijo o hija', 'padre' => 'Padre o madre', 'otro' => 'Otro'];

    protected $fillable = ['patient_id', 'payer_id', 'member_number', 'holder_name', 'holder_relationship', 'holder_curp', 'valid_until'];

    protected $casts = ['valid_until' => 'date'];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    /**
     * Coberturas cuyo titular, credencial o CURP del titular coinciden con lo buscado (renglón 57: buscar a la
     * persona titular del seguro). El nombre del titular se compara por palabras y sin acentos.
     *
     * @return Collection<int, self>
     */
    public static function matching(string $term, int $limit = 10): Collection
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return collect();
        }
        $upper = mb_strtoupper($term);

        return self::query()->with(['patient', 'payer:id,name'])
            ->where(function ($q) use ($term, $upper) {
                $q->where('member_number', $term)->orWhere('holder_curp', $upper)
                    ->orWhere(function ($w) use ($term) {
                        foreach (PatientSearch::words($term) as $word) {
                            $w->where('holder_name', 'like', '%'.$word.'%');
                        }
                    });
            })
            ->limit($limit)->get();
    }

    public function holderLabel(): string
    {
        $rel = self::RELATIONSHIPS[$this->holder_relationship] ?? null;

        return trim(($this->holder_name ?: 'Sin titular').($rel && $this->holder_relationship !== 'titular' ? " ({$rel} del titular)" : ''));
    }
}
