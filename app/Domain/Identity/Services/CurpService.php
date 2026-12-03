<?php

namespace App\Domain\Identity\Services;

use Illuminate\Support\Carbon;

/**
 * Cálculo y validación LOCAL de la CURP (Clave Única de Registro de Población).
 *
 * Cubre las posiciones deterministas (1-16) siguiendo las reglas oficiales de RENAPO
 * (nombres compuestos José/María, palabras altisonantes, partículas, Ñ y dígrafos) y el
 * dígito verificador (posición 18). La posición 17 (diferenciador/homoclave) la asigna
 * RENAPO para desempatar homónimos y NO es calculable localmente: para la CURP oficial
 * completa se usa Verificamex (ver VerificamexCurpService).
 *
 * Uso: sugerir un "candidato" al capturar y validar la integridad de una CURP tecleada
 * (dígito verificador) sin gastar una llamada a la API.
 */
class CurpService
{
    /** Tabla de valores para el dígito verificador (índice = valor del carácter). */
    private const DICT = '0123456789ABCDEFGHIJKLMNÑOPQRSTUVWXYZ';

    /** Nombres que se omiten cuando son el primer nombre (se usa el segundo). */
    private const IGNORED_NAMES = [
        'MARIA', 'MA', 'MA.', 'M', 'JOSE', 'J', 'J.', 'JO',
    ];

    /** Partículas/prefijos que se ignoran al inicio de nombres y apellidos. */
    private const PARTICLES = [
        'DA', 'DAS', 'DE', 'DEL', 'DER', 'DI', 'DIE', 'DD', 'EL', 'LA', 'LAS',
        'LOS', 'LE', 'LES', 'MAC', 'MC', 'VAN', 'VON', 'Y',
    ];

    /** Palabras altisonantes: si las 4 primeras letras la forman, la 2ª letra pasa a X. */
    private const INCONVENIENT = [
        'BACA', 'BAKA', 'BUEI', 'BUEY', 'CACA', 'CACO', 'CAGA', 'CAGO', 'CAKA', 'CAKO',
        'COGE', 'COGI', 'COJA', 'COJE', 'COJI', 'COJO', 'COLA', 'CULO', 'FALO', 'FETO',
        'GETA', 'GUEI', 'GUEY', 'JETA', 'JOTO', 'KACA', 'KACO', 'KAGA', 'KAGO', 'KAKA',
        'KAKO', 'KOGE', 'KOGI', 'KOJA', 'KOJE', 'KOJI', 'KOJO', 'KOLA', 'KULO', 'LILO',
        'LOCA', 'LOCO', 'LOKA', 'LOKO', 'MAME', 'MAMO', 'MEAR', 'MEAS', 'MEON', 'MIAR',
        'MION', 'MOCO', 'MOKO', 'MULA', 'MULO', 'NACA', 'NACO', 'PEDA', 'PEDO', 'PENE',
        'PIPI', 'PITO', 'POPO', 'PUTA', 'PUTO', 'QULO', 'RATA', 'ROBA', 'ROBE', 'ROBO',
        'RUIN', 'SENO', 'TETA', 'VACA', 'VAGA', 'VAGO', 'VAKA', 'VUEI', 'VUEY', 'WUEI', 'WUEY',
    ];

