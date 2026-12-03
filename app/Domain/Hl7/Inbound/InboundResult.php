<?php

namespace App\Domain\Hl7\Inbound;

/** Lo que dejó un mensaje de entrada: el expediente y el estudio tocados, y una nota para la bitácora. */
final class InboundResult
{
    public function __construct(
        public readonly ?int $patientId = null,
        public readonly ?int $studyId = null,
        public readonly string $note = '',
    ) {}
}
