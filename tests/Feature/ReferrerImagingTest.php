<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Doctor;
use App\Models\Interpretation;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyImage;
use App\Models\StudyType;
use App\Models\User;
use App\Support\ReferrerImaging;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Numerales 14 y 66 de la cédula: el médico referente (rol DOCTOR) abre las imágenes y lee los informes
 * aprobados de los estudios que ÉL envió, con un permiso propio que el centro enciende (apagado por
 * omisión) y que se retira por médico. Cada vía se prueba por separado: listados, expediente radiológico,
 * miniaturas, visor y DICOMweb (QIDO, WADO, metadata, bulk, DICOM subido), PDF y el authcheck del gateway.
 * Orthanc simulado; pacientes, médicos y estudios ficticios.
 */
class ReferrerImagingTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private StudyType $rm;

    private Doctor $mio;

    private Doctor $otro;

    /** Estudios del paciente A enviados por el referente (2) y por otro médico (1); paciente B, del otro. */
    private Study $suyo1;

    private Study $suyo2;

    private Study $ajenoMismoPaciente;

    private Study $ajeno;

    protected function setUp(): void
    {
        parent::setUp();
        // /pacs/authcheck solo responde a nginx, con el secreto compartido (revisión de seguridad 2.0, I8).
        config(['services.pacs.authcheck_secret' => 'secreto-authcheck-de-prueba']);
        $this->withHeader('X-Authcheck-Secret', 'secreto-authcheck-de-prueba');
        $this->withoutVite();
        $this->withCredentials();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('RM', 'Resonancia magnética de cráneo');
        $this->mio = Doctor::create(['name' => 'Dr. Referente Ficticio', 'active' => true]);
        $this->otro = Doctor::create(['name' => 'Dra. Otra Ficticia', 'active' => true]);

        $a = $this->patient(['first_name' => 'Ana', 'paternal_last_name' => 'Prueba', 'birth_date' => '1980-03-15']);
        $b = $this->patient(['first_name' => 'Beto', 'paternal_last_name' => 'Ficticio', 'birth_date' => '1975-07-01']);
        $this->suyo1 = $this->appStudy($a, '2023-05-10', [$this->rm], ['doctor_id' => $this->mio->id]);
        $this->suyo2 = $this->appStudy($a, '2024-01-15', [$this->rm], ['doctor_id' => $this->mio->id]);
        $this->ajenoMismoPaciente = $this->appStudy($a, '2025-02-01', [$this->rm], ['doctor_id' => $this->otro->id]);
        $this->ajeno = $this->appStudy($b, '2024-09-02', [$this->rm], ['doctor_id' => $this->otro->id]);
        $this->orthancStudy(['uid' => '1.2.9.1', 'patient_id' => (string) $a->id, 'name' => 'PRUEBA^ANA', 'dob' => '19800315', 'date' => '20230510']);
        $this->orthancStudy(['uid' => '1.2.9.3', 'patient_id' => (string) $a->id, 'name' => 'PRUEBA^ANA', 'dob' => '19800315', 'date' => '20240115']);
        $this->orthancStudy(['uid' => '1.2.9.4', 'patient_id' => (string) $a->id, 'name' => 'PRUEBA^ANA', 'dob' => '19800315', 'date' => '20250201']);
        $this->orthancStudy(['uid' => '1.2.9.2', 'patient_id' => (string) $b->id, 'name' => 'FICTICIO^BETO', 'dob' => '19750701', 'date' => '20240902']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        $this->assertSame(['1.2.9.1'], $this->suyo1->fresh()->pacsUids());
        $this->assertSame(['1.2.9.4'], $this->ajenoMismoPaciente->fresh()->pacsUids());
        $this->assertSame(['1.2.9.2'], $this->ajeno->fresh()->pacsUids());

        // suyo1 con informe aprobado; suyo2 solo con borrador.
        $this->approvedReport($this->suyo1);
        Interpretation::create(['study_id' => $this->suyo2->id, 'study_type_id' => $this->studyType->id, 'text' => 'Borrador ficticio',
            'kind' => 'oficial', 'is_current' => true, 'version' => 1, 'status' => StudyStatus::EN_REVISION->value]);
        $this->approvedReport($this->ajeno);
    }

    private function referente(?Doctor $doctor = null): User
    {
        // Misma sede que todos los estudios: así se prueba que la sede no abre nada al referente.
        return User::create(['name' => 'Dr. Referente Ficticio', 'email' => 'referente.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'), 'role' => UserRole::DOCTOR->value, 'branch_id' => $this->branch->id,
            'doctor_id' => ($doctor ?? $this->mio)->id]);
    }

    private function encender(): void
    {
        Setting::set(ReferrerImaging::SETTING, true);
    }

    private function localImage(Study $study): StudyImage
    {
        return StudyImage::create(['study_id' => $study->id, 'disk' => 'local', 'status' => 'ready',
            'png_paths' => [], 'image_count' => 0, 'original_name' => 'dicom-ficticio.zip']);
    }

    /** Todas las vías de imagen de un estudio y su UID (las del referente, las del personal y DICOMweb). */
    private function viasDeImagen(Study $study, string $uid): array
    {
        $pacs = PacsStudy::where('study_instance_uid', $uid)->sole();

        return [
            'info' => route('referente.imagenes.info', $study),
            'ver' => route('referente.imagenes.ver', $study),
            'expediente' => route('referente.imagenes.expediente', $study->patient_id),
            'comparar' => route('referente.imagenes.comparar', ['patient' => $study->patient_id, 'uids' => $uid]),
            'miniatura' => route('referente.imagenes.miniatura', $pacs),
            'personal-info' => '/imagenes/estudios/'.$study->id,
            'personal-ver' => '/imagenes/estudios/'.$study->id.'/ver',
            'personal-expediente' => route('imagenes.expediente', $study->patient_id),
            'personal-miniatura' => route('imagenes.miniatura', $pacs),
            'qido' => '/api/dicomweb/studies?StudyInstanceUID='.$uid,
            'qido-series' => "/api/dicomweb/studies/{$uid}/series",
            'qido-instancias' => "/api/dicomweb/studies/{$uid}/series/{$uid}.1/instances",
            'metadata' => "/api/dicomweb/studies/{$uid}/metadata",
            'metadata-serie' => "/api/dicomweb/studies/{$uid}/series/{$uid}.1/metadata",
            'wado-instancia' => "/api/dicomweb/studies/{$uid}/series/{$uid}.1/instances/{$uid}.1.1",
            'wado-cuadros' => "/api/dicomweb/studies/{$uid}/series/{$uid}.1/instances/{$uid}.1.1/frames/1",
            'wado-bulk' => "/api/dicomweb/studies/{$uid}/series/{$uid}.1/instances/{$uid}.1.1/bulk/00420011",
            'dicom-del-estudio' => route('studies.dicom.index', $study),
        ];
    }

    public function test_apagado_por_omision_el_referente_queda_como_hoy(): void
    {
        $cuenta = $this->referente();
        $this->assertFalse(ReferrerImaging::centerEnabled());
        $this->assertFalse($cuenta->can('ver-imagenes-referente'));
        $this->assertFalse($cuenta->can('ver-imagenes'));

        foreach ($this->viasDeImagen($this->suyo1, '1.2.9.1') as $via => $url) {
            $this->actingAs($cuenta)->get($url, ['Accept' => 'application/json'])->assertStatus(403, "vía {$via}");
        }
        // El DICOM subido a su propio estudio, de su misma sede: 403 (antes lo dejaba pasar la sede).
        $this->actingAs($cuenta)->getJson('/api/dicomweb/studies?StudyInstanceUID=LOCAL-'.$this->localImage($this->suyo1)->id)->assertForbidden();

        // Lo de hoy sigue: su bandeja y el PDF de lo aprobado, sin botones de imágenes.
        $this->actingAs($cuenta)->get('/procedimientos?start_date=&end_date=')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('studies', 2)->where('auth.can.ver_imagenes_referente', false));
        $this->actingAs($cuenta)->get(route('studies.interpretations.pdf', $this->suyo1->id))->assertOk();
        $this->actingAs($cuenta)->get(route('studies.interpretations.pdf', $this->ajeno->id))->assertForbidden();

        $this->assertSame(0, AuditLog::whereIn('action', [ReferrerImaging::ACTION_VIEW, ReferrerImaging::ACTION_DICOMWEB,
            ReferrerImaging::ACTION_EXPEDIENTE, ReferrerImaging::ACTION_DENIED])->count());
    }

    public function test_encendido_ve_lo_suyo_por_cada_via_y_queda_en_la_bitacora(): void
    {
        $this->encender();
        $cuenta = $this->referente();
        $this->assertTrue($cuenta->can('ver-imagenes-referente'));
        $this->assertFalse($cuenta->can('ver-imagenes'), 'el permiso del personal no se amplía');

        $this->actingAs($cuenta)->getJson(route('referente.imagenes.info', $this->suyo1))->assertOk()
            ->assertJsonPath('uids', ['1.2.9.1'])
            ->assertJsonPath('patient_pacs_count', 2); // sus dos estudios del paciente, no el del otro médico
        $this->actingAs($cuenta)->get(route('referente.imagenes.ver', $this->suyo1))
            ->assertRedirect('/ohif/viewer?StudyInstanceUIDs=1.2.9.1');
        $this->actingAs($cuenta)->get(route('referente.imagenes.comparar', ['patient' => $this->suyo1->patient_id, 'uids' => '1.2.9.1,1.2.9.3']))
            ->assertRedirect();
        $this->actingAs($cuenta)->get(route('referente.imagenes.miniatura', PacsStudy::where('study_instance_uid', '1.2.9.1')->sole()))
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        // Expediente: solo sus estudios de ese paciente; el informe, solo donde hay uno aprobado.
        $this->actingAs($cuenta)->get(route('referente.imagenes.expediente', $this->suyo1->patient_id))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('PacsExpediente')
                ->where('entries', fn ($e) => collect($e)->pluck('uid')->sort()->values()->all() === ['1.2.9.1', '1.2.9.3'])
                ->where('entries', fn ($e) => collect($e)->firstWhere('uid', '1.2.9.1')['studies'][0]['report_url'] === route('studies.interpretations.pdf', $this->suyo1->id))
                ->where('entries', fn ($e) => collect($e)->firstWhere('uid', '1.2.9.3')['studies'][0]['report_url'] === null)
                ->where('canReview', false)
                ->where('compareBase', '/referente/imagenes/expediente/'.$this->suyo1->patient_id.'/abrir'));

        foreach (['qido', 'qido-series', 'qido-instancias', 'metadata', 'metadata-serie', 'wado-instancia', 'wado-cuadros', 'wado-bulk'] as $via) {
            $this->actingAs($cuenta)->get($this->viasDeImagen($this->suyo1, '1.2.9.1')[$via])->assertOk();
        }

        $this->assertSame(2, AuditLog::where('action', ReferrerImaging::ACTION_VIEW)->where('user_id', $cuenta->id)->count());
        $this->assertSame(1, AuditLog::where('action', ReferrerImaging::ACTION_EXPEDIENTE)->count());
        // DICOMweb: una línea por estudio y médico cada media hora, no una por cada cuadro.
        $dw = AuditLog::where('action', ReferrerImaging::ACTION_DICOMWEB)->get();
        $this->assertCount(1, $dw);
        $this->assertSame($this->suyo1->id, $dw->first()->study_id);
        $this->assertSame('1.2.9.1', $dw->first()->new_values['uid']);
        $this->assertSame(0, AuditLog::where('action', ReferrerImaging::ACTION_DENIED)->count());
    }

    public function test_encendido_da_403_en_estudios_de_otro_medico_por_cada_via(): void
    {
        $this->encender();
        $cuenta = $this->referente();

        // El estudio del otro médico, de otro paciente y del MISMO paciente que los suyos.
        foreach ([[$this->ajeno, '1.2.9.2'], [$this->ajenoMismoPaciente, '1.2.9.4']] as [$study, $uid]) {
            foreach ($this->viasDeImagen($study, $uid) as $via => $url) {
                if ($via === 'expediente' && $study->is($this->ajenoMismoPaciente)) {
                    continue; // ese paciente sí es suyo; abajo se prueba que el estudio ajeno no sale ahí
                }
                $this->actingAs($cuenta)->get($url, ['Accept' => 'application/json'])->assertStatus(403, "vía {$via} con {$uid}");
            }
        }

        // Peticiones directas a DICOMweb con identificadores ajenos o mezclados, y sin estudio (listar el PACS).
        $this->actingAs($cuenta)->getJson('/api/dicomweb/studies?StudyInstanceUID=1.2.9.1,1.2.9.2')->assertForbidden();
        $this->actingAs($cuenta)->getJson('/api/dicomweb/studies?PatientID='.$this->ajeno->patient_id)->assertForbidden();
        $this->actingAs($cuenta)->getJson('/api/dicomweb/studies')->assertForbidden();
        $this->actingAs($cuenta)->getJson('/api/dicomweb/studies?StudyInstanceUID=9.9.9.9')->assertForbidden(); // UID sin ligar
        // Comparativo en la página de su paciente colando el estudio del otro médico.
        $this->actingAs($cuenta)->get(route('referente.imagenes.comparar', ['patient' => $this->suyo1->patient_id, 'uids' => '1.2.9.1,1.2.9.4']))
            ->assertForbidden();
        // DICOM subido a un estudio ajeno de su misma sede, y el `launch` que extrae ZIP (ni el suyo).
        $this->actingAs($cuenta)->getJson('/api/dicomweb/studies?StudyInstanceUID=LOCAL-'.$this->localImage($this->ajeno)->id)->assertForbidden();
        $this->actingAs($cuenta)->getJson('/api/dicomweb/launch/'.$this->localImage($this->suyo1)->id)->assertForbidden();

        // Gateway nginx (authcheck): lo suyo sí, lo ajeno y el listado no.
        $this->actingAs($cuenta)->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies/1.2.9.1/metadata'])->assertOk();
        $this->actingAs($cuenta)->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies/1.2.9.2/metadata'])->assertForbidden();
        $this->actingAs($cuenta)->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies?PatientID=1'])->assertForbidden();

        // El estudio ajeno del mismo paciente no aparece en su expediente.
        $this->actingAs($cuenta)->get(route('referente.imagenes.expediente', $this->suyo1->patient_id))
            ->assertInertia(fn (Assert $page) => $page->where('entries', fn ($e) => ! collect($e)->pluck('uid')->contains('1.2.9.4')));

        $this->assertGreaterThan(0, AuditLog::where('action', ReferrerImaging::ACTION_DENIED)->where('user_id', $cuenta->id)->count());
        $this->assertSame(0, AuditLog::where('action', ReferrerImaging::ACTION_VIEW)->count());
    }

    public function test_sin_borradores_caja_ni_herramientas_de_escritura(): void
    {
        $this->encender();
        $cuenta = $this->referente();

        // Bandeja: el borrador de su estudio no viaja; el PDF de un estudio solo con borrador, 404.
        $this->actingAs($cuenta)->get('/procedimientos?start_date=&end_date=')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('studies', fn ($s) => collect($s)->firstWhere('id', $this->suyo2->id)['interpretations'] === [])
                ->where('auth.can.ver_imagenes_referente', true)
                ->where('auth.can.cobrar', false)->where('auth.can.ver_imagenes', false));
        $this->actingAs($cuenta)->get(route('studies.interpretations.pdf', $this->suyo2->id))->assertNotFound();
        $borrador = $this->suyo2->interpretations()->first();
        $this->actingAs($cuenta)->get(route('interpretations.pdf', $borrador->id))->assertForbidden();

        // Caja, operación y escritura sobre imágenes: 403 aunque el permiso esté encendido.
        foreach (['/main', '/corte', '/finances', '/patients', '/imagenes/revision'] as $url) {
            $this->actingAs($cuenta)->get($url)->assertForbidden();
        }
        foreach ([route('studies.dicom.pacs-uid', $this->suyo1), route('studies.dicom.pacs-prepare', $this->suyo1),
            route('studies.dicom.upload', $this->suyo1)] as $url) {
            $this->actingAs($cuenta)->post($url, ['study_instance_uid' => '1.2.9.2'])->assertForbidden();
        }
        $this->actingAs($cuenta)->post(route('interpretations.email', $this->suyo1->interpretations()->first()->id))->assertForbidden();
        $this->actingAs($cuenta)->put(route('settings.referrer-imaging'), ['enabled' => true])->assertForbidden();
        $this->actingAs($cuenta)->put(route('settings.users.referrer-imaging', $cuenta), ['revoked' => false])->assertForbidden();
        $this->assertSame(['1.2.9.1'], $this->suyo1->fresh()->pacsUids(), 'las ligas no cambian');
    }

    public function test_se_retira_por_medico_y_sin_ficha_no_ve_nada(): void
    {
        $this->encender();
        $retirado = $this->referente();
        $retirado->forceFill(['referrer_imaging_revoked_at' => now()])->save();
        $sinFicha = $this->referente();
        $sinFicha->forceFill(['doctor_id' => null])->save();
        $otroReferente = $this->referente($this->otro); // el otro médico sí conserva lo suyo

        foreach ([$retirado, $sinFicha] as $cuenta) {
            $this->assertFalse($cuenta->fresh()->can('ver-imagenes-referente'));
            foreach (['info', 'ver', 'expediente', 'qido', 'metadata', 'wado-cuadros'] as $via) {
                $this->actingAs($cuenta->fresh())->get($this->viasDeImagen($this->suyo1, '1.2.9.1')[$via], ['Accept' => 'application/json'])
                    ->assertStatus(403, "vía {$via}");
            }
        }
        $this->actingAs($otroReferente)->getJson('/api/dicomweb/studies/1.2.9.2/metadata')->assertOk();
        $this->actingAs($otroReferente)->getJson('/api/dicomweb/studies/1.2.9.1/metadata')->assertForbidden();
    }

    public function test_el_admin_enciende_y_retira_con_bitacora(): void
    {
        $admin = $this->staff(UserRole::ADMIN);
        $cuenta = $this->referente();

        $this->actingAs($admin)->get('/configuracion')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('referrerImaging.enabled', false)
                ->where('referrerImaging.users.0.doctor', 'Dr. Referente Ficticio')
                ->where('referrerImaging.users.0.revoked', false));

        $this->actingAs($admin)->put(route('settings.referrer-imaging'), ['enabled' => true])->assertRedirect();
        Setting::flushCache();
        $this->assertTrue(ReferrerImaging::centerEnabled());
        $this->assertTrue($cuenta->fresh()->can('ver-imagenes-referente'));

        $this->actingAs($admin)->put(route('settings.users.referrer-imaging', $cuenta), ['revoked' => true])->assertRedirect();
        $this->assertNotNull($cuenta->fresh()->referrer_imaging_revoked_at);
        $this->assertFalse($cuenta->fresh()->can('ver-imagenes-referente'));
        $this->actingAs($admin)->put(route('settings.users.referrer-imaging', $cuenta), ['revoked' => false])->assertRedirect();
        $this->assertTrue($cuenta->fresh()->can('ver-imagenes-referente'));

        // Solo a cuentas de médico referente; y solo el administrador.
        $this->actingAs($admin)->put(route('settings.users.referrer-imaging', $admin), ['revoked' => true])->assertStatus(422);
        $this->actingAs($this->staff(UserRole::ADMINISTRATIVO))->put(route('settings.referrer-imaging'), ['enabled' => false])->assertForbidden();
        $this->actingAs($this->staff(UserRole::MEDICO))->put(route('settings.users.referrer-imaging', $cuenta), ['revoked' => true])->assertForbidden();

        $this->assertSame(1, AuditLog::where('action', ReferrerImaging::ACTION_SETTING)->count());
        $this->assertSame(2, AuditLog::where('action', ReferrerImaging::ACTION_USER)->count());
    }

    public function test_cada_consulta_de_informe_queda_en_la_bitacora(): void
    {
        $cuenta = $this->referente();
        $this->actingAs($cuenta)->get('/procedimientos?start_date=&end_date=')->assertOk();
        $log = AuditLog::where('action', ReferrerImaging::ACTION_REPORTS)->sole();
        $this->assertSame([$this->suyo1->id], $log->new_values['study_ids']); // solo el aprobado, no el borrador
        $this->assertSame($this->mio->id, $log->new_values['doctor_id']);

        $this->actingAs($cuenta)->get(route('studies.interpretations.pdf', $this->suyo1->id))->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'INTERPRETATION_PDF_VIEW')->where('user_id', $cuenta->id)->count());
    }

    public function test_los_demas_puestos_no_cambian(): void
    {
        $this->encender();
        // La Dependencia no entra a las rutas del referente ni al proxy.
        $dependencia = $this->staff(UserRole::DEPENDENCIA);
        $dependencia->forceFill(['payer_id' => $this->payer->id])->save();
        $this->actingAs($dependencia)->getJson(route('referente.imagenes.info', $this->suyo1))->assertForbidden();
        $this->actingAs($dependencia)->getJson('/api/dicomweb/studies/1.2.9.1/metadata')->assertForbidden();
        // El personal sigue con su ruta y su regla; la del referente no es para ellos.
        $medico = $this->staff(UserRole::MEDICO);
        $this->assertFalse($medico->can('ver-imagenes-referente'));
        $this->actingAs($medico)->getJson(route('referente.imagenes.info', $this->suyo1))->assertForbidden();
        $this->actingAs($medico)->getJson('/imagenes/estudios/'.$this->ajeno->id)->assertOk();
        $this->actingAs($medico)->getJson('/api/dicomweb/studies/1.2.9.2/metadata')->assertOk();
        $this->actingAs($medico)->get('/pacs/authcheck', ['X-Original-URI' => '/dicom-web/studies/1.2.9.2/metadata'])->assertOk();
    }
}
