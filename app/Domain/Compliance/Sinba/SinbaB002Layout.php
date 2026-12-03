<?php

namespace App\Domain\Compliance\Sinba;

/**
 * Layout canónico del archivo GIIS-B002-05-09 (Egresos Hospitalarios, SINBA/DGIS).
 *
 * Fuente de verdad de la ESTRUCTURA del TXT pipe-delimited: las 82 variables en el orden
 * exacto del diccionario oficial (GIIS-B002-05-09 de la DGIS, verificado
 * `awk -F'|' NF == 82`). El mapeo variable→dato del sistema vive en la nota de diseño interna;
 * aquí solo se codifica el CONTRATO estructural (nombres, orden, estado de cobertura) que el
 * exportador respeta. No introduce esquema nuevo ni fabrica cumplimiento.
 *
 * ⚠️ Posición 53: el diccionario la define como `causaExterna` (Texto 250). El archivo de muestra
 * del emisor DFSSA traía `PRIMERAPELLIDO` duplicado por error del emisor; aquí se usa el nombre
 * del diccionario (ver nota en la matriz).
 *
 * ⚠️ MUJERFERTIL (var 47) se reclasificó DERIVABLE → FALTA tras leer el diccionario oficial
 * (`GIIS-B002-05-09.pdf` ID 47): su catálogo es CLÍNICO (1–EMBARAZO, 2–PUERPERIO, 3–NO ESTABA
 * EMBARAZADA NI EN PUERPERIO, -1–no aplica), NO un sí/no derivable de sexo+edad. Emitir "3" para toda
 * mujer en edad fértil AFIRMARÍA un hecho clínico (que no estaba embarazada ni en puerperio) que el sistema
 * no captura → fabricaría cumplimiento. Queda bloqueada por captura clínica (ver matriz, corte auditoría
 * DERIVABLE). NUMEROSERVICIOSADICIONAL (var 35) sí es DERIVABLE honesto: el diccionario fija "en caso
 * contrario, 0" y el sistema no tiene módulo de servicios adicionales → 0 (ver `SinbaB002Exporter::DERIVED_DEFAULTS`).
 *
 * ⚠️ PAISORIGEN (var 8) se reclasificó FALTA → DERIVABLE tras leer el diccionario (`GIIS-B002-05-09.pdf`
 * ID 8): es el "País de nacimiento del PACIENTE" y sale de la misma CURP que ya deriva ENTIDADNACIMIENTO —
 * un código de estado mexicano en las posiciones 12-13 implica nacimiento en México (`142`); `NE` (nacido
 * en el extranjero) o CURP ausente/inválida caen en el fallback explícito del diccionario `248 – NO
 * ESPECIFICADO` ("si no está descrito o se desconoce el dato"). NO se confunde con PAISNACIMIENTO (var 77 /
 * ID 92 del PDF), que es el "País de nacimiento del PRESTADOR de servicio de salud" (bloque PROFESIONAL
 * RESPONSABLE) y sigue FALTA: el sistema no guarda la CURP ni el país del responsable (ver matriz, corte PAISORIGEN).
 *
 * ⚠️ Las 15 columnas PARCIAL se auditaron contra el diccionario (`GIIS-B002-05-09.pdf`) el 2026-07-23 (ver
 * matriz, corte PARCIAL): TODAS siguen PARCIAL. El diccionario exige `CATALOG_KEY` numérico (SEXO ID 12,
 * DERECHOHABIENCIA 15, ESTADOCONYUGAL 17, ENTIDADRESIDENCIA 26, MUNICIPIORESIDENCIA 27), edición CIE-10
 * (CODIGOCIEAFECCIONPRINCIPAL 49, CODIGOCIECAUSAEXTERNA 56 — bloqueo 2), variable compuesta con CIE-9MC
 * (PROCEDIMIENTOS 59-65), conteo numérico estructurado (GESTAS/PARTOS/ABORTOS/CESAREAS 69-72), nombre en 3
 * campos (NOMBRERESPONSABLE 94) o el episodio de hospitalización (FECHAINGRESO 31 / FECHAEGRESO 32 —
 * bloqueo 1); el sistema solo tiene texto libre / campo único / proxies → se emiten VACÍAS, nunca dato inventado.
 * G/P/A/C (69-72) es PARCIAL, NO N-A: aplica a mujeres 9-59 del sistema, emitir "0" fabricaría nuliparidad.
 */