    /** Nombre de entidad (como lo guarda el sistema) → clave CURP de 2 letras. */
    private const STATE_CODES = [
        'AGUASCALIENTES' => 'AS', 'BAJA CALIFORNIA' => 'BC', 'BAJA CALIFORNIA SUR' => 'BS',
        'CAMPECHE' => 'CC', 'COAHUILA' => 'CL', 'COAHUILA DE ZARAGOZA' => 'CL', 'COLIMA' => 'CM',
        'CHIAPAS' => 'CS', 'CHIHUAHUA' => 'CH', 'CIUDAD DE MEXICO' => 'DF', 'DISTRITO FEDERAL' => 'DF',
        'CDMX' => 'DF', 'DURANGO' => 'DG', 'GUANAJUATO' => 'GT', 'GUERRERO' => 'GR', 'HIDALGO' => 'HG',
        'JALISCO' => 'JC', 'MEXICO' => 'MC', 'ESTADO DE MEXICO' => 'MC', 'MICHOACAN' => 'MN',
        'MICHOACAN DE OCAMPO' => 'MN', 'MORELOS' => 'MS', 'NAYARIT' => 'NT', 'NUEVO LEON' => 'NL',
        'OAXACA' => 'OC', 'PUEBLA' => 'PL', 'QUERETARO' => 'QT', 'QUINTANA ROO' => 'QR',
        'SAN LUIS POTOSI' => 'SP', 'SINALOA' => 'SL', 'SONORA' => 'SR', 'TABASCO' => 'TC',
        'TAMAULIPAS' => 'TS', 'TLAXCALA' => 'TL', 'VERACRUZ' => 'VZ', 'VERACRUZ DE IGNACIO DE LA LLAVE' => 'VZ',
        'YUCATAN' => 'YN', 'ZACATECAS' => 'ZS', 'NACIDO EN EL EXTRANJERO' => 'NE', 'EXTRANJERO' => 'NE',
    ];

    /**
     * Genera la CURP "base" (16 caracteres) SIN el diferenciador (17) ni el verificador (18).
     * Útil como candidato/sugerencia; NO es una CURP oficial.
     *
     * @param  string  $sex  'H'|'M' (o 'Masculino'/'Femenino'/'M'/'F' — se normaliza)
     * @param  string  $birthState  clave CURP de 2 letras (p. ej. 'CH') o nombre de entidad
     */
    public function generateBase(
        string $first,
        string $paternal,
        ?string $maternal,
        Carbon $birthDate,
        string $sex,
        string $birthState
    ): string {
        $first = $this->stripParticles($this->normalize($first));
        $paternal = $this->stripParticles($this->normalize($paternal));
        $maternal = $this->stripParticles($this->normalize($maternal ?? ''));

        // Nombre de pila efectivo: omite José/María si hay un segundo nombre.
        $givenName = $this->effectiveGivenName($first);

        $initial1 = $this->firstLetter($paternal) ?: 'X';
        $vowel1 = $this->firstInternalVowel($paternal);
        $initial2 = $this->firstLetter($maternal) ?: 'X';
        $initial3 = $this->firstLetter($givenName) ?: 'X';

        $letters = $initial1.$vowel1.$initial2.$initial3;
        $letters = $this->censorInconvenient($letters);

        $yy = $birthDate->format('y');
        $mm = $birthDate->format('m');
        $dd = $birthDate->format('d');

        $sexCode = $this->normalizeSex($sex);
        $state = $this->stateCode($birthState);

        $cons1 = $this->firstInternalConsonant($paternal) ?: 'X';
        $cons2 = $this->firstInternalConsonant($maternal) ?: 'X';
        $cons3 = $this->firstInternalConsonant($givenName) ?: 'X';

        // 1-4 iniciales · 5-10 fecha · 11 sexo · 12-13 entidad · 14-16 consonantes internas
        $base = $letters.$yy.$mm.$dd.$sexCode.$state.$cons1.$cons2.$cons3;

        return mb_strtoupper(substr($base, 0, 16));
    }

    /**
     * Dígito verificador (posición 18) a partir de las primeras 17 posiciones.
     * Algoritmo oficial: Σ valor(c_i)·(18-i) para i=0..16, luego (10 - (suma % 10)) % 10.
     */
    public function checkDigit(string $curp17): int
    {
        $curp17 = mb_strtoupper(trim($curp17));
        $sum = 0;
        for ($i = 0; $i < 17; $i++) {
            $ch = mb_substr($curp17, $i, 1);
            $value = mb_strpos(self::DICT, $ch);
            $sum += ($value === false ? 0 : $value) * (18 - $i);
        }

        return (10 - ($sum % 10)) % 10;
    }

