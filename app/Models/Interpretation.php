<?php

namespace App\Models;

use App\Support\ReportHtml;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Interpretation extends Model
{
    use HasFactory;
    use Concerns\HasLegacyData;

    protected $fillable = [
        'study_id',
        'study_type_id',
        'user_id',
        'text',
        'tecnica',
        'impresion',
        'diagnoses',
        'is_current',
        'version',
        'status',
        'approved_at',
        'approved_by',
        // Hospital Escuela (Fase 2 — docencia)
        'kind',
        'grade',
        'corrective_note',
        'reviewed_by',
        'reviewed_at',
        'draft_seconds',
        'used_template',
        'practice_source_id',
        // Cédula 119 y 126: firma de nivel 1 de quien transcribe sin perfil de firma (residente).
        'transcription_signed_at',
    ];

    protected $casts = [
        'is_current' => 'boolean',
        'approved_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'transcription_signed_at' => 'datetime',
        'diagnoses' => 'array',
        'grade' => 'integer',
        'draft_seconds' => 'integer',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    /** Reporte con marcado HTML, saneado con lista blanca; null si es texto llano. */
    protected function textHtml(): Attribute
    {
        return Attribute::get(fn () => ReportHtml::isHtml($this->text) ? ReportHtml::sanitize($this->text) : null)
            ->shouldCache();
    }

    /** El mismo reporte en texto llano, para precargar el editor (corregir = versión nueva). */
    protected function textPlain(): Attribute
    {
        return Attribute::get(fn () => $this->text_html !== null ? ReportHtml::toPlainText($this->text_html) : null)
            ->shouldCache();
    }

    /**
     * Para la pantalla: un reporte en HTML viaja saneado (text_html) y en texto llano (text_plain);
     * el HTML crudo no sale del servidor.
     */
    public function prepareForScreen(): static
    {
        $this->append(['text_html', 'text_plain']);
        if ($this->text_html !== null) {
            $this->makeHidden('text');
        }

        return $this;
    }

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_current', true);
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 11);
    }

    /** Usuario que APROBÓ/validó (puede diferir del autor). */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Maestro que revisó/calificó la práctica del residente. */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Práctica del residente que originó esta interpretación oficial corregida (doble interpretación). */
    public function practiceSource(): BelongsTo
    {
        return $this->belongsTo(Interpretation::class, 'practice_source_id');
    }

    /** Firmas de elaboración y revisión de esta versión (matriz 2, renglón 60). */
    public function signatures(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(InterpretationSignature::class);
    }

    public function scopeOficial(Builder $query): Builder
    {
        return $query->where('kind', 'oficial');
    }

    public function scopePractica(Builder $query): Builder
    {
        return $query->where('kind', 'practica');
    }
}