final class SinbaB002Layout
{
    /** Estados de cobertura (espejo de la matriz M-005). */
    public const EXISTE = 'EXISTE';       // dato real hoy en el sistema
    public const PARCIAL = 'PARCIAL';     // existe pero no exportable (texto libre vs catálogo)
    public const DERIVABLE = 'DERIVABLE'; // se calcula en el exportador desde datos existentes
    public const FALTA = 'FALTA';         // no hay dónde guardarlo (bloqueado por decisión de esquema)
    public const NO_APLICA = 'N-A';       // no aplica al servicio; se emite igual con valor no-aplica

    /**
     * Las 82 columnas en orden. Cada entrada: [nombre oficial, estado de cobertura].
     * El estado permite al exportador (y a las pruebas) saber qué columnas rellena con dato real
     * y cuáles emite vacías hasta que se decida el esquema (tabla `hospital_admissions`) y los
     * catálogos oficiales (CIE-10 / CIE-9MC). Ninguna columna FALTA se rellena con dato inventado.
     */
    public const COLUMNS = [
        ['CLUES', self::FALTA],
        ['FOLIO', self::DERIVABLE],
        ['CURPPACIENTE', self::EXISTE],
        ['NOMBRE', self::EXISTE],
        ['PRIMERAPELLIDO', self::EXISTE],
        ['SEGUNDOAPELLIDO', self::EXISTE],
        ['FECHANACIMIENTO', self::EXISTE],
        ['PAISORIGEN', self::DERIVABLE], // País de nacimiento del PACIENTE — de CURP (142 MX / 248 no esp.)
        ['ENTIDADNACIMIENTO', self::DERIVABLE],
        ['NACIOHOSPITAL', self::FALTA],
        ['SEXOCURP', self::DERIVABLE],
        ['SEXO', self::PARCIAL],
        ['PESO', self::FALTA],
        ['TALLA', self::FALTA],
        ['DERECHOHABIENCIA', self::PARCIAL],
        ['GRATUIDAD', self::DERIVABLE],
        ['ESTADOCONYUGAL', self::PARCIAL],
        ['SECONSIDERAINDIGENA', self::FALTA],
        ['HABLALENGUAINDIGENA', self::FALTA],
        ['CUALLENGUA', self::FALTA],
        ['SECONSIDERAAFROMEXICANO', self::FALTA],
        ['ESMIGRANTERETORNADO', self::FALTA],
        ['SEIDENTIFICALGBTI', self::FALTA],       // dato sensible LFPDPPP — ver bloqueo 3 de la matriz
        ['GENERO', self::FALTA],                  // dato sensible LFPDPPP — ver bloqueo 3 de la matriz
        ['PAISRESIDENCIA', self::FALTA],
        ['ENTIDADRESIDENCIA', self::PARCIAL],
        ['MUNICIPIORESIDENCIA', self::PARCIAL],
        ['LOCALIDADRESIDENCIA', self::FALTA],
        ['OTRALOCALIDAD', self::FALTA],
        ['CODIGOPOSTAL', self::FALTA],
        ['FECHAINGRESO', self::PARCIAL],
        ['FECHAEGRESO', self::PARCIAL],
        ['TIPOSERVICIOINGRESO', self::FALTA],
        ['CLAVESERVICIOINGRESO', self::FALTA],
        ['NUMEROSERVICIOSADICIONAL', self::DERIVABLE],
        ['CLAVESERVICIOADICIONAL', self::FALTA],
        ['CLAVESERVICIOEGRESO', self::FALTA],
        ['TERAPIAINTENSIVADIAS', self::NO_APLICA],
        ['TERAPIAINTENSIVAHORAS', self::NO_APLICA],
        ['TERAPIAINTERMEDIADIAS', self::NO_APLICA],
        ['TERAPIAINTERMEDIAHORAS', self::NO_APLICA],
        ['PROCEDENCIA', self::FALTA],
        ['ESPECIFIQUEPROCEDENCIA', self::FALTA],
        ['CLUESPROCEDENCIA', self::FALTA],
        ['MOTIVOEGRESO', self::FALTA],
        ['CLUESREFERIDO', self::FALTA],
        ['MUJERFERTIL', self::FALTA],             // clínico, NO derivable de sexo+edad — ver nota abajo
        ['DESCRIPCIONAFECCIONPRINCIPAL', self::EXISTE],
        ['CODIGOCIEAFECCIONPRINCIPAL', self::PARCIAL], // CIE-11 en el sistema vs CIE-10 en B002 — bloqueo 2
        ['COMORBILIDADES', self::DERIVABLE],
        ['TIPOATENCION', self::FALTA],
        ['AFECCIONPRINCIPALRESELECCIONADA', self::FALTA],
        ['causaExterna', self::FALTA],
        ['CODIGOCIECAUSAEXTERNA', self::PARCIAL],
        ['MORFOLOGIA', self::FALTA],
        ['INFECCIONINTRAHOSPITALARIA', self::FALTA],
        ['PROCEDIMIENTOS', self::PARCIAL],
        ['FOLIOLESION', self::FALTA],
        ['MINISTERIOPUBLICO', self::FALTA],
        ['FOLIOCERTIFICADODEFUNCION', self::FALTA],
        ['GESTAS', self::PARCIAL],
        ['PARTOS', self::PARCIAL],
        ['ABORTOS', self::PARCIAL],
        ['CESAREAS', self::PARCIAL],
        ['EXTRACCIONEXPULSION', self::NO_APLICA],
        ['EDADGESTACIONAL', self::NO_APLICA],
        ['TIPOATENCIONOBSTETRICA', self::NO_APLICA],
        ['TIPOPARTO', self::NO_APLICA],
        ['TIPOPROCABORTO', self::NO_APLICA],
        ['PRODUCTOEMBARAZO', self::NO_APLICA],
        ['TOTALPRODUCTOS', self::NO_APLICA],
        ['PLANIFICACIONFAMILIAR', self::NO_APLICA],
        ['OTROMETODO', self::NO_APLICA],
        ['PRODUCTOS', self::NO_APLICA],
        ['TIPOUNIDAD', self::DERIVABLE],
        ['TIPOSERVICIO', self::DERIVABLE],
        ['PAISNACIMIENTO', self::FALTA], // País de nacimiento del PRESTADOR (ID 92 PDF) — el sistema no lo guarda
        ['CURPRESPONSABLE', self::FALTA],
        ['NOMBRERESPONSABLE', self::PARCIAL],
        ['PRIMERAPELLIDORESPONSABLE', self::FALTA],
        ['SEGUNDOAPELLIDORESPONSABLE', self::FALTA],
        ['CEDULARESPONSABLE', self::EXISTE],
    ];

    /** Nombres de columna en orden (header del TXT). */
    public static function names(): array
    {
        return array_map(static fn (array $c) => $c[0], self::COLUMNS);
    }

    /** Total de columnas (contrato: siempre 82). */
    public static function count(): int
    {
        return count(self::COLUMNS);
    }

    /** Mapa nombre => estado de cobertura. */
    public static function coverage(): array
    {
        $out = [];
        foreach (self::COLUMNS as [$name, $status]) {
            $out[$name] = $status;
        }

        return $out;
    }

    /** Resumen por estado, p. ej. ['EXISTE' => 6, 'FALTA' => 40, ...]. */
    public static function coverageSummary(): array
    {
        $out = [];
        foreach (self::COLUMNS as [, $status]) {
            $out[$status] = ($out[$status] ?? 0) + 1;
        }

        return $out;
    }
}
