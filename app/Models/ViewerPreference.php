<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Disposición y monitor del visor que un usuario prefiere para una modalidad (segunda matriz, 19 y 34). Una
 * fila por (usuario, alcance); el alcance es la modalidad principal del estudio o «*».
 */
class ViewerPreference extends Model
{
    protected $fillable = ['user_id', 'scope', 'layout', 'screen', 'learn'];

    protected function casts(): array
    {
        return ['layout' => 'array', 'screen' => 'array', 'learn' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
