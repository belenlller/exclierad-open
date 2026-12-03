<?php

namespace Tests\Unit;

use App\Domain\Compliance\Sinba\SinbaCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Blinda la transcripción de los catálogos oficiales ENUMERADOS INLINE en el diccionario
 * GIIS-B002-05-09 (publicado por la DGIS).
 *
 * No toca BD ni el exportador: solo verifica que `SinbaCatalog` reproduce LITERAL las opciones que el
 * PDF lista, preserva la distinción SEXO≠SEXOCURP, y NO inventa valores de los catálogos externos DGIS.
 * Si alguien edita un código de catálogo sin re-cotejar contra el PDF, este test truena.
 */
class SinbaCatalogTest extends TestCase
{
    /** SEXO (var 12): condición biológica de nacimiento — {1 HOMBRE, 2 MUJER, 3 INTERSEXUAL}. */
    public function test_sexo_espeja_el_diccionario_var12(): void
    {
        $this->assertSame(
            [1 => 'HOMBRE', 2 => 'MUJER', 3 => 'INTERSEXUAL'],
            SinbaCatalog::SEXO,
        );
    }

    /**
     * SEXOCURP (var 11) es un catálogo DISTINTO de SEXO: "3" significa NO BINARIO (no INTERSEXUAL) y
     * agrega el fallback 0-NO ESPECIFICADO de la CURP genérica. Blindar la distinción evita confundirlos.
     */
    public function test_sexocurp_es_distinto_de_sexo_var11(): void
    {
        $this->assertSame(
            [0 => 'NO ESPECIFICADO', 1 => 'HOMBRE', 2 => 'MUJER', 3 => 'NO BINARIO'],
            SinbaCatalog::SEXO_CURP,
        );
        // El código "3" NO significa lo mismo en ambos catálogos.
        $this->assertNotSame(SinbaCatalog::SEXO[3], SinbaCatalog::SEXO_CURP[3]);
    }

    /** DERECHOHABIENCIA / AFILIACION (var 15): las 11 opciones exactas del diccionario, sin 7/9/10/12/13. */
    public function test_derechohabiencia_espeja_el_catalogo_afiliacion_var15(): void
    {
        $this->assertSame([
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
        ], SinbaCatalog::DERECHOHABIENCIA);

        // Los códigos que el diccionario NO usa no deben aparecer.
        foreach ([7, 9, 10, 12, 13] as $ausente) {
            $this->assertArrayNotHasKey($ausente, SinbaCatalog::DERECHOHABIENCIA);
        }
    }

    /**
     * ESTADO CONYUGAL (var 17) es catálogo EXTERNO DGIS: el PDF no enumera sus valores. Solo se transcriben
     * los fallbacks inline; el cuerpo del catálogo NO se inventa (fabricaría cumplimiento).
     */
    public function test_estado_conyugal_solo_transcribe_fallbacks_no_inventa_el_catalogo_externo(): void
    {
        $this->assertSame(
            [0 => 'NO ESPECIFICADO', 8 => 'NO APLICA'],
            SinbaCatalog::ESTADO_CONYUGAL_FALLBACKS,
        );
        // ESTADO CONYUGAL aparece en la lista de catálogos externos DGIS (no se transcribe su cuerpo).
        $this->assertArrayHasKey('ESTADO CONYUGAL', SinbaCatalog::EXTERNAL_CATALOGS);
        $this->assertSame('DGIS', SinbaCatalog::EXTERNAL_CATALOGS['ESTADO CONYUGAL']);
    }

    /**
     * SI/NO (vars 10/18/19/21/22): catálogo binario {1 SI, 2 NO}. El `8 – NO APLICA` que algunas de esas
     * variables agregan es fallback condicional de su propia validación, NO un tercer valor del dominio.
     */
    public function test_si_no_es_el_catalogo_binario_del_diccionario(): void
    {
        $this->assertSame([1 => 'SI', 2 => 'NO'], SinbaCatalog::SI_NO);
        // "8 – NO APLICA" no pertenece al dominio SI/NO (es fallback condicional, no opción).
        $this->assertArrayNotHasKey(8, SinbaCatalog::SI_NO);
    }

