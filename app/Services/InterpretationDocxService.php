<?php

namespace App\Services;

use App\Domain\Informes\SigningProfile;
use App\Models\DocumentSeal;
use App\Models\Interpretation;
use App\Models\Study;
use App\Support\Impresos\PrintBrand;
use App\Support\Informes\ReportFormat;
use App\Support\Informes\ReportImages;
use App\Support\ReportHtml;
use App\Support\UserSignature;
use Illuminate\Support\Collection;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Shared\Html;

/**
 * El informe en Word (.docx), con el mismo membrete, ficha, secciones, autoría y firma que el PDF
 * (matriz 2, renglón 60). Se arma con PHPOffice/PHPWord (LGPL 3.0: se usa sin modificar desde
 * Composer, lo que permite el uso comercial; si algún día se modifica la librería, esas
 * modificaciones se publican). No se integra Microsoft Word: el archivo se abre en Word, LibreOffice
 * o Pages.
 *
 * NOM-004: sale siempre la versión vigente; el borrador lleva su franja. El cuerpo es el HTML saneado
 * (App\Support\ReportHtml) con las imágenes clave del estudio.
 */
class InterpretationDocxService
{
    /** Ancho útil de la hoja carta con márgenes de 0.75 in, en twips (1 in = 1440). */
    private const CONTENT_TWIPS = 10080;

    /** Ancho máximo de una imagen clave en el cuerpo, en px de Word (96 por pulgada). */
    private const IMAGE_MAX_PX = 520;

    public function __construct(private readonly InterpretationPdfService $pdfService) {}

    /** Construye el documento y devuelve la ruta de un archivo temporal .docx. */
    public function build(Study $study, Collection $interpretations): string
    {
        $study->loadMissing(['patient', 'doctor', 'branch', 'technician', 'equipment']);
        $doc = PrintBrand::for($study->branch);
        $format = ReportFormat::get();
        $word = new PhpWord;
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize($format['body_pt']);
        $word->getDocInfo()->setTitle($format['title'])->setCreator($doc->name());

        $section = $word->addSection([
            'paperSize' => 'Letter', 'marginLeft' => 1080, 'marginRight' => 1080, 'marginTop' => 720, 'marginBottom' => 720,
            'headerHeight' => 360, 'footerHeight' => 360,
        ]);
        $issuedAt = $interpretations->pluck('approved_at')->filter()->max() ?? now();
        $this->header($section, $doc, $study, $interpretations, $format, $issuedAt);
        $this->footer($section, $doc, $study, $interpretations);

        foreach ($interpretations->values() as $i => $interpretation) {
            if ($i > 0) {
                $section->addPageBreak();
            }
            $this->report($section, $study, $interpretation, $format);
        }

        $path = tempnam(sys_get_temp_dir(), 'informe-').'.docx';
        IOFactory::createWriter($word, 'Word2007')->save($path);

        return $path;
    }

    public function filenameForStudy(Study $study): string
    {
        return preg_replace('/\.pdf$/', '.docx', $this->pdfService->filenameForStudy($study));
    }

