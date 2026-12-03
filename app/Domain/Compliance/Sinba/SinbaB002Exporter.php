<?php

namespace App\Domain\Compliance\Sinba;

use App\Models\Study;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Motor de exportación GIIS-B002-05-09 (Egresos Hospitalarios) — capa de FORMATO.
 *
 * Primer corte de código de la meta M-005 (sobre la nota de diseño interna). Cubre lo que NO
 * depende de las 3 decisiones estructurales pendientes del responsable del producto (tabla `hospital_admissions`,
 * catálogos CIE-10/CIE-9MC, datos sensibles LFPDPPP):
 *
 *   - Serialización pipe-delimited con el contrato de 82 columnas exactas (`SinbaB002Layout`).
 *   - Transforms puros del diccionario: filtro de "Palabras Inválidas para SEUL", fecha dd/mm/aaaa,
 *     escape de separador, y derivaciones desde una CURP ya almacenada (entidad y sexo).
 *   - Mapeo de las columnas EXISTE de hoy desde un `Study` (unidad de reporte provisional).
 *
 * Honestidad de cumplimiento: las columnas FALTA/PARCIAL se emiten VACÍAS (nunca dato inventado) hasta
 * que exista el esquema/catálogo. Las N-A (no aplican al servicio del sistema) SÍ se emiten, con su valor
 * no-aplica del diccionario (ver `NA_DEFAULTS`), porque el sector público exige el 100% de variables.
 * El estado de cada columna es consultable en `SinbaB002Layout`. Cuando se decida el esquema, el
 * cableado de las FALTA/PARCIAL se agrega aquí sin tocar el contrato.
 */
class SinbaB002Exporter
{
    /**
     * Placeholders de nombre anónimo: un NOMBRE/APELLIDO igual a cualquiera de estos se emite vacío
     * (SEUL rechaza nombres-basura como dato real). OJO — esto NO es el catálogo oficial "Palabras
     * inválidas para SEUL": ese catálogo aplica a campos de *especifique* (ver `SinbaSeulInvalidWords`
     * y `sanitizeEspecifique`), no a nombres. Esta es una heurística propia del sistema sobre nombres.
     * Ampliable sin cambiar la lógica.
     */
    private const ANONYMIZED_NAME_PLACEHOLDERS = [
        'SIN NOMBRE', 'SINNOMBRE', 'DESCONOCIDO', 'DESCONOCIDA', 'NO ESPECIFICADO',
        'NOESPECIFICADO', 'SE IGNORA', 'SEIGNORA', 'NINGUNO', 'NINGUNA', 'N/A', 'NA',
        'XXX', 'XX', 'SN', 'S/N', 'NO TIENE', 'PACIENTE', 'ANONIMO', 'ANÓNIMO',
    ];

