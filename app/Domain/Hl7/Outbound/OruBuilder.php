<?php

namespace App\Domain\Hl7\Outbound;

use App\Domain\Hl7\MessageBuilder;
use App\Enums\StudyStatus;
use App\Models\Hl7Endpoint;
use App\Models\Hl7Order;
use App\Models\Interpretation;
use App\Models\Study;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * ORU^R01 con el informe aprobado de un estudio. Un grupo ORC/OBR por servicio con informe y, debajo,
 * OBX de texto: hallazgos (LOINC 18782-3) renglón por renglón e impresión diagnóstica (LOINC 19005-8);
 * si el estudio tiene imágenes, un OBX con su Study Instance UID (DCM 113014). OBR-25 / OBX-11 van en F
 * (final) o C (corregido, cuando la versión vigente no es la primera).
 */
final class OruBuilder
{
    public const LOINC_FINDINGS = ['18782-3', 'Hallazgos', 'LN'];

    public const LOINC_IMPRESSION = ['19005-8', 'Impresión diagnóstica', 'LN'];

    public const DCM_STUDY_UID = ['113014', 'Study Instance UID', 'DCM'];

    /**
     * Informes vigentes aprobados del estudio (oficiales, no prácticas).
     *
     * @return Collection<int, Interpretation>
     */
    public static function approvedReports(Study $study): Collection
    {
        return Interpretation::with('studyType')
            ->where('study_id', $study->id)
            ->where('kind', '!=', 'practica')
            ->where('is_current', true)
            ->where('status', StudyStatus::APROBADO->value)
            ->orderBy('study_type_id')
            ->get();
    }

    public function build(Study $study, Hl7Endpoint $to, string $controlId): string
    {
        $study->loadMissing(['patient', 'doctor', 'studyTypes']);
        $reports = self::approvedReports($study);
        $order = Hl7Order::with('endpoint', 'study')->where('study_id', $study->id)->first();
        $multi = $reports->count() > 1;

        $b = new MessageBuilder;
        $b->segment('MSH', Segments::msh($to, ['ORU', 'R01', 'ORU_R01'], $controlId));
        $b->segment('PID', Segments::pid($study->patient));
        $b->segment('PV1', Segments::pv1());

        $doctor = Segments::person($study->doctor?->professional_id, $study->doctor?->name);
        foreach ($reports->values() as $n => $report) {
            $type = $report->studyType;
            $approver = $report->approved_by ? User::find($report->approved_by) : null;
            $status = (int) $report->version > 1 ? 'C' : 'F';
            $approvedAt = $report->approved_at?->format('YmdHis');
            $filler = Segments::filler($study, $type, $multi);

            $b->segment('ORC', [
                1 => 'RE',
                2 => Segments::placer($order),
                3 => $filler,
                5 => 'CM',
                9 => $approvedAt,
                12 => $doctor,
            ]);
            $b->segment('OBR', [
                1 => (string) ($n + 1),
                2 => Segments::placer($order),
                3 => $filler,
                4 => Segments::service($type, $order, $to),
                7 => $study->study_date?->format('YmdHis'),
                16 => $doctor,
                22 => $approvedAt,
                24 => 'RAD',
                25 => $status,
                // OBR-32 (NDL): el componente 1 es la persona, en subcomponentes cédula & nombre.
                32 => $approver ? [[(string) $approver->professional_id, (string) $approver->name]] : null,
            ]);

            $set = 0;
            foreach ($this->lines((string) $report->text_plain) as $line) {
                $b->segment('OBX', $this->obx(++$set, 'TX', self::LOINC_FINDINGS, '1', $line, $status, $approvedAt, $approver));
            }
            foreach ($this->lines((string) $report->impresion) as $line) {
                $b->segment('OBX', $this->obx(++$set, 'TX', self::LOINC_IMPRESSION, '2', $line, $status, $approvedAt, $approver));
            }
            if ($study->pacs_study_uid) {
                $b->segment('OBX', $this->obx(++$set, 'ST', self::DCM_STUDY_UID, '3', (string) $study->pacs_study_uid, $status, $approvedAt, $approver));
            }
        }

        return $b->build();
    }

    /** @return array<int, mixed> */
    private function obx(int $set, string $vt, array $code, string $sub, string $value, string $status, ?string $at, ?User $by): array
    {
        return [
            1 => (string) $set,
            2 => $vt,
            3 => $code,
            4 => $sub,
            5 => $value,
            11 => $status,
            14 => $at,
            16 => $by ? Segments::person((string) $by->professional_id, (string) $by->name) : null,
        ];
    }

    /**
     * Texto → renglones sin vacíos: un OBX con OBX-5 vacío y estado F lo rechazan algunos receptores.
     *
     * @return list<string>
     */
    private function lines(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];

        return array_values(array_filter(array_map('rtrim', $lines), fn (string $l) => trim($l) !== ''));
    }
}