    /**
     * Valida la ESTRUCTURA de una CURP (formato + dígito verificador). NO consulta RENAPO.
     */
    public function isStructurallyValid(string $curp): bool
    {
        $curp = mb_strtoupper(trim($curp));

        if (! preg_match('/^[A-Z]{4}\d{6}[HM][A-Z]{5}[A-Z0-9]\d$/', $curp)) {
            return false;
        }

        return $this->checkDigit(substr($curp, 0, 17)) === (int) substr($curp, -1);
    }

    // ---------------------------------------------------------------- helpers

    private function normalize(string $value): string
    {
        $value = mb_strtoupper(trim($value));
        // Acentos → letra base, PERO conservar Ñ (se maneja aparte como X).
        $value = strtr($value, [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
        ]);
        // Dígrafos: CH → C, LL → L (para inicial/consonante interna).
        $value = str_replace(['CH', 'LL'], ['C', 'L'], $value);
        // Ñ → X (regla RENAPO para las posiciones de letra).
        $value = str_replace('Ñ', 'X', $value);
        // Solo A-Z y espacios.
        $value = preg_replace('/[^A-Z\s]/u', '', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /** Quita partículas/prefijos al inicio (DE, LA, LOS, MC, VON, Y…). */
    private function stripParticles(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $words = explode(' ', $value);
        while (count($words) > 1 && in_array($words[0], self::PARTICLES, true)) {
            array_shift($words);
        }

        return implode(' ', $words);
    }

    /** Devuelve el nombre de pila efectivo, omitiendo José/María si hay segundo nombre. */
    private function effectiveGivenName(string $first): string
    {
        $words = array_values(array_filter(explode(' ', $first), fn ($w) => $w !== ''));
        if (count($words) <= 1) {
            return $words[0] ?? '';
        }
        if (in_array($words[0], self::IGNORED_NAMES, true)) {
            return $words[1];
        }

        return $words[0];
    }

    /** Si las 4 letras iniciales forman palabra altisonante, la 2ª pasa a X. */
    private function censorInconvenient(string $letters): string
    {
        if (in_array($letters, self::INCONVENIENT, true)) {
            $letters[1] = 'X';
        }

        return $letters;
    }

    private function firstLetter(string $value): string
    {
        return $value !== '' ? $value[0] : '';
    }

    private function firstInternalVowel(string $value): string
    {
        if (strlen($value) < 2) {
            return 'X';
        }
        if (preg_match('/[AEIOU]/', substr($value, 1), $m)) {
            return $m[0];
        }

        return 'X';
    }

    private function firstInternalConsonant(string $value): string
    {
        if (strlen($value) < 2) {
            return '';
        }
        if (preg_match('/[BCDFGHJKLMNPQRSTVWXYZ]/', substr($value, 1), $m)) {
            return $m[0];
        }

        return '';
    }

    /**
     * Sexo para la posición 11 de la CURP: 'H' (hombre) o 'M' (mujer).
     * OJO con la ambigüedad: en el sistema `gender` usa 'M'=Masculino (hombre) → CURP 'H';
     * 'F'=Femenino (mujer) → CURP 'M'.
     */
    private function normalizeSex(string $sex): string
    {
        $s = mb_strtoupper(trim($sex));

        return match (true) {
            in_array($s, ['M', 'H', 'MASCULINO', 'HOMBRE', 'M (MASCULINO)'], true) => 'H',
            in_array($s, ['F', 'FEMENINO', 'MUJER'], true) => 'M',
            default => 'X',
        };
    }

    /** Acepta ya una clave de 2 letras o un nombre de entidad; default NE (extranjero). */
    private function stateCode(string $birthState): string
    {
        $s = mb_strtoupper(trim($birthState));
        if (strlen($s) === 2 && preg_match('/^[A-Z]{2}$/', $s)) {
            return $s;
        }
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);

        return self::STATE_CODES[$s] ?? 'NE';
    }
}
