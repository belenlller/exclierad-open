<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Servicio de otro estudio que se informa dentro de un informe combinado (matriz 2, renglones 14 y 25). */
class ReportGroupMember extends Model
{
    protected $fillable = ['report_group_id', 'study_id', 'study_type_id', 'added_by', 'removed_at', 'removed_by'];

    protected $casts = ['removed_at' => 'datetime'];

    public function group(): BelongsTo
    {
        return $this->belongsTo(ReportGroup::class, 'report_group_id');
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }
}
