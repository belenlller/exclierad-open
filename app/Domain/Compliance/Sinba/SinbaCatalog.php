<?php

namespace App\Domain\Compliance\Sinba;

/**
 * Catálogos oficiales ENUMERADOS INLINE en el diccionario GIIS-B002-05-09
 * (GIIS-B002-05-09 de la DGIS), transcritos como DATO verificable.
 *
 * Qué ES y qué NO es esta clase:
 *  - ES la transcripción literal de las opciones que el propio diccionario B002 lista dentro de la
 *    columna VALIDACIÓN de la variable. Cubre dos bloques:
 *      · Identificación/demografía: SEXO ID 12, SEXOCURP ID 11, AFILIACION/DERECHOHABIENCIA ID 15, el
 *        binario SI/NO de vars 10/18/19/21/22, y —datos sensibles LFPDPPP— LGBTI ID 23 y GENERO ID 24.
 *      · Clínico/quirúrgico/obstétrico (Egresos, Anillo 7): tipoServicioIngreso ID 33, procedencia ID 42,
 *        motivoEgreso ID 45, mujerFertil ID 47, tipoAtencion ID 53, tipoAnestesia ID 62,
 *        quirofanoDentroFuera ID 63, tipoAtencionObstetrica ID 75, tipoParto ID 76, tipoProcAborto ID 77,
 *        productoEmbarazo ID 78, planificacionFamiliar ID 80.
 *    Son HECHOS del diccionario, no decisiones de negocio. Un test los cotejará contra el PDF.
 *  - NO es el mapeo de los datos del sistema (`patients.gender`, `payers`, …) hacia estos códigos. Ese
 *    mapeo/captura sí exige decisiones de producto (var 12/15/17 siguen PARCIAL en la matriz) y NO se
 *    cablea aquí: `SinbaB002Exporter::mapStudy` sigue SIN llenar esas columnas → salen VACÍAS. Esta
 *    clase es solo la referencia autoritativa contra la que ese mapeo futuro validará.
 *  - NO transcribe catálogos EXTERNOS del DGIS (ESTADO CONYUGAL, PAIS, ENTIDAD FEDERATIVA, CIE-10,
 *    CIE-9MC, LOCALIDAD, …): el PDF solo los referencia por `CATALOG_KEY` sin enumerar sus valores
 *    (ver tabla "Catálogos" del PDF, pág. 56). Inventar esos valores fabricaría cumplimiento; se dejan
 *    documentados abajo pero sin datos. Mismo criterio de honestidad que `SinbaSeulInvalidWords`
 *    (que excluyó a propósito las secciones fuera de B002).
 *
 * Distinción crítica que el diccionario hace y esta clase preserva:
 *  - SEXOCURP (var 11, ID 11): sexo ante RENAPO, DERIVADO de la posición 11 de la CURP (H/M/X).
 *    Catálogo {1–HOMBRE, 2–MUJER, 3–NO BINARIO}; CURP genérica → 0–NO ESPECIFICADO.
 *  - SEXO (var 12, ID 12): condición biológica/fisiológica de nacimiento. Catálogo DISTINTO
 *    {1–HOMBRE, 2–MUJER, 3–INTERSEXUAL}. No confundir "3": en SEXOCURP es NO BINARIO, en SEXO es
 *    INTERSEXUAL.
 *
 * No editar sin re-cotejar contra el PDF vigente (GIIS-B002-05-09, v5.9, 01-jun-2026).
 */
final class SinbaCatalog
{
    /**
     * SEXO (variable 12, ID 12 del diccionario) — "condición biológica y fisiológica de nacimiento".
     * Enumeración literal de la columna VALIDACIÓN. Clave = CATALOG_KEY numérico, valor = etiqueta oficial.
     */
    public const SEXO = [
        1 => 'HOMBRE',
        2 => 'MUJER',
        3 => 'INTERSEXUAL',
    ];

    /**
     * SEXOCURP (variable 11, ID 11) — "sexo del paciente registrado ante RENAPO", derivado de la
     * posición 11 de la CURP. Catálogo propio, distinto de SEXO. `0` es el fallback de CURP genérica.
     */
    public const SEXO_CURP = [
        0 => 'NO ESPECIFICADO', // CURP genérica "XXXX999999XXXXXX99"
        1 => 'HOMBRE',          // CURP posición 11 = "H"
        2 => 'MUJER',           // CURP posición 11 = "M"
        3 => 'NO BINARIO',      // CURP posición 11 = "X"
    ];

