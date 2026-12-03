<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Plantilla de visibilidad de una vista para un rol. */
class RoleViewSetting extends Model
{
    protected $fillable = ['role', 'view_key', 'capability', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
