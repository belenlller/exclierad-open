<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "Qué ampara" un renglón de pago: un servicio (study_type) de un estudio. */
class PaymentTenderCover extends Model
{
    protected $fillable = ['payment_tender_id', 'study_id', 'study_type_id'];

    public function tender(): BelongsTo
    {
        return $this->belongsTo(PaymentTender::class, 'payment_tender_id');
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
