<?php

namespace App\Domain\Informes;

use InvalidArgumentException;

/**
 * Evaluador de los campos de cálculo del generador de formularios: números, claves de otros campos,
 * + - * / y paréntesis. Sin eval ni funciones: un descenso recursivo pequeño. El mismo lenguaje se
 * evalúa en el navegador (resources/js/lib/formCalc.js) para la vista previa; el que vale es este.
 */
class FormCalculator
{
    private array $tokens = [];

    private int $pos = 0;

    private array $vars = [];

    /** Claves de campo que usa la expresión (para validar al guardar el formulario). */
    public static function references(string $expr): array
    {
        preg_match_all('/[A-Za-z_][A-Za-z0-9_]*/', $expr, $m);

        return array_values(array_unique($m[0]));
    }

    /** Devuelve null si falta un valor o se divide entre cero. */
    public function evaluate(string $expr, array $vars): ?float
    {
        $this->tokens = self::tokenize($expr);
        $this->pos = 0;
        $this->vars = $vars;
        $value = $this->expression();
        if ($this->pos < count($this->tokens)) {
            throw new InvalidArgumentException('Expresión con símbolos de más.');
        }

        return $value === null || is_nan($value) || is_infinite($value) ? null : round($value, 4);
    }

    /** Lanza InvalidArgumentException si la expresión no se puede leer. */
    public static function assertValid(string $expr): void
    {
        $vars = array_fill_keys(self::references($expr), 1.0);
        (new self)->evaluate($expr, $vars);
    }

    private static function tokenize(string $expr): array
    {
        if (strlen($expr) > 300) {
            throw new InvalidArgumentException('Expresión demasiado larga.');
        }
        preg_match_all('/\s*(\d+(?:\.\d+)?|[A-Za-z_][A-Za-z0-9_]*|[-+*\/()])\s*/A', $expr, $m);
        if (implode('', $m[0]) !== $expr) {
            throw new InvalidArgumentException('La expresión solo admite números, campos, + - * / y paréntesis.');
        }

        return $m[1];
    }

    private function peek(): ?string
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function expression(): ?float
    {
        $value = $this->term();
        while (in_array($this->peek(), ['+', '-'], true)) {
            $op = $this->tokens[$this->pos++];
            $rhs = $this->term();
            $value = ($value === null || $rhs === null) ? null : ($op === '+' ? $value + $rhs : $value - $rhs);
        }

        return $value;
    }

    private function term(): ?float
    {
        $value = $this->factor();
        while (in_array($this->peek(), ['*', '/'], true)) {
            $op = $this->tokens[$this->pos++];
            $rhs = $this->factor();
            if ($value === null || $rhs === null || ($op === '/' && $rhs == 0.0)) {
                $value = null;
            } else {
                $value = $op === '*' ? $value * $rhs : $value / $rhs;
            }
        }

        return $value;
    }

    private function factor(): ?float
    {
        $tok = $this->peek();
        if ($tok === null) {
            throw new InvalidArgumentException('Expresión incompleta.');
        }
        $this->pos++;
        if ($tok === '-') {
            $v = $this->factor();

            return $v === null ? null : -$v;
        }
        if ($tok === '(') {
            $v = $this->expression();
            if ($this->peek() !== ')') {
                throw new InvalidArgumentException('Falta cerrar un paréntesis.');
            }
            $this->pos++;

            return $v;
        }
        if (is_numeric($tok)) {
            return (float) $tok;
        }
        if (preg_match('/^[A-Za-z_]/', $tok)) {
            if (! array_key_exists($tok, $this->vars)) {
                throw new InvalidArgumentException("El campo «{$tok}» no existe en el formulario.");
            }
            $v = $this->vars[$tok];

            return is_numeric($v) ? (float) $v : null;
        }
        throw new InvalidArgumentException("Símbolo inesperado «{$tok}».");
    }
}
