<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Orden recibida por HL7 (ORC/OBR) y el estudio que creó. El número del solicitante es el del origen. */
class Hl7Order extends Model
{
    protected $fillable = [
        'study_id', 'endpoint_id', 'placer_order_number', 'placer_group_number', 'service_code',
        'service_text', 'last_control',
    ];

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Hl7Endpoint::class, 'endpoint_id');
    }
}