    private function header(Section $section, PrintBrand $doc, Study $study, Collection $interpretations, array $format, $issuedAt): void
    {
        $header = $section->addHeader();
        $accent = ltrim($doc->accent(), '#');
        $table = $header->addTable(['width' => 100 * 50, 'unit' => 'pct', 'cellMargin' => 0]);
        $table->addRow();
        $left = $table->addCell(self::CONTENT_TWIPS * 0.58);
        $logo = $doc->logo();
        if ($logo && is_file($logo)) {
            $left->addImage($logo, ['height' => 42]);
        } else {
            $left->addText($doc->name(), ['bold' => true, 'size' => 14, 'color' => $accent]);
        }
        foreach (array_filter([$doc->legalLine(), $doc->branchLabel(), implode(' · ', $doc->contactLines())]) as $line) {
            $left->addText($line, ['size' => 8, 'color' => '475569'], ['spaceAfter' => 0]);
        }
        $right = $table->addCell(self::CONTENT_TWIPS * 0.42);
        $right->addText(mb_strtoupper($format['title']), ['bold' => true, 'size' => 10, 'color' => $accent], ['alignment' => 'right', 'spaceAfter' => 0]);
        foreach ([$doc->placeAndDate($issuedAt), 'Folio #'.$study->id, 'Emitido el '.now()->format('d/m/Y H:i')] as $line) {
            $right->addText($line, ['size' => 8, 'color' => '475569'], ['alignment' => 'right', 'spaceAfter' => 0]);
        }

        // Ficha del paciente en cada hoja, como el PDF.
        $patient = $study->patient;
        $name = trim("{$patient->paternal_last_name} {$patient->maternal_last_name} {$patient->first_name}");
        $birth = $patient->birth_date ? \Carbon\Carbon::parse($patient->birth_date)->format('d/m/Y') : 'N/D';
        $sex = match (mb_strtoupper(trim((string) $patient->gender))) {
            'M', 'H', 'MASCULINO', 'HOMBRE' => 'Masculino', 'F', 'FEMENINO', 'MUJER' => 'Femenino', default => 'N/D',
        };
        $services = $interpretations->map(fn (Interpretation $i) => $i->studyType?->name)->filter()->unique()->join(' · ');
        $ficha = $header->addTable(['borderSize' => 4, 'borderColor' => 'e2e8f0', 'cellMargin' => 50, 'width' => 100 * 50, 'unit' => 'pct']);
        $rows = [
            ['Paciente', $name, 'Nacimiento / edad', $birth.($patient->age !== null ? ' · '.$patient->age.' años' : '')],
            ['Estudio', $services ?: 'Estudio clínico', 'Sexo', $sex],
            ['Médico que envía', $study->doctor?->name ?? 'A quien corresponda', 'Fecha del estudio',
                \Carbon\Carbon::parse($study->study_date)->format('d/m/Y H:i').($study->branch ? ' · '.$study->branch->displayShortName() : '')],
        ];
        foreach ($rows as [$k1, $v1, $k2, $v2]) {
            $ficha->addRow();
            $ficha->addCell(1500)->addText($k1, ['size' => 7.5, 'color' => '64748b'], ['spaceAfter' => 0]);
            $ficha->addCell(3700)->addText($v1, ['size' => 8.5, 'bold' => $k1 === 'Paciente'], ['spaceAfter' => 0]);
            $ficha->addCell(1600)->addText($k2, ['size' => 7.5, 'color' => '64748b'], ['spaceAfter' => 0]);
            $ficha->addCell(3280)->addText($v2, ['size' => 8.5], ['spaceAfter' => 0]);
        }
        $header->addTextBreak(1, ['size' => 4]);
    }

    private function footer(Section $section, PrintBrand $doc, Study $study, Collection $interpretations): void
    {
        $footer = $section->addFooter();
        $small = ['size' => 7, 'color' => '64748b'];
        $p = ['spaceAfter' => 0];
        foreach (array_filter([$doc->contactLine(), ...$doc->sanitaryLines(), $doc->privacyLine()]) as $line) {
            $footer->addText($line, $small, $p);
        }
        $folio = 'Folio #'.$study->id.($interpretations->count() === 1 ? ' · Versión '.$interpretations->first()->version.' del reporte' : '');
        $footer->addText(trim($doc->get('legal_footer').' '.$folio), $small, $p);
        $footer->addPreserveText('Página {PAGE} de {NUMPAGES}', $small, ['alignment' => 'right', 'spaceAfter' => 0]);
    }

