<?php

namespace App\Domain\Pacs\Dimse;

/**
 * Un mensaje DIMSE recibido: comando ya decodificado, conjunto de datos (si trajo) y el contexto de
 * presentación por el que llegó.
 */
final class DimseMessage
{
    public const C_ECHO_RQ = 0x0030;
    public const N_SET_RQ = 0x0120;
    public const N_CREATE_RQ = 0x0140;
    public const NO_DATASET = 0x0101;

    /**
     * @param  array<string, string|array>  $command
     * @param  array<string, string|array>|null  $dataset
     */
    public function __construct(
        public readonly int $presentationContextId,
        public readonly string $abstractSyntax,
        public readonly string $transferSyntax,
        public readonly array $command,
        public readonly ?array $dataset,
    ) {}

    public function commandField(): int
    {
        return (int) DicomCodec::us($this->command, '00000100');
    }

    public function messageId(): int
    {
        return (int) DicomCodec::us($this->command, '00000110');
    }

    public function affectedSopClass(): ?string
    {
        return DicomCodec::str($this->command, '00000002');
    }

    public function affectedSopInstance(): ?string
    {
        return DicomCodec::str($this->command, '00001000');
    }

    public function requestedSopClass(): ?string
    {
        return DicomCodec::str($this->command, '00000003');
    }

    public function requestedSopInstance(): ?string
    {
        return DicomCodec::str($this->command, '00001001');
    }
}
