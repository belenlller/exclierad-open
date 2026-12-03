<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Inscripción de un residente al programa Hospital Escuela ("Residentes Aplicados").
class ResidentProfile extends Model
{
    protected $fillable = [
        'user_id', 'grade', 'program', 'rotation', 'mentor_id', 'enrolled_at', 'active',
    ];

    protected $casts = [
        'enrolled_at' => 'date',
        'active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function mentor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mentor_id');
    }
}
