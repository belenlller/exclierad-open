<?php

namespace App\Domain\Informes;

use App\Models\FormResponse;
use App\Models\Interpretation;
use App\Models\PacsStudy;
use App\Models\Study;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Arma los objetos DICOM del informe con DCMTK:
 *  - PDF encapsulado (dcmencap) del reporte firmado (cédula 52).
 *  - SR Comprehensive (xml2dsr) con los campos de la plantilla estructurada (cédula 120).
 * Paciente y estudio salen del estudio ligado en el PACS, para que el objeto caiga en el mismo
 * estudio; sin liga, de la ficha del paciente y con un StudyInstanceUID nuevo.
 */
class DicomReportBuilder
{
    /** Datos DICOM de paciente y estudio. */
    public static function header(Study $study): array
    {
        $study->loadMissing('patient');
        $uids = $study->pacsUids();
        $pacs = $uids ? PacsStudy::where('study_instance_uid', $uids[0])->first() : null;
        $p = $study->patient;
        $name = $pacs?->dicom_patient_name
            ?: mb_strtoupper(trim(($p?->paternal_last_name ?? '').' '.($p?->maternal_last_name ?? ''))).'^'.mb_strtoupper((string) $p?->first_name);
        $sex = match (mb_strtoupper(mb_substr((string) $p?->gender, 0, 1))) {
            'F', 'M' => mb_strtoupper(mb_substr((string) $p->gender, 0, 1)),
            'H' => 'M',
            default => 'O',
        };

        return [
            'patient_id' => $pacs?->dicom_patient_id ?: 'EXR'.$p?->id,
            'patient_name' => $name,
            'birth_date' => $pacs?->dicom_birth_date ? preg_replace('/\D/', '', (string) $pacs->dicom_birth_date) : $p?->birth_date?->format('Ymd'),
            'sex' => $sex,
            'study_uid' => $uids[0] ?? DicomUid::generate(),
            'linked' => (bool) $uids,
            'accession' => $pacs?->accession_number ?: (string) $study->id,
            'study_date' => $study->study_date?->format('Ymd') ?? now()->format('Ymd'),
        ];
    }

    /** PDF del informe encapsulado en DICOM. Devuelve [ruta, SOPInstanceUID]. */
    public function encapsulatedPdf(Interpretation $interpretation, string $pdfBytes, string $dir): array
    {
        $h = self::header($interpretation->study);
        $pdf = $dir.'/informe.pdf';
        $out = $dir.'/informe-pdf.dcm';
        file_put_contents($pdf, $pdfBytes);
        $sop = DicomUid::generate();
        $title = 'Informe '.($interpretation->studyType?->name ?? '');

        $this->run([
            $this->bin('dcmencap'), '+fp', '+t', $title,
            '+pn', $h['patient_name'], '+pi', $h['patient_id'], '+ps', $h['sex'],
            ...($h['birth_date'] ? ['+pb', $h['birth_date']] : []),
            '+mn', (string) brand('product', 'RIS'),
            '-k', 'SpecificCharacterSet=ISO_IR 192',
            '-k', 'StudyInstanceUID='.$h['study_uid'],
            '-k', 'SeriesInstanceUID='.DicomUid::generate(),
            '-k', 'SOPInstanceUID='.$sop,
            '-k', 'AccessionNumber='.$h['accession'],
            '-k', 'StudyDate='.$h['study_date'],
            '-k', 'SeriesNumber=900',
            '-k', 'Modality=DOC',
            $pdf, $out,
        ]);

        return [$out, $sop];
    }

    /** SR Comprehensive con los campos de la respuesta estructurada. Devuelve [ruta, SOPInstanceUID]. */
    public function structuredReport(FormResponse $response, string $dir, ?Interpretation $interpretation = null): array
    {
        $study = $response->study;
        $h = self::header($study);
        $sop = DicomUid::generate();
        $xml = $dir.'/sr.xml';
        $out = $dir.'/informe-sr.dcm';
        file_put_contents($xml, $this->srXml($response, $h, $sop, $interpretation));
        $this->run([$this->bin('xml2dsr'), $xml, $out]);

        return [$out, $sop];
    }