    private function report(Section $section, Study $study, Interpretation $interpretation, array $format): void
    {
        $interpretation->loadMissing(['user', 'studyType', 'reviewer', 'approver', 'practiceSource.user']);
        $isApproved = (int) $interpretation->status === 11;
        $label = ['bold' => true, 'size' => 8.5, 'color' => '64748b', 'allCaps' => true];

        $section->addText($interpretation->studyType?->name ?? 'Estudio', ['bold' => true, 'size' => 13], ['spaceAfter' => 80]);
        if ($combined = \App\Domain\Informes\ReportGroups::printLines($interpretation)) {
            $section->addText('Informe combinado con: '.implode('; ', $combined), ['size' => 8.5, 'color' => '475569'], ['spaceAfter' => 80]);
        }
        if (! $isApproved) {
            $section->addText('BORRADOR: sin validez como resultado hasta su aprobación', ['bold' => true, 'color' => 'b45309', 'size' => 9],
                ['shading' => ['fill' => 'fef3c7'], 'spaceAfter' => 120]);
        }
        if (filled($interpretation->tecnica)) {
            $section->addText($format['label_tecnica'], $label, ['spaceAfter' => 20]);
            $this->plain($section, (string) $interpretation->tecnica);
        }

        $body = ReportHtml::render($interpretation->text);
        if (! (ReportHtml::isHtml($interpretation->text) && blank($interpretation->tecnica) && blank($interpretation->impresion))) {
            $section->addText($format['label_hallazgos'], $label, ['spaceAfter' => 20]);
        }
        $body = ReportImages::resolve($body, \App\Domain\Informes\ReportGroups::studyIdsForInterpretation($interpretation), [ReportImages::class, 'dataUri']);
        Html::addHtml($section, $this->xhtml($body));

        if (filled($interpretation->impresion)) {
            $section->addText($format['label_impresion'], $label, ['spaceBefore' => 120, 'spaceAfter' => 20]);
            $this->plain($section, (string) $interpretation->impresion);
        }
        $dx = is_array($interpretation->diagnoses) ? $interpretation->diagnoses : [];
        if ($dx) {
            $section->addText('Diagnósticos y clasificación', $label, ['spaceBefore' => 120, 'spaceAfter' => 20]);
            foreach ($dx as $d) {
                $prefix = in_array($d['type'] ?? '', ['BIRADS', 'ACR'], true) ? ($d['type'] === 'BIRADS' ? 'BI-RADS ' : 'ACR ') : '';
                $run = $section->addTextRun(['spaceAfter' => 0]);
                $run->addText($prefix.($d['code'] ?? ''), ['bold' => true, 'size' => 9.5]);
                $run->addText(': '.($d['description'] ?? '').(! empty($d['is_primary']) ? ' (principal)' : ''), ['size' => 9.5]);
            }
        }

        if ($docs = InterpretationPdfService::linkedDocumentLines($study)) {
            $section->addText('Documentos asociados al informe', $label, ['spaceBefore' => 120, 'spaceAfter' => 20]);
            foreach ($docs as $line) {
                $section->addText($line, ['size' => 9.5], ['spaceAfter' => 0]);
            }
        }
        if ($format['show_authorship']) {
            $this->authorship($section, $study, $interpretation, $isApproved);
        }
        $this->signature($section, $interpretation, $isApproved);
        if ($format['closing_note'] !== '') {
            $section->addText($format['closing_note'], ['size' => 8, 'italic' => true, 'color' => '64748b'], ['spaceBefore' => 160]);
        }
    }