    /** seIdentificaLGBTI (var 23): {1 SI, 2 NO, 3 PREFIERE NO RESPONDER}; sin el fallback 8 NO APLICA. */
    public function test_lgbti_espeja_el_diccionario_var23(): void
    {
        $this->assertSame(
            [1 => 'SI', 2 => 'NO', 3 => 'PREFIERE NO RESPONDER'],
            SinbaCatalog::LGBTI,
        );
        $this->assertArrayNotHasKey(8, SinbaCatalog::LGBTI); // fallback condicional, no opción del dominio
    }

    /** genero (var 24): las 6 opciones exactas del diccionario; sin el fallback -1 (condicional). */
    public function test_genero_espeja_el_diccionario_var24(): void
    {
        $this->assertSame([
            1 => 'MUJER TRANS',
            2 => 'HOMBRE TRANS',
            3 => 'PERSONA NO BINARIA',
            4 => 'LESBIANA',
            5 => 'GAY',
            6 => 'BISEXUAL',
        ], SinbaCatalog::GENERO);
        $this->assertArrayNotHasKey(-1, SinbaCatalog::GENERO); // "-1" es fallback condicional, no opción
    }

    // ---------------------------------------------------------------------------------------------
    // BLOQUE CLÍNICO / QUIRÚRGICO / OBSTÉTRICO (Egresos — Anillo 7). Cotejo literal contra el PDF.
    // ---------------------------------------------------------------------------------------------

    /** tipoServicioIngreso (var 33; PDF 1467-1468). */
    public function test_tipo_servicio_ingreso_espeja_el_diccionario_var33(): void
    {
        $this->assertSame([1 => 'NORMAL', 2 => 'CORTA ESTANCIA'], SinbaCatalog::TIPO_SERVICIO_INGRESO);
    }

    /** procedencia (var 42; PDF 1789-1793). */
    public function test_procedencia_espeja_el_diccionario_var42(): void
    {
        $this->assertSame([
            1 => 'CONSULTA EXTERNA',
            2 => 'URGENCIAS',
            3 => 'REFERIDO',
            4 => 'CUNERO PATOLÓGICO',
            5 => 'OTRO',
        ], SinbaCatalog::PROCEDENCIA);
    }

    /** motivoEgreso (var 45; PDF 1847-1856): las 7 opciones exactas. */
    public function test_motivo_egreso_espeja_el_diccionario_var45(): void
    {
        $this->assertSame([
            1 => 'CURACIÓN',
            2 => 'MEJORÍA',
            3 => 'VOLUNTAD PROPIA',
            4 => 'TRASLADO A OTRA UNIDAD',
            5 => 'DEFUNCIÓN',
            6 => 'FUGA',
            7 => 'OTRO',
        ], SinbaCatalog::MOTIVO_EGRESO);
    }

    /** mujerFertil (var 47; PDF 1901-1907): sin el fallback condicional "-1" (fuera de rango 9-59). */
    public function test_mujer_fertil_espeja_el_diccionario_var47(): void
    {
        $this->assertSame([
            1 => 'EMBARAZO',
            2 => 'PUERPERIO',
            3 => 'NO ESTABA EMBARAZADA NI EN EL PUERPERIO',
        ], SinbaCatalog::MUJER_FERTIL);
        $this->assertArrayNotHasKey(-1, SinbaCatalog::MUJER_FERTIL); // fallback condicional, no opción
    }

    /** tipoAtencion (var 53; PDF 2140-2141). */
    public function test_tipo_atencion_espeja_el_diccionario_var53(): void
    {
        $this->assertSame([1 => 'PRIMERA VEZ', 2 => 'SUBSECUENTE'], SinbaCatalog::TIPO_ATENCION);
    }

