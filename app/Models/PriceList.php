<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PriceList extends Model
{
    use HasFactory;

    protected $table = 'price_list';

    protected $fillable = [
        'study_type_id',
        'payer_id',
        'price',
    ];

    protected $casts = [
        'price' => 'decimal:2',
    ];

    public function studyType(): BelongsTo
    {
        return $this->belongsTo(StudyType::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }
}