    /**
     * DERECHOHABIENCIA (variable 15, ID 15) — catálogo AFILIACION: "Institución del SNS en la cual se
     * encuentran afiliados los usuarios". Enumeración literal de la columna VALIDACIÓN del diccionario.
     * Fallbacks del propio diccionario: dato desconocido → 99; no descrito en la Hoja → 0.
     */
    public const DERECHOHABIENCIA = [
        0 => 'NO ESPECIFICADO',
        1 => 'NINGUNA',
        2 => 'IMSS',
        3 => 'ISSSTE',
        4 => 'PEMEX',
        5 => 'SEDENA',
        6 => 'SEMAR',
        8 => 'OTRA',
        11 => 'ISSFAM',
        14 => 'OPD IMSS BIENESTAR',
        99 => 'SE IGNORA',
    ];

    /**
     * ESTADO CONYUGAL (variable 17, ID 17) — catálogo EXTERNO del DGIS ("Estados Conyugales"): el PDF
     * NO enumera sus valores, solo pide el `CATALOG_KEY` correspondiente. Aquí se transcriben ÚNICAMENTE
     * los fallbacks que el diccionario sí declara inline; el cuerpo del catálogo queda pendiente de la
     * fuente oficial DGIS (no se inventa). Var 17 sigue PARCIAL en la matriz hasta cargar ese catálogo.
     */
    public const ESTADO_CONYUGAL_FALLBACKS = [
        0 => 'NO ESPECIFICADO',       // dato desconocido o no descrito en la Hoja de Hospitalización
        8 => 'NO APLICA',             // edad del paciente menor de 10 años
    ];

    /**
     * SI/NO — catálogo binario ENUMERADO INLINE {1–SI, 2–NO} que el diccionario repite en cada variable
     * de tipo "¿…?" (pregunta cerrada). Aparece LITERAL en: nacioHospital (var 10, PDF 1021-1022),
     * seConsideraIndigena (var 18, PDF 1167-1168), hablaLenguaIndigena (var 19, PDF 1173-1176),
     * seConsideraAfromexicano (var 21, PDF 1193-1194) y esMigranteRetornado (var 22, PDF 1218-1219).
     * NOTA: el `8 – NO APLICA` que algunas de esas variables agregan es un fallback CONDICIONAL (p. ej.
     * "si la edad < 1 año") declarado en su propia validación, NO un tercer valor del dominio SI/NO; por
     * eso no se incluye aquí. Esta constante es la referencia; NO cablea la emisión de ninguna variable.
     */
    public const SI_NO = [
        1 => 'SI',
        2 => 'NO',
    ];

    /**
     * ⚠️ LFPDPPP — DATO SENSIBLE. seIdentificaLGBTI (variable 23, ID 23; PDF 1226-1229) — catálogo
     * ENUMERADO INLINE {1–SI, 2–NO, 3–PREFIERE NO RESPONDER}. Fallback condicional del diccionario:
     * `8 – NO APLICA` si la edad < 10 años (no es valor del dominio, no se incluye).
     *
     * Esto es SOLO la transcripción literal de la referencia del diccionario. NO autoriza recolectar el
     * dato: var 23 sigue **FALTA/bloqueada** en la matriz hasta la decisión (c) del responsable del producto — aviso
     * LFPDPPP-2025 antes de captura (ver M-005). `SinbaB002Exporter::mapStudy` no la llena → sale VACÍA.
     */
    public const LGBTI = [
        1 => 'SI',
        2 => 'NO',
        3 => 'PREFIERE NO RESPONDER',
    ];

    /**
     * ⚠️ LFPDPPP — DATO SENSIBLE. genero (variable 24, ID 24; PDF 1236-1245) — "identidad de género o
     * atributos sociales de la persona". Catálogo ENUMERADO INLINE. Fallback condicional del diccionario:
     * `-1` si seIdentificaLGBTI ≠ "1 – SI" (no es valor del dominio, no se incluye).
     *
     * Igual que LGBTI: transcripción de referencia, NO autorización de captura. Var 24 sigue
     * **FALTA/bloqueada** en la matriz hasta la decisión (c) del responsable del producto. No se cablea la emisión.
     */
    public const GENERO = [
        1 => 'MUJER TRANS',
        2 => 'HOMBRE TRANS',
        3 => 'PERSONA NO BINARIA',
        4 => 'LESBIANA',
        5 => 'GAY',
        6 => 'BISEXUAL',
    ];

