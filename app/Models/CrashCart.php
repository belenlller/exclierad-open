<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Carro rojo (carro de paro). El checklist canónico vive aquí; cada revisión
 * diaria verifica ítem por ítem (con lote y caducidad) y re-sella el carro.
 */
class CrashCart extends Model
{
    public const ITEMS = [
        'adrenalina' => 'Adrenalina (epinefrina) 1mg/ml',
        'atropina' => 'Atropina 1mg',
        'amiodarona' => 'Amiodarona 150mg',
        'bicarbonato' => 'Bicarbonato de sodio 7.5%',
        'glucosa50' => 'Glucosa 50%',
        'solucion_fisiologica' => 'Solución fisiológica 0.9%',
        'laringoscopio' => 'Laringoscopio con hojas (revisar luz/pilas)',
        'tubos_endotraqueales' => 'Tubos endotraqueales (juego de medidas)',
        'canulas_guedel' => 'Cánulas de Guedel (juego)',
        'ambu' => 'Bolsa-válvula-mascarilla (Ambú) adulto/pediátrico',
        'desfibrilador' => 'Desfibrilador (carga y parches)',
        'aspirador' => 'Equipo de aspiración',
        'jeringas_agujas' => 'Jeringas y agujas (surtido)',
        'guantes_esteriles' => 'Guantes estériles',
    ];

    protected $fillable = ['branch_id', 'location', 'seal_number', 'status', 'last_check_at', 'active'];

    protected function casts(): array
    {
        return ['last_check_at' => 'datetime', 'active' => 'boolean'];
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function checks(): HasMany
    {
        return $this->hasMany(CrashCartCheck::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }
}
