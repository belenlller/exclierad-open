<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Scout\Searchable;

/** Catálogo de códigos CIE (patrón Exclie; edition CIE-11 por defecto). */
class CieCode extends Model
{
    use Searchable;

    protected $fillable = ['code', 'title', 'edition', 'active'];

    public function toSearchableArray(): array
    {
        return ['code' => $this->code, 'title' => $this->title];
    }

    public function shouldBeSearchable(): bool
    {
        return (bool) $this->active;
    }
}