    // ---------------------------------------------------------------------------------------------
    // BLOQUE CLÍNICO / QUIRÚRGICO / OBSTÉTRICO (Egresos hospitalarios — Anillo 7, molde SANUS).
    // Catálogos ENUMERADOS INLINE en la columna VALIDACIÓN de las variables del episodio de egreso.
    // Mismo criterio de honestidad que arriba: se transcribe SOLO el dominio de la variable, NUNCA los
    // fallbacks condicionales (`-1`, `99 – SE IGNORA`, `8 – NO APLICA`) que son reglas de validación.
    // NINGUNO se cablea a la emisión (`mapStudy` no los llena → columnas VACÍAS); son referencia
    // autoritativa. Las variables 33/42/45/47/53/62/63/75/76/77/78/80 siguen bloqueadas por la entidad
    // episodio `hospital_admissions` (decisión (a) del responsable del producto, M-005). No reclasifican la matriz.
    // ---------------------------------------------------------------------------------------------

    /** tipoServicioIngreso (variable 33; PDF 1467-1468) — clave del tipo de servicio de ingreso. */
    public const TIPO_SERVICIO_INGRESO = [
        1 => 'NORMAL',
        2 => 'CORTA ESTANCIA',
    ];

    /** procedencia (variable 42; PDF 1789-1793) — área de procedencia del paciente. */
    public const PROCEDENCIA = [
        1 => 'CONSULTA EXTERNA',
        2 => 'URGENCIAS',
        3 => 'REFERIDO',
        4 => 'CUNERO PATOLÓGICO',
        5 => 'OTRO',
    ];

    /** motivoEgreso (variable 45; PDF 1847-1856) — motivo del egreso hospitalario. */
    public const MOTIVO_EGRESO = [
        1 => 'CURACIÓN',
        2 => 'MEJORÍA',
        3 => 'VOLUNTAD PROPIA',
        4 => 'TRASLADO A OTRA UNIDAD',
        5 => 'DEFUNCIÓN',
        6 => 'FUGA',
        7 => 'OTRO',
    ];

    /**
     * mujerFertil (variable 47; PDF 1901-1907) — estado de la mujer en edad fértil al egreso.
     * Aplica solo a `sexo = 2 – MUJER` con edad 9-59; el fallback `-1` (fuera de ese rango) es condicional,
     * NO opción del dominio. La var 47 está reclasificada FALTA (no fabricar hecho clínico, M-005); esta
     * constante es solo la referencia del diccionario, no autoriza su emisión.
     */
    public const MUJER_FERTIL = [
        1 => 'EMBARAZO',
        2 => 'PUERPERIO',
        3 => 'NO ESTABA EMBARAZADA NI EN EL PUERPERIO',
    ];

    /** tipoAtencion (variable 53; PDF 2140-2141) — tipo de atención de la afección principal. */
    public const TIPO_ATENCION = [
        1 => 'PRIMERA VEZ',
        2 => 'SUBSECUENTE',
    ];

    /** tipoAnestesia (variable 62; PDF 2487, 2514-2519) — tipo de anestesia utilizado. */
    public const TIPO_ANESTESIA = [
        1 => 'GENERAL',
        2 => 'REGIONAL',
        3 => 'SEDACION',
        4 => 'LOCAL',
        5 => 'COMBINADA',
        6 => 'NO USO',
    ];

    /** quirofanoDentroFuera (variable 63; PDF 2523-2524) — uso del quirófano durante el procedimiento. */
    public const QUIROFANO_DENTRO_FUERA = [
        1 => 'DENTRO',
        2 => 'FUERA',
    ];

    /**
     * tipoAtencionObstetrica (variable 75; PDF 2814-2815) — tipo de atención obstétrica.
     * Aplica solo si `extraccionExpulsion = 1 – SI`; el fallback `-1` es condicional, no opción.
     */
    public const TIPO_ATENCION_OBSTETRICA = [
        1 => 'ABORTO',
        2 => 'PARTO',
    ];

