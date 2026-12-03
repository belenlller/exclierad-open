<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reporte personalizado guardado por un usuario (cédula 131). La consulta la arma ReportBuilder. */
class CustomReport extends Model
{
    protected $fillable = ['name', 'user_id', 'is_public', 'definition'];

    protected function casts(): array
    {
        return ['is_public' => 'boolean', 'definition' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