    /**
     * Valores NO-APLICA fijos de las columnas que el servicio del sistema (quirúrgico ambulatorio, sin UCI
     * ni atención obstétrica) no genera nunca. La regla del 100% de variables para sector público
     * (MARCO_NORMATIVO §Anillo 7 / CHECKLIST_SIRES §E.5) exige EMITIRLAS con su valor no-aplica, NO
     * dejarlas vacías: una columna N-A vacía es un hueco de formato, no honestidad.
     *
     * Cada sentinela es la regla "en caso contrario, se debe registrar el valor X" del DICCIONARIO
     * OFICIAL (`GIIS-B002-05-09.pdf`), no una inferencia de la muestra. En el alcance del sistema (sin UCI ni
     * atención obstétrica) el antecedente de cada regla nunca se cumple → siempre aplica el "en caso
     * contrario". La muestra DFSSA (`EGR-DFSSA-2605.txt:3-5`) coincide y sirve de corroboración:
     *
     *   - Terapia intensiva/intermedia (días/horas, vars 38-41): la regla exige el tiempo de estancia
     *     solo si claveServicioIngreso/Adicional ∈ {602-605, 701, 703, 606}; "en caso contrario, 0"
     *     (diccionario ID 38-41). El sistema no tiene esos servicios → 0.
     *   - Bloque obstétrico (vars 65-74): "RESOLUCIÓN DEL EMBARAZO"/"INFORMACIÓN DEL PRODUCTO" solo aplica
     *     con código CIE de embarazo/parto (O00-O08, O10-O26, O29-O84, O85-O92, O98-O99); "en caso
     *     contrario" el diccionario fija el sentinela por variable: EXTRACCIONEXPULSION=-1 (ID 73),
     *     EDADGESTACIONAL=88/"NO APLICA" (ID 74), TIPOATENCIONOBSTETRICA=-1 (ID 75), TIPOPARTO=-1 (ID 76),
     *     TIPOPROCABORTO=-1 (ID 77), PRODUCTOEMBARAZO=-1 (ID 78), TOTALPRODUCTOS=0 (ID 79),
     *     PLANIFICACIONFAMILIAR=-1 (ID 80), OTROMETODO=vacío (ID 81), PRODUCTOS=vacío/"||" (sección
     *     INFORMACIÓN DEL PRODUCTO, "en caso de que no aplique, se debe dejar el campo vacío").
     *
     * Son BASE de cada fila: `mapStudy` las siembra primero y cualquier dato real las sobreescribe.
     * OJO PLANIFICACIONFAMILIAR: si se habilita OTB/vasectomía en el módulo quirúrgico (el catálogo
     * incluye 10-OTB), dejará de ser -1 y el mapeo real la sobreescribirá — ver matriz var 72.
     */
    private const NA_DEFAULTS = [
        'TERAPIAINTENSIVADIAS' => '0',
        'TERAPIAINTENSIVAHORAS' => '0',
        'TERAPIAINTERMEDIADIAS' => '0',
        'TERAPIAINTERMEDIAHORAS' => '0',
        'EXTRACCIONEXPULSION' => '-1',
        'EDADGESTACIONAL' => '88',
        'TIPOATENCIONOBSTETRICA' => '-1',
        'TIPOPARTO' => '-1',
        'TIPOPROCABORTO' => '-1',
        'PRODUCTOEMBARAZO' => '-1',
        'TOTALPRODUCTOS' => '0',
        'PLANIFICACIONFAMILIAR' => '-1',
        'OTROMETODO' => '',
        'PRODUCTOS' => '',
    ];

    /**
     * Valores DERIVADOS fijos: columnas cuyo valor se calcula del propio servicio del sistema sin captura
     * nueva NI decisión de esquema, y con respaldo EXPLÍCITO del diccionario (no un sentinela no-aplica).
     *
     *   - NUMEROSERVICIOSADICIONAL (var 35): el diccionario fija valores 0/1/2 y "en caso contrario, 0".
     *     el sistema no tiene módulo de servicios adicionales (var 36 CLAVESERVICIOADICIONAL en estado FALTA)
     *     → el conteo honesto es 0. La muestra oficial DFSSA lo confirma (EGR-DFSSA-2605.txt fila 5 = 0).
     *   - PAISORIGEN (var 8): "País de nacimiento del PACIENTE". El diccionario (ID 8) manda registrar el
     *     CATALOG_KEY del catálogo PAIS y fija el fallback "si no está descrito en la Hoja de Hospitalización
     *     o se desconoce el dato, se debe registrar 248 – NO ESPECIFICADO". Base = `248` (unknown honesto);
     *     `mapStudy` la sube a `142` (MÉXICO) cuando la CURP del paciente trae un estado mexicano en las
     *     posiciones 12-13 (mismo respaldo RENAPO que ENTIDADNACIMIENTO). Ver `curpCountry`.
     *
     * OJO — a diferencia de las N-A (que sí APLICAN pero el sistema nunca las genera), estas son datos reales
     * del caso cuyo valor hoy es constante por el alcance del sistema. Si el sistema capturara servicios
     * adicionales, el mapeo real sobreescribiría este 0. Son BASE de la fila, bajo las N-A.
     */
    private const DERIVED_DEFAULTS = [
        'NUMEROSERVICIOSADICIONAL' => '0',
        'PAISORIGEN' => '248', // 248 – NO ESPECIFICADO (dict ID 8); `mapStudy` → 142 con CURP mexicana.
    ];

