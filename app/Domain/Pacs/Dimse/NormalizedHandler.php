<?php

namespace App\Domain\Pacs\Dimse;

/**
 * Lo que atiende las operaciones normalizadas (N-CREATE y N-SET) de una clase SOP dentro de una
 * asociación de DicomScpAssociation. C-ECHO lo contesta la asociación misma.
 */
interface NormalizedHandler
{
    /** UID de la clase SOP que atiende (p. ej. MPPS). */
    public function sopClassUid(): string;

    /**
     * @param  array<string, string|array>  $dataset
     * @return int estado DIMSE (0x0000 = éxito)
     */
    public function nCreate(string $sopInstanceUid, array $dataset, string $callingAet): int;

    /**
     * @param  array<string, string|array>  $dataset
     * @return int estado DIMSE (0x0000 = éxito)
     */
    public function nSet(string $sopInstanceUid, array $dataset, string $callingAet): int;
}
