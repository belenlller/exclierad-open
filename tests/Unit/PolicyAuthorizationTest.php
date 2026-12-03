<?php

namespace Tests\Unit;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Interpretation;
use App\Models\Payment;
use App\Models\Study;
use App\Models\User;
use App\Policies\InterpretationPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\StudyPolicy;
use Tests\TestCase;

/**
 * M-001 / H-004: matriz de autorización de las Policies, sin BD (modelos en memoria).
 * La regla clínica: borradores solo para quien edita; resultados por perfil y sucursal.
 */
class PolicyAuthorizationTest extends TestCase
{
    private function user(UserRole $role, ?int $branchId = null): User
    {
        $user = new User(['role' => $role]);
        $user->branch_id = $branchId;

        return $user;
    }

    public function test_borrador_solo_lo_ve_quien_puede_editar(): void
    {
        $draft = new Interpretation(['status' => StudyStatus::EN_REVISION->value]);
        $policy = new InterpretationPolicy();

        $this->assertTrue($policy->view($this->user(UserRole::MEDICO), $draft));
        $this->assertTrue($policy->view($this->user(UserRole::DOCTOR_EXTERNO), $draft));
        // Matriz vigente del sistema: el ADMIN está en el gate 'escribir-interpretacion', así que
        // también ve borradores. El núcleo del H-004 se mantiene: los perfiles de bajo privilegio
        // (recepción/capturista) NO ven un borrador clínico.
        $this->assertTrue($policy->view($this->user(UserRole::ADMIN), $draft));
        $this->assertFalse($policy->view($this->user(UserRole::RECEPCION), $draft));
        $this->assertFalse($policy->view($this->user(UserRole::CAPTURISTA), $draft));
    }

    public function test_aprobada_la_ven_los_perfiles_del_gate(): void
    {
        $approved = new Interpretation(['status' => StudyStatus::APROBADO->value]);
        $policy = new InterpretationPolicy();

        $this->assertTrue($policy->view($this->user(UserRole::ADMIN), $approved));
        $this->assertTrue($policy->view($this->user(UserRole::MEDICO), $approved));
        $this->assertTrue($policy->view($this->user(UserRole::DEPENDENCIA), $approved));
        // Paridad (PA-01, 2026-10-24): Recepción consulta e imprime lo aprobado (consultar-interpretaciones).
        $this->assertTrue($policy->view($this->user(UserRole::RECEPCION), $approved), 'recepción imprime lo aprobado');
        // MF-03: el médico referente consulta lo aprobado; StudyPolicy lo acota a los estudios que envió.
        $this->assertTrue($policy->view($this->user(UserRole::DOCTOR), $approved), 'el médico referente consulta lo aprobado');
    }

    public function test_resultados_de_estudio_por_perfil_y_sucursal(): void
    {
        $study = new Study(['branch_id' => 1]);
        $policy = new StudyPolicy();

        $this->assertTrue($policy->viewResults($this->user(UserRole::ADMIN), $study));
        $this->assertTrue($policy->viewResults($this->user(UserRole::MEDICO, 2), $study), 'médicos sin restricción de sucursal');
        $this->assertTrue($policy->viewResults($this->user(UserRole::RECEPCION, 1), $study));
        $this->assertFalse($policy->viewResults($this->user(UserRole::RECEPCION, 2), $study), 'recepción atada a su sucursal');
        $this->assertFalse($policy->viewResults($this->user(UserRole::RECEPCION, null), $study), 'sin sucursal asignada no hay acceso');
        $this->assertFalse($policy->viewResults($this->user(UserRole::DOCTOR, 1), $study), 'médico referente sin acceso directo');
    }

    public function test_pagos_crear_por_gate_cobrar_y_recibo_por_sucursal(): void
    {
        $policy = new PaymentPolicy();
        $payment = new Payment(['branch_id' => 1]);

        $this->assertTrue($policy->create($this->user(UserRole::RECEPCION)));
        $this->assertFalse($policy->create($this->user(UserRole::CAPTURISTA)), 'el capturista no cobra (BX-22)');
        $this->assertFalse($policy->create($this->user(UserRole::MEDICO)), 'el médico no cobra');

        $this->assertTrue($policy->view($this->user(UserRole::ADMINISTRATIVO), $payment), 'finanzas ve todo recibo');
        $this->assertTrue($policy->view($this->user(UserRole::RECEPCION, 1), $payment));
        $this->assertFalse($policy->view($this->user(UserRole::RECEPCION, 2), $payment));
    }
}
