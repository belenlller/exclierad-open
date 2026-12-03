<?php

namespace App\Models\Concerns;

/**
 * Columna `legacy_data` (la crea una migración de esquema; esta versión no la llena): datos de origen
 * sin equivalente en el modelo. Se lee como arreglo y NUNCA se serializa: no viaja a Inertia ni al
 * portal del paciente; quien la necesite la pide explícitamente ($model->legacy_data).
 */
trait HasLegacyData
{
    public function initializeHasLegacyData(): void
    {
        $this->mergeCasts(['legacy_data' => 'array']);
        $this->hidden = array_values(array_unique([...$this->hidden, 'legacy_data']));
    }
}
