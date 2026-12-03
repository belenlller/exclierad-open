<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Estudios combinados bajo un mismo informe (matriz 2, renglones 14 y 25). */
class ReportGroup extends Model
{
    protected $fillable = ['patient_id', 'primary_study_id', 'primary_study_type_id', 'created_by', 'dissolved_at', 'dissolved_by'];

    protected $casts = ['dissolved_at' => 'datetime'];

    public function members(): HasMany
    {
        return $this->hasMany(ReportGroupMember::class);
    }

    public function activeMembers(): HasMany
    {
        return $this->members()->whereNull('removed_at');
    }

    public function primaryStudy(): BelongsTo
    {
        return $this->belongsTo(Study::class, 'primary_study_id');
    }

    public function primaryStudyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class, 'primary_study_type_id');
    }
}
