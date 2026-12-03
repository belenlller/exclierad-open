<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsInterpretationCases;
use Tests\TestCase;

/**
 * P2 (evaluación funcional §2.3): aprueba el radiólogo asignado
 * (o, sin asignado, el autor) o un supervisor (admin, radiólogo maestro), y la confirmación de la
 * firma es obligatoria y queda en la bitácora.
 */
class InterpretationApprovalTest extends TestCase
{
    use BuildsInterpretationCases;
    use RefreshDatabase;

    public function test_aprueba_el_radiologo_asignado(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $asignado);
        $this->saveReport($asignado, $study, $service, 'Tórax normal.');

        $this->approveReport($asignado, $this->current($study, $service))->assertSessionHasNoErrors();

        $report = $this->current($study, $service);
        $this->assertSame(StudyStatus::APROBADO->value, (int) $report->status);
        $this->assertSame((int) $asignado->id, (int) $report->approved_by);
        $log = AuditLog::where('action', 'INTERPRETATION_APPROVED')->where('model_id', $report->id)->firstOrFail();
        $this->assertTrue($log->new_values['signature_ack']);
    }

    public function test_otro_radiologo_no_aprueba_lo_que_no_le_toca(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $otro = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $asignado);
        $this->saveReport($otro, $study, $service, 'Escrito por otro radiólogo.');

        $this->approveReport($otro, $this->current($study, $service))->assertForbidden();
        $this->approveReport($otro, $this->current($study, $service), ack: false)->assertForbidden();

        $this->assertSame(StudyStatus::EN_REVISION->value, (int) $this->current($study, $service)->status);
    }

    public function test_un_supervisor_aprueba_aunque_no_sea_el_asignado(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');

        foreach ([UserRole::RADIOLOGO_MAESTRO, UserRole::ADMIN] as $role) {
            $study = $this->study([$service], $asignado);
            $this->saveReport($asignado, $study, $service, 'Tórax normal.');
            $supervisor = $this->user($role);

            $this->approveReport($supervisor, $this->current($study, $service))->assertSessionHasNoErrors();

            $this->assertSame((int) $supervisor->id, (int) $this->current($study, $service)->approved_by, $role->name);
        }
    }

    public function test_sin_radiologo_asignado_aprueba_el_autor(): void
    {
        $autor = $this->user(UserRole::MEDICO);
        $otro = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service]);
        $this->saveReport($autor, $study, $service, 'Tórax normal.');

        $this->approveReport($otro, $this->current($study, $service))->assertForbidden();
        $this->approveReport($autor, $this->current($study, $service))->assertSessionHasNoErrors();

        $this->assertSame(StudyStatus::APROBADO->value, (int) $this->current($study, $service)->status);
    }

    public function test_sin_confirmar_la_firma_no_se_aprueba(): void
    {
        $asignado = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $asignado);
        $this->saveReport($asignado, $study, $service, 'Tórax normal.');

        $this->approveReport($asignado, $this->current($study, $service), ack: false)
            ->assertSessionHasErrors('signature_ack');

        $this->assertSame(StudyStatus::EN_REVISION->value, (int) $this->current($study, $service)->status);
        $this->assertSame(0, AuditLog::where('action', 'INTERPRETATION_APPROVED')->count());
    }

    public function test_el_residente_no_firma(): void
    {
        $residente = $this->user(UserRole::RADIOLOGO_RESIDENTE);
        $asignado = $this->user(UserRole::MEDICO);
        $service = $this->service('Tórax simple');
        $study = $this->study([$service], $residente);
        $this->saveReport($asignado, $study, $service, 'Tórax normal.');

        $this->approveReport($residente, $this->current($study, $service))->assertForbidden();
    }
}
