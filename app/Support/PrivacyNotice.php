<?php

namespace App\Support;

/**
 * Textos de protección de datos (LFPDPPP, DOF 20-mar-2025) que el sistema muestra o imprime.
 *
 * El aviso integral vive en el sitio público (`BRAND_PRIVACY_URL`) y el simplificado en
 * `BRAND_PRIVACY_SHORT_URL`. Aquí solo están el resumen que el portal de pacientes muestra al pie
 * (art. 16, fracción II: datos obtenidos por medios electrónicos → aviso simplificado con el sitio del
 * integral) y el texto del consentimiento para la Bóveda del Paciente en Exclie (D-18), versionado
 * para guardarlo con su hash cuando exista la función. No es asesoría legal: lo revisa un abogado.
 */
final class PrivacyNotice
{
    /** Tipo de ConsentForm del enlace con Exclie (diseño del enlace con el EMR, §3.3). */
    public const EXCLIE_CONSENT_TYPE = 'enlace_exclie';

    /** Versión del texto de consentimiento de Exclie; cambia cuando cambie el texto. */
    public const EXCLIE_CONSENT_VERSION = '2026-10-24';

    /** Ancla de la sección «Bóveda del Paciente en Exclie» del aviso integral del sitio. */
    public const EXCLIE_SECTION_ANCHOR = 'exclie';

    /**
     * Aviso simplificado para el pie del portal: responsable y domicilio, datos (identificando los
     * sensibles), finalidades y medios para limitar el uso. El enlace al integral lo pone la vista.
     */
    public static function summary(string $legalName, string $address, string $phone): string
    {
        $responsible = trim($legalName) !== '' ? trim($legalName) : 'El responsable';
        $where = trim($address) !== '' ? ' ('.trim($address).')' : '';
        $contact = trim($phone) !== '' ? ' en recepción o al '.trim($phone) : ' en recepción';

        return "{$responsible}{$where} es responsable de sus datos personales. Tratamos sus datos de "
            .'identificación y contacto, sus datos de salud, que son sensibles (orden médica, imágenes, '
            .'interpretaciones y notas clínicas), y los de cobro, para atenderle, integrar su expediente '
            .'clínico (NOM-004 y NOM-024), entregarle sus resultados en este portal, cobrar y cumplir la ley. '
            .'Puede negarse a los usos que no son necesarios, limitar la divulgación de sus datos y ejercer '
            ."sus derechos ARCO{$contact}.";
    }

    /** URL de la sección de Exclie del aviso integral, o '' si no hay aviso configurado. */
    public static function exclieSectionUrl(string $privacyUrl): string
    {
        $privacyUrl = trim($privacyUrl);
        if ($privacyUrl === '') {
            return '';
        }

        return strtok($privacyUrl, '#').'#'.self::EXCLIE_SECTION_ANCHOR;
    }

    /**
     * Texto que acepta el paciente para transferir sus resultados a su Bóveda del Paciente en Exclie.
     * Lo dicta el responsable de los datos (el centro) y Exclie lo muestra tal cual; se guarda con su versión y SHA-256.
     */
    public static function exclieConsentText(string $legalName): string
    {
        $responsible = trim($legalName) !== '' ? trim($legalName) : 'El responsable';

        return "Autorizo a {$responsible} a transferir a Exclie, S.A. de C.V., para mi Bóveda del Paciente, "
            .'de cada estudio mío con interpretación aprobada: la ficha del estudio (establecimiento, tipo de '
            .'estudio y fecha), el reporte firmado y un acceso temporal para ver mis imágenes. Mis imágenes no '
            .'se copian a Exclie: se consultan desde el archivo del responsable con permisos que vencen en minutos. '
            .'Finalidad: consultar mis resultados en mi bóveda y mostrarlos a los médicos que yo autorice ahí; '
            .'Exclie no puede usarlos para publicidad ni para otro fin. Exclie guarda la ficha y el acceso en su '
            .'infraestructura en Estados Unidos (transferencia internacional); el original de mi expediente se '
            .'queda con el responsable. Puedo revocar esta autorización en recepción, en el portal de resultados '
            .'o en Exclie, y el acceso se corta de inmediato. Es voluntaria y no es condición para atenderme. '
            .'Versión '.self::EXCLIE_CONSENT_VERSION.'.';
    }

    /** SHA-256 del texto de consentimiento, para guardarlo como evidencia junto con la versión. */
    public static function exclieConsentHash(string $legalName): string
    {
        return hash('sha256', self::exclieConsentText($legalName));
    }
}
