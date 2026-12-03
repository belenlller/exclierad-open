<?php

namespace App\Domain\Matriz2;

use App\Models\BiopsySpecimen;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\ResultToken;

/**
 * Lectura de códigos de barras y QR (matriz 2, renglones 41 y 58): convierte lo que entrega el lector (tipo
 * teclado o la cámara del navegador) en una búsqueda de la lista de trabajo. Reconoce lo que el sistema ya
 * imprime y la credencial del asegurado:
 *
 *  - etiqueta de admisión: «EST-<folio>» (código de barras Code 128);
 *  - tarjeta de cliente frecuente: el número de expediente a seis dígitos;
 *  - QR del PDF de resultados: la URL del portal con su token (se busca por su huella; no se gasta);
 *  - etiqueta de la muestra de biopsia: su código;
 *  - credencial del asegurado: número de afiliación o CURP del titular (PatientCoverage) o CURP del paciente.
 * Nunca abre el estudio por sí mismo: solo dice a qué estudio o paciente corresponde el código.
 */
final class ScanResolver
{
    /** @return array{kind: string, query: ?string, label: string} */
    public function resolve(string $raw): array
    {
        $code = trim($raw);
        if ($code === '') {
            return $this->none();
        }

        // Folio de estudio o números de expediente (etiqueta, tarjeta, captura a mano).
        if (preg_match('/^(?:EST|E)-?(\d{1,10})$/i', $code, $m)) {
            return ['kind' => 'study', 'query' => 'EST-'.(int) $m[1], 'label' => 'Estudio #'.(int) $m[1]];
        }
        if (preg_match('/^(?:EXP-?|#)?(\d{1,10})$/i', $code, $m)) {
            return ['kind' => 'patient', 'query' => 'EXP-'.(int) $m[1], 'label' => 'Expediente '.(int) $m[1]];
        }

        // QR del PDF de resultados: …/resultados/ver/<token>.
        if (preg_match('~/resultados/ver/([A-Za-z0-9]{20,80})~', $code, $m) && ($token = ResultToken::findByPlainToken($m[1]))) {
            return ['kind' => 'study', 'query' => 'EST-'.$token->study_id, 'label' => 'Resultado del estudio #'.$token->study_id];
        }

        // Muestra de biopsia.
        if (($specimen = BiopsySpecimen::where('code', $code)->with('procedure:id,study_id')->first()) && $specimen->procedure?->study_id) {
            return ['kind' => 'study', 'query' => 'EST-'.$specimen->procedure->study_id, 'label' => 'Muestra '.$specimen->code];
        }

        // Credencial del asegurado: número de afiliación o CURP del titular.
        $coverages = PatientCoverage::where('member_number', $code)->orWhere('holder_curp', mb_strtoupper($code))->get(['patient_id']);
        if ($coverages->isNotEmpty()) {
            $ids = $coverages->pluck('patient_id')->map(fn ($id) => Patient::currentIdFor((int) $id))->unique()->values();

            return ['kind' => 'patient', 'query' => $ids->map(fn ($id) => 'EXP-'.$id)->implode(' '), 'label' => 'Credencial '.$code];
        }

        // CURP del paciente (credenciales que la traen en su código).
        if (preg_match('/[A-Z][AEIOUX][A-Z]{2}\d{6}[HM][A-Z]{5}[A-Z0-9]\d/', mb_strtoupper($code), $m)
            && ($patient = Patient::where('curp', $m[0])->first())) {
            return ['kind' => 'patient', 'query' => 'EXP-'.Patient::currentIdFor($patient->id), 'label' => 'CURP '.$m[0]];
        }

        return $this->none();
    }

    /** @return array{kind: string, query: null, label: string} */
    private function none(): array
    {
        return ['kind' => 'none', 'query' => null, 'label' => 'El código no corresponde a ningún paciente, estudio ni credencial registrada.'];
    }
}