    /** XML en el formato de dsr2xml de DCMTK (dsr2xml.xsd). */
    public function srXml(FormResponse $response, array $h, string $sop, ?Interpretation $interpretation = null): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $code = fn (string $value, string $scheme, string $meaning) => "<value>{$e(mb_substr($value, 0, 16))}</value><scheme><designator>{$e($scheme)}</designator></scheme><meaning>{$e(mb_substr($meaning, 0, 64))}</meaning>";
        $concept = fn (array $f) => '<concept>'.$code(mb_strtoupper($f['key']), '99EXCLIE', $f['label']).'</concept>';
        $now = now();
        [$last, $first] = array_pad(explode('^', $h['patient_name'], 2), 2, '');
        $verified = $interpretation && $interpretation->approved_at;
        $items = [];

        foreach ($response->fields_snapshot as $f) {
            $v = $response->data[$f['key']] ?? null;
            if ($f['type'] === 'section' || $v === null || $v === []) {
                continue;
            }
            $rel = '<relationship>CONTAINS</relationship>';
            $items[] = match ($f['type']) {
                'number', 'calc' => "<num>{$rel}{$concept($f)}<value>{$e(rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.'))}</value><unit>"
                    .$code($f['unit'] ?: '1', 'UCUM', $f['unit'] ?: 'sin unidad').'</unit></num>',
                'select' => "<code>{$rel}{$concept($f)}".$code((string) $v, FormSchema::schemeFor($f),
                    collect(FormSchema::optionsFor($f))->firstWhere('code', $v)['label'] ?? (string) $v).'</code>',
                default => "<text>{$rel}{$concept($f)}<value>{$e(FormSchema::displayValue($f, $v))}</value></text>",
            };
        }
        if ($interpretation?->impresion) {
            $items[] = '<text><relationship>CONTAINS</relationship><concept>'.$code('121073', 'DCM', 'Impression')
                ."</concept><value>{$e($interpretation->impresion)}</value></text>";
        }
        $observer = $verified
            ? '<verification flag="VERIFIED"><observer pos="1"><datetime>'.$interpretation->approved_at->format('YmdHis')
                .'</datetime><name><last>'.$e(mb_strtoupper((string) $interpretation->approver?->name)).'</last></name><organization>'
                .$e((string) brand('clinic_name', 'RIS')).'</organization></observer></verification>'
            : '<verification flag="UNVERIFIED"/>';

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<report type="Comprehensive SR"><sopclass uid="1.2.840.10008.5.1.4.1.1.88.33">ComprehensiveSRStorage</sopclass>'
            .'<charset>ISO_IR 192</charset><modality>SR</modality>'
            .'<device><manufacturer>'.$e((string) brand('product', 'RIS')).'</manufacturer><model>RIS</model></device>'
            .'<patient><id>'.$e($h['patient_id']).'</id><name><last>'.$e($last).'</last><first>'.$e($first).'</first></name>'
            .($h['birth_date'] ? '<birthday><date>'.$e($h['birth_date']).'</date></birthday>' : '').'<sex>'.$e($h['sex']).'</sex></patient>'
            .'<study uid="'.$e($h['study_uid']).'"><date>'.$e($h['study_date']).'</date><accession><number>'.$e(mb_substr($h['accession'], 0, 16)).'</number></accession>'
            .'<description>'.$e($response->definition?->name).'</description></study>'
            .'<series uid="'.$e(DicomUid::generate()).'"><number>901</number></series>'
            .'<instance uid="'.$e($sop).'"><number>1</number></instance>'
            .'<document><completion flag="COMPLETE"/>'.$observer
            .'<content><date>'.$now->format('Ymd').'</date><time>'.$now->format('His').'</time>'
            .'<container flag="SEPARATE"><concept>'.$code('18748-4', 'LN', 'Diagnostic Imaging Report').'</concept>'
            .implode('', $items).'</container></content></document></report>';
    }

    private function bin(string $tool): string
    {
        return rtrim((string) config('informes.dcmtk_bin'), '/').'/'.$tool;
    }

    private function run(array $cmd): void
    {
        $result = Process::timeout(60)->run($cmd);
        if (! $result->successful()) {
            throw new RuntimeException(basename($cmd[0]).' falló: '.mb_substr(trim($result->errorOutput() ?: $result->output()), 0, 500));
        }
    }
}
