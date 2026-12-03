<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lista de verificación de cirugía segura (OMS/AESP): entrada, tiempo fuera, salida. */
class SurgicalChecklist extends Model
{
    // Ítems canónicos de cada momento (la UI los pinta; el JSON guarda done/by/at).
    public const ITEMS = [
        'sign_in' => [
            'identidad' => 'Identidad, sitio, procedimiento y consentimiento confirmados',
            'sitio_marcado' => 'Sitio quirúrgico marcado',
            'anestesia_lista' => 'Chequeo de seguridad anestésica completo',
            'oximetro' => 'Oxímetro de pulso colocado y funcionando',
            'alergias' => 'Alergias conocidas revisadas',
            'via_aerea' => 'Riesgo de vía aérea difícil / aspiración evaluado',
        ],
        'time_out' => [
            'equipo_presentado' => 'Todo el equipo presentado por nombre y función',
            'confirmacion' => 'Paciente, sitio y procedimiento confirmados en voz alta',
            'antibiotico' => 'Profilaxis antibiótica administrada (últimos 60 min)',
            'imagenes' => 'Imágenes esenciales visibles',
            'pasos_criticos' => 'Pasos críticos y duración prevista revisados',
        ],
        'sign_out' => [
            'procedimiento_registrado' => 'Nombre del procedimiento registrado',
            'conteo' => 'Conteo de gasas, compresas e instrumental correcto',
            'etiquetado' => 'Piezas/muestras etiquetadas (paciente y origen)',
            'equipo_problemas' => 'Problemas de equipo identificados',
            'plan_recuperacion' => 'Plan de recuperación y manejo comunicado',
        ],
    ];

    /**
     * Biopsias: pausa de seguridad del procedimiento intervencionista. Reutiliza esta tabla y el
     * mismo formato ({clave: {done, by, at}}) en el momento `time_out`; en un caso de biopsia es el
     * único momento y `completed_at` marca la pausa completa. Es BLOQUEANTE: sin ella no se
     * registran muestras (BiopsyController::storeSpecimen).
     */
    public const BIOPSY_TIME_OUT = [
        'identidad' => 'Identidad confirmada con dos identificadores (nombre completo y fecha de nacimiento)',
        'procedimiento' => 'Procedimiento confirmado con el paciente y con la orden',
        'sitio' => 'Sitio y lesión objetivo confirmados en las imágenes',
        'lateralidad' => 'Lateralidad marcada y confirmada',
        'consentimiento' => 'Consentimiento informado firmado',
        'alergias' => 'Alergias revisadas',
        'anticoagulacion' => 'Anticoagulación revisada',
    ];

    protected $fillable = ['study_id', 'sign_in', 'time_out', 'sign_out', 'completed_at'];

    /** ¿La pausa de seguridad de biopsia tiene todos sus puntos confirmados? */
    public function isBiopsyPauseComplete(): bool
    {
        $done = $this->time_out ?? [];
        foreach (array_keys(self::BIOPSY_TIME_OUT) as $key) {
            if (empty($done[$key]['done'])) {
                return false;
            }
        }

        return true;
    }

    protected function casts(): array
    {
        return [
            'sign_in' => 'array',
            'time_out' => 'array',
            'sign_out' => 'array',
            'completed_at' => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class);
    }
}