    /**
     * Códigos de entidad de nacimiento de la CURP (RENAPO) que corresponden a un estado de MÉXICO. Los 32
     * estados + `NE` (Nacido en el Extranjero) son los valores posibles de las posiciones 12-13; un código
     * de esta lista implica nacimiento en territorio nacional → PAISORIGEN = 142 (MÉXICO). `NE` y cualquier
     * otra cosa caen en el fallback 248 – NO ESPECIFICADO (no se puede afirmar el país específico). Ver
     * `curpCountry`.
     */
    private const CURP_MEXICAN_STATES = [
        'AS', 'BC', 'BS', 'CC', 'CL', 'CM', 'CS', 'CH', 'DF', 'DG', 'GT', 'GR', 'HG', 'JC', 'MC', 'MN',
        'MS', 'NT', 'NL', 'OC', 'PL', 'QT', 'QR', 'SP', 'SL', 'SR', 'TC', 'TS', 'TL', 'VZ', 'YN', 'ZS',
    ];

    /** Emite el header del TXT (los 82 nombres de columna en orden), separados por pipe. */
    public function header(): string
    {
        return implode('|', SinbaB002Layout::names());
    }

    /**
     * Valores no-aplica fijos de las columnas N-A del servicio del sistema (ver `NA_DEFAULTS`). Se emiten
     * en TODA fila para cumplir la regla del 100% de variables (sector público); un dato real los
     * sobreescribe. Copia defensiva para que el llamador no mute la constante.
     */
    public function naDefaults(): array
    {
        return self::NA_DEFAULTS;
    }

    /**
     * Valores derivados fijos del alcance del sistema (ver `DERIVED_DEFAULTS`), con respaldo del diccionario.
     * Se emiten en toda fila; un dato real los sobreescribe. Copia defensiva contra mutación del llamador.
     */
    public function derivedDefaults(): array
    {
        return self::DERIVED_DEFAULTS;
    }

    /**
     * Serializa una fila. `$values` es un mapa nombre-de-columna => valor; las columnas ausentes se
     * emiten vacías. Devuelve exactamente 82 campos pipe-delimited en el orden del layout.
     *
     * @throws InvalidArgumentException si `$values` trae una clave que no es columna del layout
     *                                  (evita que un typo se pierda en silencio).
     */
    public function serializeRow(array $values): string
    {
        $coverage = SinbaB002Layout::coverage();
        foreach (array_keys($values) as $key) {
            if (! array_key_exists($key, $coverage)) {
                throw new InvalidArgumentException("Columna B002 desconocida: {$key}");
            }
        }

        $fields = [];
        foreach (SinbaB002Layout::names() as $name) {
            $fields[] = $this->escape($values[$name] ?? '');
        }

        return implode('|', $fields);
    }

    /**
     * Mapea un `Study` (con su paciente y diagnósticos cargados) a las columnas que el sistema puede llenar
     * hoy con dato REAL. El resto queda vacío por diseño (ver bloqueos en la matriz).
     */
    public function mapStudy(Study $study): array
    {
        $patient = $study->patient;

        // Base: sentinelas no-aplica + derivados fijos del alcance del sistema. El dato real los sobreescribe.
        $values = array_merge($this->naDefaults(), $this->derivedDefaults());

        if ($patient) {
            $curp = $patient->curp ? mb_strtoupper(trim($patient->curp)) : null;

            $values['CURPPACIENTE'] = $curp ?? '';
            $values['NOMBRE'] = $this->sanitizeName($patient->first_name);
            $values['PRIMERAPELLIDO'] = $this->sanitizeName($patient->paternal_last_name);
            $values['SEGUNDOAPELLIDO'] = $this->sanitizeName($patient->maternal_last_name);
            $values['FECHANACIMIENTO'] = $this->formatDate($patient->birth_date);

            // Derivaciones desde una CURP estructuralmente válida (17+ chars). Sin CURP: vacío.
            if ($curp && mb_strlen($curp) >= 13) {
                $values['SEXOCURP'] = $this->curpSex($curp);
                $values['ENTIDADNACIMIENTO'] = $this->curpStateLetters($curp);
                // PAISORIGEN (var 8, del paciente): sube el default 248 a 142 solo si la CURP confirma un
                // estado mexicano; NE/inválida conservan el 248 – NO ESPECIFICADO del diccionario.
                $values['PAISORIGEN'] = $this->curpCountry($curp);
            }
        }

        // Afección principal: descripción CIE vigente marcada is_primary (EXISTE).
        $primary = $study->relationLoaded('diagnoses')
            ? $study->diagnoses->firstWhere('is_primary', true)
            : $study->diagnoses()->where('is_primary', true)->first();
        if ($primary) {
            $values['DESCRIPCIONAFECCIONPRINCIPAL'] = $this->sanitizeText($primary->cie_title);
        }

        // Cédula del médico responsable (EXISTE): el radiólogo que firma el estudio.
        $responsible = $study->radiologist; // BelongsTo User (radiologist_id)
        if ($responsible && ! empty($responsible->professional_id)) {
            $values['CEDULARESPONSABLE'] = $this->sanitizeText($responsible->professional_id);
        }

        return $values;
    }

