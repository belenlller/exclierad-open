<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudyCost extends Model
{
    use HasFactory;

    protected $fillable = [
        'study_id',
        'study_type_id',
        'price',
        'doctor_fee',
        'technician_fee',
        'material_cost',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'doctor_fee' => 'decimal:2',
        'technician_fee' => 'decimal:2',
        'material_cost' => 'decimal:2',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }
}