    /** tipoAnestesia (var 62; PDF 2487, 2514-2519): las 6 opciones exactas. */
    public function test_tipo_anestesia_espeja_el_diccionario_var62(): void
    {
        $this->assertSame([
            1 => 'GENERAL',
            2 => 'REGIONAL',
            3 => 'SEDACION',
            4 => 'LOCAL',
            5 => 'COMBINADA',
            6 => 'NO USO',
        ], SinbaCatalog::TIPO_ANESTESIA);
    }

    /** quirofanoDentroFuera (var 63; PDF 2523-2524). */
    public function test_quirofano_dentro_fuera_espeja_el_diccionario_var63(): void
    {
        $this->assertSame([1 => 'DENTRO', 2 => 'FUERA'], SinbaCatalog::QUIROFANO_DENTRO_FUERA);
    }

    /** tipoAtencionObstetrica (var 75; PDF 2814-2815): sin el fallback condicional "-1". */
    public function test_tipo_atencion_obstetrica_espeja_el_diccionario_var75(): void
    {
        $this->assertSame([1 => 'ABORTO', 2 => 'PARTO'], SinbaCatalog::TIPO_ATENCION_OBSTETRICA);
        $this->assertArrayNotHasKey(-1, SinbaCatalog::TIPO_ATENCION_OBSTETRICA);
    }

    /** tipoParto (var 76; PDF 2895-2898): incluye "9 – NO ESPECIFICADO" como opción del dominio. */
    public function test_tipo_parto_espeja_el_diccionario_var76(): void
    {
        $this->assertSame([
            1 => 'EUTÓCICO',
            2 => 'DISTÓCICO VAGINAL',
            3 => 'CESÁREA',
            9 => 'NO ESPECIFICADO',
        ], SinbaCatalog::TIPO_PARTO);
    }

    /** tipoProcAborto (var 77; PDF 2946-2952): las 7 opciones exactas (incluye "9 – NO ESPECIFICADO"). */
    public function test_tipo_proc_aborto_espeja_el_diccionario_var77(): void
    {
        $this->assertSame([
            1 => 'LUI',
            2 => 'AMEU',
            3 => 'MEDICAMENTO',
            4 => 'DyE',
            5 => 'LAPAROTOMÍA EXPLORATORIA',
            6 => 'QUIRÚRGICO NO ESPECIFICADO',
            9 => 'NO ESPECIFICADO',
        ], SinbaCatalog::TIPO_PROC_ABORTO);
    }

    /** productoEmbarazo (var 78; PDF 2960-2962). */
    public function test_producto_embarazo_espeja_el_diccionario_var78(): void
    {
        $this->assertSame([
            1 => 'ÚNICO',
            2 => 'GEMELAR',
            3 => 'TRES O MÁS',
        ], SinbaCatalog::PRODUCTO_EMBARAZO);
    }

    /** planificacionFamiliar (var 80; PDF 3017-3028, 3040): las 14 opciones exactas (0..13). */
    public function test_planificacion_familiar_espeja_el_diccionario_var80(): void
    {
        $this->assertSame([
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
        ], SinbaCatalog::PLANIFICACION_FAMILIAR);
        $this->assertArrayNotHasKey(-1, SinbaCatalog::PLANIFICACION_FAMILIAR); // fallback condicional
    }

    /** Los validadores de CATALOG_KEY aceptan solo códigos del diccionario. */
    public function test_validadores_de_catalog_key(): void
    {
        $this->assertTrue(SinbaCatalog::isValidSexo(3));
        $this->assertFalse(SinbaCatalog::isValidSexo(0));   // 0 no es opción de SEXO (var 12)
        $this->assertFalse(SinbaCatalog::isValidSexo(4));

        $this->assertTrue(SinbaCatalog::isValidDerechohabiencia(14));
        $this->assertFalse(SinbaCatalog::isValidDerechohabiencia(7));

        $this->assertTrue(SinbaCatalog::isValidSiNo(2));
        $this->assertFalse(SinbaCatalog::isValidSiNo(8));   // 8 NO APLICA no es opción del dominio SI/NO

        $this->assertTrue(SinbaCatalog::isValidGenero(6));
        $this->assertFalse(SinbaCatalog::isValidGenero(0));
    }
}
