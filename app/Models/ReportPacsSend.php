<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Bitácora de cada envío del informe al PACS (cédula 52). */
class ReportPacsSend extends Model
{
    protected $fillable = ['interpretation_id', 'kind', 'sop_instance_uid', 'status', 'detail', 'user_id'];
}
