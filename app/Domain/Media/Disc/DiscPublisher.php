<?php

namespace App\Domain\Media\Disc;

use App\Models\DiscJob;

/**
 * Salida del disco ya armado. Cada robot de quemado tiene su adaptador; el genérico es la carpeta vigilada
 * (HotFolderPublisher), que es como trabajan los robots comunes. Sin robot, la ISO se descarga y se graba
 * en la estación (DownloadPublisher, numeral 53).
 */
interface DiscPublisher
{
    /** Nombre corto que queda en disc_jobs.publisher. */
    public function name(): string;

    /** ¿Necesita la ISO o el árbol de archivos? */
    public function wantsIso(): bool;

    /**
     * Entrega el disco armado. Devuelve el estado siguiente (DiscJob::READY o DiscJob::AT_ROBOT).
     *
     * @param  array{iso: ?string, staging: string, label: string}  $built
     */
    public function submit(DiscJob $job, array $built): string;

    /**
     * Revisa un trabajo entregado: devuelve el estado nuevo y el motivo de error, o null si sigue igual.
     *
     * @return array{status: string, error: ?string}|null
     */
    public function poll(DiscJob $job): ?array;
}
