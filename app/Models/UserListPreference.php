<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cómo ve cada usuario una lista (cédula 114, 118, 135 y 137): columnas visibles y su orden, y filtros
 * guardados con nombre. Una fila por (usuario, lista).
 */
class UserListPreference extends Model
{
    protected $fillable = ['user_id', 'list_key', 'columns', 'saved_filters'];

    protected function casts(): array
    {
        return ['columns' => 'array', 'saved_filters' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