    /** Nombre/apellido limpio: vacío si es un placeholder de nombre anónimo (heurística del sistema). */
    public function sanitizeName(?string $value): string
    {
        $clean = $this->sanitizeText($value);
        if ($clean === '') {
            return '';
        }

        $normalized = preg_replace('/\s+/', ' ', mb_strtoupper($clean));
        $compact = str_replace(' ', '', $normalized);
        foreach (self::ANONYMIZED_NAME_PLACEHOLDERS as $bad) {
            if ($normalized === $bad || $compact === str_replace(' ', '', $bad)) {
                return '';
            }
        }

        return $clean;
    }

    /**
     * Aplica el catálogo OFICIAL de "Palabras inválidas para SEUL" a un campo de *especifique*.
     * Si el valor repite una opción ya catalogada (p. ej. `ESPECIFIQUEPROCEDENCIA` = "CONSULTA
     * EXTERNA"), SEUL lo invalida → se emite vacío. Para columnas que no son de especifique,
     * devuelve el texto saneado sin filtrar.
     *
     * Hoy las columnas de especifique de B002 (`ESPECIFIQUEPROCEDENCIA`, `OTROMETODO`) están en estado
     * FALTA/N-A (no se cablean hasta que se decida el esquema), así que `mapStudy` aún no lo
     * invoca; queda listo y probado para ese corte. Ver `SinbaSeulInvalidWords`.
     */
    public function sanitizeEspecifique(string $column, ?string $value): string
    {
        $clean = $this->sanitizeText($value);
        if ($clean === '') {
            return '';
        }

        $field = SinbaSeulInvalidWords::fieldForColumn($column);
        if ($field !== null && SinbaSeulInvalidWords::isInvalid($field, $clean)) {
            return '';
        }

        return $clean;
    }

    /** Fecha en el formato del diccionario: dd/mm/aaaa. Nula/ inválida => vacío. */
    public function formatDate(CarbonInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }
        if ($date instanceof CarbonInterface) {
            return $date->format('d/m/Y');
        }

        $ts = strtotime($date);

        return $ts === false ? '' : date('d/m/Y', $ts);
    }

    /** Sexo para B002 desde la posición 11 de la CURP: 'H'->1 (hombre), 'M'->2 (mujer). */
    public function curpSex(string $curp): string
    {
        return match (mb_substr(mb_strtoupper($curp), 10, 1)) {
            'H' => '1',
            'M' => '2',
            default => '',
        };
    }

    /** Clave de 2 letras de la entidad de nacimiento (posiciones 12-13 de la CURP). */
    public function curpStateLetters(string $curp): string
    {
        $letters = mb_substr(mb_strtoupper($curp), 11, 2);

        return preg_match('/^[A-Z]{2}$/', $letters) ? $letters : '';
    }

    /**
     * País de nacimiento del paciente (var 8) derivado de la CURP: '142' (MÉXICO) si las posiciones 12-13
     * son un estado mexicano; '248' (NO ESPECIFICADO) para 'NE' (nacido en el extranjero) o cualquier otro
     * valor —incluida una CURP inválida—, que es el fallback explícito del diccionario cuando el dato no
     * está descrito o se desconoce. Nunca afirma un país extranjero concreto (la CURP no lo codifica).
     */
    public function curpCountry(string $curp): string
    {
        $letters = mb_substr(mb_strtoupper($curp), 11, 2);

        return in_array($letters, self::CURP_MEXICAN_STATES, true) ? '142' : '248';
    }

    /** Limpia texto de saltos de línea/tabs/pipes que romperían el layout. */
    private function sanitizeText(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        return trim(preg_replace('/[\r\n\t]+/', ' ', $value));
    }

    /** Escapa el separador dentro de un valor (defensa: ya se limpian pipes en sanitizeText). */
    private function escape(string $value): string
    {
        return str_replace('|', ' ', $value);
    }
}
