<?php

namespace App\Enums;

enum UserRole: int
{
    case ADMIN = 1;
    case ADMINISTRATIVO = 2;
    case MEDICO = 3;
    case DOCTOR = 4;
    case TECNICO = 5;
    case DOCTOR_EXTERNO = 6;
    case CAPTURISTA = 7;
    // Rol operativo principal del centro.
    case RECEPCION = 8;
    case DEPENDENCIA = 9;
    // Hospital Escuela: roles docentes de radiología.
    case RADIOLOGO_MAESTRO = 10;
    case RADIOLOGO_RESIDENTE = 11;

    /** Etiqueta del rol; la terminología de la instancia puede sustituirla (rol.<valor>, BM-06). */
    public function label(): string
    {
        return \App\Support\Terms::text('rol.'.$this->value, $this->defaultLabel());
    }

    private function defaultLabel(): string
    {
        return match($this) {
            self::ADMIN => 'Administrador',
            self::ADMINISTRATIVO => 'Administrativo',
            self::MEDICO => 'Médico Radiólogo',
            // Médico que refiere: consulta lo que envió (MF-03).
            self::DOCTOR => 'Médico referente',
            self::TECNICO => 'Técnico',
            self::DOCTOR_EXTERNO => 'Médico Externo',
            self::CAPTURISTA => 'Capturista',
            self::RECEPCION => 'Recepción',
            self::DEPENDENCIA => 'Dependencia',
            self::RADIOLOGO_MAESTRO => 'Radiólogo Maestro',
            self::RADIOLOGO_RESIDENTE => 'Radiólogo Residente',
        };
    }

    /**
     * Jerarquía para dar de alta o cambiar cuentas (PA-04, paridad: el viejo nunca ofrecía
     * Administrador en el alta). Nadie asigna un rol de rango mayor al propio.
     */
    public function rank(): int
    {
        return match($this) {
            self::ADMIN => 100,
            self::ADMINISTRATIVO => 80,
            self::RADIOLOGO_MAESTRO => 70,
            self::MEDICO, self::DOCTOR_EXTERNO => 60,
            self::RADIOLOGO_RESIDENTE => 50,
            self::CAPTURISTA => 40,
            self::RECEPCION, self::TECNICO => 30,
            self::DOCTOR => 20,
            self::DEPENDENCIA => 10,
        };
    }

    /** ¿Quien tiene el rol $actor puede asignar este rol? ADMIN solo lo asigna otro ADMIN. */
    public function assignableBy(?self $actor): bool
    {
        if ($actor === null) {
            return false;
        }
        if ($this === self::ADMIN) {
            return $actor === self::ADMIN;
        }

        return $this->rank() <= $actor->rank();
    }

    /** Roles del programa docente (Residentes Aplicados / Hospital Escuela). */
    public static function docentes(): array
    {
        return [self::RADIOLOGO_MAESTRO, self::RADIOLOGO_RESIDENTE];
    }
}
