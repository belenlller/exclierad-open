<?php

declare(strict_types=1);

namespace App\Domain\Pacs\Viewer;

use DOMElement;

/**
 * Selección de imágenes clave (Key Object Selection Document, perfil IHE KIN): plantilla TID 2010 con el título
 * (código DCM, «Of Interest» por omisión), la nota del radiólogo y una referencia por imagen. Se arma en XML, se
 * convierte con `xml2dcm` y se valida leyéndolo con `dsrdump` antes de guardarlo.
 */
final class KeyObjectWriter
{
    public const SOP_CLASS = '1.2.840.10008.5.1.4.1.1.88.59';

    /** Títulos de documento de CID 7010 que ofrece el visor. */
    public const TITLES = [
        '113000' => 'Of Interest',
        '113003' => 'For Surgery',
        '113004' => 'For Teaching',
        '113005' => 'For Conference',
        '113006' => 'For Therapy',
        '113013' => 'Best In Set',
        '113001' => 'Rejected for Quality Reasons',
    ];

    public function __construct(private readonly Dcmtk $dcmtk) {}

    /**
     * @param  array<string, string|null>  $study
     * @param  array<string, mixed>  $ko  title_code, description, creator, images[{series, sop, sopClass, frame?}]
     * @return array{path: string, sop: string, series: string, validation: string}
     */
    public function write(array $study, array $ko, string $dir): array
    {
        $sop = DicomUid::make();
        $series = DicomUid::make();
        $code = array_key_exists((string) ($ko['title_code'] ?? ''), self::TITLES) ? (string) $ko['title_code'] : '113000';
        $images = array_values($ko['images'] ?? []);
        $now = now();
        // ISO_IR 192 (DicomXml lo declara): dsrdump no aplica su verificador de VR a UTF-8, así que no rechaza
        // mayúsculas acentuadas como dcmpschk en el GSPS, y la nota del radiólogo se guarda sin transliterar.
        $x = new DicomXml(DicomCharset::UTF8);
        $r = $x->root();

        $x->el($r, '0008,0012', 'DA', $now->format('Ymd'));
        $x->el($r, '0008,0013', 'TM', $now->format('His'));
        $x->el($r, '0008,0016', 'UI', self::SOP_CLASS);
        $x->el($r, '0008,0018', 'UI', $sop);
        $x->el($r, '0008,0020', 'DA', $study['study_date'] ?? '');
        $x->el($r, '0008,0023', 'DA', $now->format('Ymd'));
        $x->el($r, '0008,0030', 'TM', $study['study_time'] ?? '');
        $x->el($r, '0008,0033', 'TM', $now->format('His'));
        $x->el($r, '0008,0050', 'SH', $study['accession'] ?? '');
        $x->el($r, '0008,0060', 'CS', 'KO');
        $x->el($r, '0008,0070', 'LO', (string) brand('product'));
        $x->el($r, '0008,0090', 'PN', $study['referring'] ?? '');
        $x->el($r, '0008,103e', 'LO', 'IMAGENES CLAVE');
        $x->seq($r, '0008,1111', []); // Referenced Performed Procedure Step: tipo 2, vacío.
        $x->el($r, '0010,0010', 'PN', $study['patient_name'] ?? '');
        $x->el($r, '0010,0020', 'LO', $study['patient_id'] ?? '');
        $x->el($r, '0010,0030', 'DA', $study['patient_birth_date'] ?? '');
        $x->el($r, '0010,0040', 'CS', $study['patient_sex'] ?? '');
        $x->el($r, '0020,000d', 'UI', $study['study_uid']);
        $x->el($r, '0020,000e', 'UI', $series);
        $x->el($r, '0020,0010', 'SH', $study['study_id'] ?? '');
        $x->el($r, '0020,0011', 'IS', 9002);
        $x->el($r, '0020,0013', 'IS', 1);

        // Documento SR: contenedor raíz con el título, la plantilla 2010 y sus elementos.
        $x->el($r, '0040,a040', 'CS', 'CONTAINER');
        $this->concept($x, $r, $code, self::TITLES[$code]);
        $x->el($r, '0040,a050', 'CS', 'SEPARATE');
        $x->seq($r, '0040,a504', [function (DOMElement $it) use ($x) {
            $x->el($it, '0008,0105', 'CS', 'DCMR');
            $x->el($it, '0040,db00', 'CS', '2010');
        }]);

        // Evidencia: todas las imágenes del estudio a las que apunta el documento.
        $bySeries = [];
        foreach ($images as $img) {
            $bySeries[$img['series']][] = $img;
        }
        $x->seq($r, '0040,a375', [function (DOMElement $it) use ($x, $study, $bySeries) {
            $x->seq($it, '0008,1115', array_map(fn ($uid) => function (DOMElement $s) use ($x, $uid, $bySeries) {
                $x->seq($s, '0008,1199', array_map(fn ($img) => function (DOMElement $i) use ($x, $img) {
                    $x->el($i, '0008,1150', 'UI', $img['sopClass']);
                    $x->el($i, '0008,1155', 'UI', $img['sop']);
                }, $this->uniqueSops($bySeries[$uid])));
                $x->el($s, '0020,000e', 'UI', $uid);
            }, array_keys($bySeries)));
            $x->el($it, '0020,000d', 'UI', $study['study_uid']);
        }]);

        $content = [];
        $description = trim((string) ($ko['description'] ?? ''));
        if ($description !== '') {
            $content[] = function (DOMElement $it) use ($x, $description) {
                $x->el($it, '0040,a010', 'CS', 'CONTAINS');
                $x->el($it, '0040,a040', 'CS', 'TEXT');
                $this->concept($x, $it, '113012', 'Key Object Description');
                $x->el($it, '0040,a160', 'UT', mb_substr($description, 0, 1024));
            };
        }
        foreach ($images as $img) {
            $content[] = function (DOMElement $it) use ($x, $img) {
                $x->el($it, '0040,a010', 'CS', 'CONTAINS');
                $x->el($it, '0040,a040', 'CS', 'IMAGE');
                $x->seq($it, '0008,1199', [function (DOMElement $ref) use ($x, $img) {
                    $x->el($ref, '0008,1150', 'UI', $img['sopClass']);
                    $x->el($ref, '0008,1155', 'UI', $img['sop']);
                    if (! empty($img['frame'])) {
                        $x->el($ref, '0008,1160', 'IS', (int) $img['frame']);
                    }
                }]);
            };
        }
        $x->seq($r, '0040,a730', $content);

        $xml = $dir.'/'.$sop.'.xml';
        $dcm = $dir.'/'.$sop.'.dcm';
        $x->save($xml);
        $this->dcmtk->mustRun('xml2dcm', [$xml, $dcm]);
        $check = $this->dcmtk->run('dsrdump', ['+Pt', $dcm]);
        // dsrdump avisa con «W:» (por ejemplo, que su verificador de VR no cubre UTF-8); un «E:» es un error real.
        $err = trim($check->errorOutput());
        if ($check->failed() || preg_match('/^E:/m', $err) || ! str_contains($check->output(), 'Key Object Selection Document')) {
            throw new ViewerObjectException('La selección de imágenes clave no pasó la validación de DCMTK (dsrdump): '.mb_substr($err ?: $check->output(), 0, 400), 422);
        }
        @unlink($xml);

        return ['path' => $dcm, 'sop' => $sop, 'series' => $series, 'validation' => 'dsrdump: Key Object Selection Document sin errores'];
    }

    private function concept(DicomXml $x, DOMElement $parent, string $value, string $meaning): void
    {
        $x->seq($parent, '0040,a043', [function (DOMElement $it) use ($x, $value, $meaning) {
            $x->el($it, '0008,0100', 'SH', $value);
            $x->el($it, '0008,0102', 'SH', 'DCM');
            $x->el($it, '0008,0104', 'LO', $meaning);
        }]);
    }

    /**
     * @param  list<array<string, mixed>>  $images
     * @return list<array<string, mixed>>
     */
    private function uniqueSops(array $images): array
    {
        $seen = [];
        foreach ($images as $img) {
            $seen[$img['sop']] = $img;
        }

        return array_values($seen);
    }
}
