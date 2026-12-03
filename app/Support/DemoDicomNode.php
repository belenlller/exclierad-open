<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Demo\DemoSnapshot;
use App\Models\PacsStudy;

/**
 * Nodo DICOM del demo público (la nota de diseño interna): el Orthanc del demo recibe estudios por DICOM (C-STORE) de
 * la estación o el equipo de un interesado, que los ve llegar a la lista del demo. Esta clase solo dice si está
 * encendido, con qué datos de conexión, y qué estudios llegaron; la configuración de Orthanc y del cortafuegos es de
 * la instalación (docs). Apagado por omisión, y solo existe con DEMO_PUBLICO.
 */
final class DemoDicomNode
{
    public const PATH = '/demo/nodo-dicom';

    public static function enabled(): bool
    {
        return PublicDemo::enabled() && (bool) config('demo.nodo_dicom.activo', false)
            && trim((string) config('demo.nodo_dicom.host', '')) !== '' && (int) config('demo.nodo_dicom.puerto', 0) > 0;
    }

    /** Datos de conexión que se muestran al visitante (nada secreto: AE, host, puerto y reglas). */
    public static function connection(): array
    {
        $c = (array) config('demo.nodo_dicom', []);

        return [
            'aet' => (string) ($c['aet'] ?? 'EXCLIEDEMO'),
            'host' => (string) ($c['host'] ?? ''),
            'puerto' => (int) ($c['puerto'] ?? 0),
            'tls' => (bool) ($c['tls'] ?? false),
            'aet_llamante' => (string) ($c['aet_llamante'] ?? ''),
            'servicios' => array_values(array_filter([
                'C-ECHO (verificación)',
                'C-STORE de entrada (enviar estudios al demo)',
                ($c['c_find'] ?? false) ? 'C-FIND (consultar lo que llegó)' : null,
                ($c['c_move'] ?? false) ? 'C-MOVE (recuperar hacia tu estación)' : null,
            ])),
            'max_estudio_mb' => (int) ($c['max_estudio_mb'] ?? 200),
            'max_total_mb' => (int) ($c['max_total_mb'] ?? 2048),
            'horas' => (int) config('demo.restablecer.horas', 24),
        ];
    }

    /**
     * Estudios que llegaron al PACS del demo y no son de la colección sembrada, ya leídos por rad:pacs-ligar (cada 5
     * minutos), del más nuevo al más viejo. Sin nombre ni fecha de nacimiento del paciente: lo que mande un visitante
     * lo ven todos, y no se exhibe por si alguien manda un estudio real.
     *
     * @return list<array<string, mixed>>
     */
    public static function arrivals(int $limit = 50): array
    {
        $protected = [];
        try {
            $snap = DemoSnapshot::fromConfig();
            $protected = $snap->exists() ? (array) ($snap->manifest()['pacs']['study_uids'] ?? []) : [];
        } catch (\Throwable) {
            $protected = [];
        }
        $q = PacsStudy::query()->where('created_at', '>=', now()->subHours(max(1, (int) config('demo.restablecer.horas', 24) ?: 24)));
        if ($protected !== []) {
            $q->whereNotIn('study_instance_uid', $protected);
        }

        return $q->latest('id')->limit($limit)->get()->map(fn (PacsStudy $p) => [
            'id' => $p->id,
            'llego' => $p->created_at?->toIso8601String(),
            'aet' => $p->source_aet,
            'modalidades' => $p->modalities,
            'descripcion' => $p->description,
            'imagenes' => (int) $p->instances_count,
            'series' => (int) $p->series_count,
            'fecha_estudio' => $p->study_date ? (string) $p->study_date : null,
            'estado' => $p->state,
            'ligado' => $p->studies()->exists(),
            'study_uid' => $p->study_instance_uid,
        ])->all();
    }
}