    /** tipoParto (variable 76; PDF 2895-2898) — tipo de parto realizado. */
    public const TIPO_PARTO = [
        1 => 'EUTÓCICO',
        2 => 'DISTÓCICO VAGINAL',
        3 => 'CESÁREA',
        9 => 'NO ESPECIFICADO',
    ];

    /** tipoProcAborto (variable 77; PDF 2946-2952) — procedimiento para realizar el aborto. */
    public const TIPO_PROC_ABORTO = [
        1 => 'LUI',
        2 => 'AMEU',
        3 => 'MEDICAMENTO',
        4 => 'DyE',
        5 => 'LAPAROTOMÍA EXPLORATORIA',
        6 => 'QUIRÚRGICO NO ESPECIFICADO',
        9 => 'NO ESPECIFICADO',
    ];

    /** productoEmbarazo (variable 78; PDF 2960-2962) — tipo de productos extraídos. */
    public const PRODUCTO_EMBARAZO = [
        1 => 'ÚNICO',
        2 => 'GEMELAR',
        3 => 'TRES O MÁS',
    ];

    /** planificacionFamiliar (variable 80; PDF 3017-3028, 3040) — método de planificación familiar. */
    public const PLANIFICACION_FAMILIAR = [
        0 => 'NINGUNO',
        1 => 'HORMONAL ORAL',
        2 => 'INYECTABLE MENSUAL',
        3 => 'INYECTABLE BIMESTRAL',
        4 => 'IMPLANTE SUBDÉRMICO UNA VARILLA',
        5 => 'DIU',
        6 => 'PRESERVATIVO FEMENINO',
        7 => 'PRESERVATIVO MASCULINO',
        8 => 'DIU MEDICADO',
        9 => 'PARCHE DÉRMICO',
        10 => 'OTB',
        11 => 'OTRO MÉTODO',
        12 => 'INYECTABLE TRIMESTRAL',
        13 => 'IMPLANTE SUBDÉRMICO DOBLE VARILLA',
    ];

    /**
     * Identificadores de los catálogos EXTERNOS del DGIS/CEMECE/SEPOMEX que el diccionario referencia
     * por `CATALOG_KEY` sin enumerar (tabla "Catálogos", pág. 56 del PDF). Se listan para trazabilidad:
     * su carga es una decisión de esquema del responsable del producto (ver M-005). NO transcribir valores desde memoria.
     */
    public const EXTERNAL_CATALOGS = [
        'CODIGO_POSTAL' => 'SEPOMEX',
        'DIAGNOSTICO' => 'CEMECE',            // CIE-10
        'ENTIDAD FEDERATIVA' => 'DGIS',
        'ESTABLECIMIENTOS DE SALUD' => 'DGIS', // CLUES
        'ESTADO CONYUGAL' => 'DGIS',
        'LENGUA INDÍGENA' => 'DGIS',
        'LOCALIDAD' => 'DGIS',
        'MORFOLOGIA' => 'DGIS',
        'MUNICIPIO' => 'DGIS',
        'PAIS' => 'DGIS',
        'PROCEDIMIENTO' => 'CEMECE',          // CIE-9MC
        'SERVICIOS_ESPECIALIDADES' => 'DGIS',
    ];

    /** ¿Es `$key` un CATALOG_KEY válido del catálogo SEXO (var 12)? */
    public static function isValidSexo(int $key): bool
    {
        return array_key_exists($key, self::SEXO);
    }

    /** ¿Es `$key` un CATALOG_KEY válido del catálogo DERECHOHABIENCIA/AFILIACION (var 15)? */
    public static function isValidDerechohabiencia(int $key): bool
    {
        return array_key_exists($key, self::DERECHOHABIENCIA);
    }

    /** ¿Es `$key` un valor válido del catálogo binario SI/NO (vars 10/18/19/21/22)? */
    public static function isValidSiNo(int $key): bool
    {
        return array_key_exists($key, self::SI_NO);
    }

    /** ¿Es `$key` un CATALOG_KEY válido del catálogo GENERO (var 24)? */
    public static function isValidGenero(int $key): bool
    {
        return array_key_exists($key, self::GENERO);
    }
}