    private function authorship(Section $section, Study $study, Interpretation $i, bool $isApproved): void
    {
        $fmt = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y H:i') : '—';
        $signatures = SigningProfile::state($i);
        $rows = [
            ['Reportado por', $i->user?->name ?? '—', 'Fecha del reporte', $fmt($i->created_at)],
            ['Verificado por', $i->reviewer?->name ?? '—', 'Estatus del reporte', $isApproved ? 'Aprobado' : ((int) $i->status === 9 ? 'En revisión' : 'Borrador')],
        ];
        if ($signatures['required'] >= 2 && $signatures['elaboracion']) {
            $rows[] = ['Elaboró (firma)', $signatures['elaboracion']['user'], 'Fecha', $fmt($signatures['elaboracion']['at'])];
        }
        if ($signatures['required'] >= 3 && $signatures['revision']) {
            $rows[] = ['Revisó (firma)', $signatures['revision']['user'], 'Fecha', $fmt($signatures['revision']['at'])];
        }
        $rows[] = ['Aprobado por', $i->approver?->name ?? '—', 'Fecha de aprobación', $fmt($i->approved_at)];
        $rows[] = ['Realizó el estudio', $study->technician?->name ?? '—', 'Equipo', $study->equipment?->name ?? '—'];

        $table = $section->addTable(['borderSize' => 4, 'borderColor' => 'e2e8f0', 'cellMargin' => 60, 'width' => 100 * 50, 'unit' => 'pct']);
        foreach ($rows as [$k1, $v1, $k2, $v2]) {
            $table->addRow();
            foreach ([[$k1, $v1], [$k2, $v2]] as [$k, $v]) {
                $cell = $table->addCell(self::CONTENT_TWIPS / 2);
                $cell->addText($k, ['size' => 7, 'color' => '64748b', 'allCaps' => true], ['spaceAfter' => 0]);
                $cell->addText((string) $v, ['size' => 8.5], ['spaceAfter' => 0]);
            }
        }
    }

    private function signature(Section $section, Interpretation $i, bool $isApproved): void
    {
        $signer = $i->approver ?? $i->user;
        $center = ['alignment' => 'center', 'spaceAfter' => 0];
        $section->addTextBreak(1);
        $path = $isApproved ? UserSignature::absolutePath($signer) : null;
        if ($path && is_file($path)) {
            $section->addImage($path, ['height' => 56, 'alignment' => 'center']);
        } else {
            $section->addTextBreak(2);
        }
        $section->addText('______________________________', ['color' => '374151'], $center);
        $section->addText($signer?->name ?? 'Médico interpretante', ['bold' => true, 'size' => 10.5], $center);
        foreach (array_filter([
            $signer?->specialty,
            $signer?->professional_id ? 'Cédula profesional: '.$signer->professional_id : null,
            $signer?->specialty_professional_id ? 'Cédula de especialidad: '.$signer->specialty_professional_id : null,
        ]) as $line) {
            $section->addText($line, ['size' => 8.5, 'color' => '4b5563'], $center);
        }
        $seal = DocumentSeal::where('sealable_type', Interpretation::class)->where('sealable_id', $i->id)->latest('id')->value('seal_hash');
        if ($seal) {
            $section->addText('Folio de integridad: '.strtoupper(substr($seal, 0, 16)), ['size' => 6.5, 'color' => '6b7280'], $center);
        }
        if ($isApproved && $i->approved_at) {
            $section->addText('Aprobado el '.$i->approved_at->format('d/m/Y H:i'), ['size' => 8.5, 'color' => '4b5563'], $center);
        }
    }

    /** Texto llano con sus saltos de línea. */
    private function plain(Section $section, string $text): void
    {
        foreach (preg_split('/\R/u', trim($text)) as $line) {
            $section->addText($line, [], ['spaceAfter' => 0, 'alignment' => 'both']);
        }
        $section->addTextBreak(1, ['size' => 4]);
    }

    /**
     * PHPWord lee el HTML como XML: las etiquetas vacías se cierran y las imágenes llevan su tamaño
     * acotado al ancho de la hoja. El HTML ya viene saneado (solo etiquetas y atributos permitidos).
     */
    private function xhtml(string $html): string
    {
        $html = preg_replace('#<(br|hr)>#i', '<$1/>', $html);

        return preg_replace_callback('#<img([^>]*?)\s*/?>#i', function ($m) {
            $attrs = $m[1];
            if (preg_match('#src="data:image/[a-z]+;base64,([A-Za-z0-9+/=]+)"#', $attrs, $d)) {
                $size = @getimagesizefromstring(base64_decode($d[1]));
                if ($size) {
                    $scale = min(1, self::IMAGE_MAX_PX / max(1, $size[0]), 360 / max(1, $size[1]));
                    $attrs .= sprintf(' width="%d" height="%d"', (int) ($size[0] * $scale), (int) ($size[1] * $scale));
                }
            }

            return '<img'.$attrs.'/>';
        }, $html);
    }
}
