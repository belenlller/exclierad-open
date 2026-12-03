<?php

namespace Tests\Feature;

use App\Console\Commands\PacsLigar;
use App\Enums\StudyStatus;
use App\Models\PacsStudy;
use App\Models\PacsStudyLink;
use App\Models\Setting;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * `rad:pacs-ligar`: empareja los estudios de Orthanc (simulado) con los de la app por número de
 * expediente, nombre + fecha de nacimiento y nombre + fecha, con candados contra homónimos; lo dudoso va a
 * la bandeja. Idempotente y de solo lectura frente a Orthanc. Datos 100 % ficticios.
 */
class PacsLinkingTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private StudyType $rm;

    private StudyType $us;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('RM', 'Resonancia magnética de rodilla');
        $this->us = $this->studyTypeFor('US', 'Ultrasonido de abdomen');
    }

    private function ana(array $attrs = [])
    {
        return $this->patient($attrs + ['first_name' => 'Ana Lucía', 'paternal_last_name' => 'Gómez', 'maternal_last_name' => 'Ruiz', 'birth_date' => '1980-03-15']);
    }

    private function link(array $options = []): void
    {
        $this->artisan('rad:pacs-ligar', $options)->assertSuccessful();
    }

    public function test_liga_por_numero_de_expediente_y_fecha_y_fija_el_uid_principal(): void
    {
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.1', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA',
            'dob' => '19800315', 'date' => '20230510', 'modalities' => ['MR']]);

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::LINKED, $pacs->state);
        $this->assertSame('patient_id', $pacs->matched_by);
        $this->assertSame([$study->id], $pacs->studies->pluck('id')->all());
        $this->assertSame('1.2.826.0.1.1', $study->fresh()->pacs_study_uid);
        $this->assertSame(PacsStudyLink::AUTO, PacsStudyLink::sole()->status);
        $this->assertSame($this->orthancSeq, (int) Setting::get(PacsLigar::CURSOR_KEY));
    }

    public function test_es_idempotente_y_nunca_escribe_en_orthanc(): void
    {
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $id = $this->orthancStudy(['uid' => '1.2.826.0.1.2', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);

        $this->link();
        // El mismo estudio vuelve a quedar estable (Orthanc lo emite otra vez) y se corre desde cero.
        $this->orthancChanges[] = ['ChangeType' => 'StableStudy', 'ID' => $id, 'ResourceType' => 'Study', 'Seq' => ++$this->orthancSeq];
        $this->link();
        $this->link(['--todo' => true]);

        $this->assertSame(1, PacsStudy::count());
        $this->assertSame(1, PacsStudyLink::count());
        $this->assertSame('1.2.826.0.1.2', $study->fresh()->pacs_study_uid);
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() !== 'GET');
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('app-lectura:orthanc-secreto-de-prueba')));
    }

    public function test_id_con_error_de_dedo_se_liga_por_nombre_y_fecha_de_nacimiento(): void
    {
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.3', 'patient_id' => '999999', 'name' => 'GOMEZ RUIZ^ANA LUCIA',
            'dob' => '19800315', 'date' => '20230510']);

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::LINKED, $pacs->state);
        $this->assertSame('name_dob', $pacs->matched_by);
        $this->assertSame($study->id, $pacs->studies->sole()->id);
    }

    public function test_un_id_que_cae_en_el_expediente_de_otra_persona_va_a_revision_sin_ligar(): void
    {
        $ana = $this->ana();
        $otra = $this->patient(['first_name' => 'Beatriz', 'paternal_last_name' => 'Soto', 'maternal_last_name' => 'Lara', 'birth_date' => '1990-01-01']);
        $deOtra = $this->appStudy($otra, '2023-05-10', [$this->rm]);
        $deAna = $this->appStudy($ana, '2023-05-10', [$this->rm]);
        // Número de Beatriz, nombre de Ana y sin fecha de nacimiento: no se sabe cuál es.
        $this->orthancStudy(['uid' => '1.2.826.0.1.4', 'patient_id' => (string) $otra->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::REVIEW, $pacs->state);
        $this->assertSame(0, PacsStudyLink::count());
        $this->assertEqualsCanonicalizing([$deOtra->id, $deAna->id], $pacs->candidate_study_ids);
        $this->assertNull($deOtra->fresh()->pacs_study_uid);
        $this->assertNull($deAna->fresh()->pacs_study_uid);
    }

    public function test_solo_nombre_y_fecha_del_estudio_va_a_revision(): void
    {
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.5', 'patient_id' => '20230510_101500', 'name' => 'RUIZ GOMEZ ANA', 'date' => '20230510']);

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::REVIEW, $pacs->state);
        $this->assertSame('name_date', $pacs->matched_by);
        $this->assertSame($patient->id, $pacs->candidate_patient_id);
        $this->assertSame([$study->id], $pacs->candidate_study_ids);
        $this->assertSame(0, PacsStudyLink::count());
    }

    public function test_homonimos_el_mismo_dia_van_a_revision_con_los_dos(): void
    {
        $a = $this->ana();
        $b = $this->ana(['birth_date' => '1900-01-01']); // homónima sin fecha de nacimiento capturada
        $sa = $this->appStudy($a, '2023-05-10', [$this->rm]);
        $sb = $this->appStudy($b, '2023-05-10', [$this->us]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.6', 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);

        $this->link();

        $pacs = PacsStudy::sole();
        $this->assertSame(PacsStudy::REVIEW, $pacs->state);
        $this->assertEqualsCanonicalizing([$sa->id, $sb->id], $pacs->candidate_study_ids);
    }

    public function test_candado_fecha_de_nacimiento_contradictoria_descarta_al_homonimo(): void
    {
        $patient = $this->ana(['birth_date' => '1975-07-07']);
        $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.7', 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'dob' => '19800315', 'date' => '20230510']);

        $this->link();

        $this->assertSame(PacsStudy::UNMATCHED, PacsStudy::sole()->state);
        $this->assertSame(0, PacsStudyLink::count());
    }

    public function test_escoge_el_estudio_del_dia_por_modalidad(): void
    {
        $patient = $this->ana();
        $rm = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->appStudy($patient, '2023-05-10', [$this->us]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.8', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510', 'modalities' => ['MR', 'SR']]);

        $this->link();

        $this->assertSame([$rm->id], PacsStudy::sole()->studies->pluck('id')->all());
    }

    public function test_una_sesion_para_dos_servicios_se_liga_a_los_dos_y_la_descripcion_desempata(): void
    {
        $patient = $this->ana();
        $columna = $this->studyTypeFor('RM', 'Resonancia de columna lumbar');
        $rodilla = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $lumbar = $this->appStudy($patient, '2023-05-10', [$columna]);

        // Las series mencionan las dos regiones: una sola sesión DICOM para los dos servicios.
        $this->orthancStudy(['uid' => '1.2.826.0.1.9', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA',
            'date' => '20230510', 'series' => ['Knee T1 sag', 'L-Spine Lumbar T2']]);
        // Esta solo menciona la rodilla.
        $this->orthancStudy(['uid' => '1.2.826.0.1.10', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA',
            'date' => '20230510', 'description' => 'RODILLA DERECHA', 'series' => ['PD fat sat']]);

        $this->link();

        $both = PacsStudy::where('study_instance_uid', '1.2.826.0.1.9')->sole();
        $this->assertEqualsCanonicalizing([$rodilla->id, $lumbar->id], $both->studies->pluck('id')->all());
        $knee = PacsStudy::where('study_instance_uid', '1.2.826.0.1.10')->sole();
        $this->assertSame([$rodilla->id], $knee->studies->pluck('id')->all());
        // La rodilla queda con dos StudyInstanceUID; el principal es el más antiguo ligado.
        $this->assertSame(['1.2.826.0.1.9', '1.2.826.0.1.10'], $rodilla->fresh()->pacsUids());
    }

    public function test_paciente_con_estudio_en_otra_fecha_va_a_revision_y_sin_estudios_queda_sin_coincidencia(): void
    {
        $patient = $this->ana();
        $cerca = $this->appStudy($patient, '2023-05-12', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.11', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);
        $this->orthancStudy(['uid' => '1.2.826.0.1.12', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20200101']);

        $this->link();

        $near = PacsStudy::where('study_instance_uid', '1.2.826.0.1.11')->sole();
        $this->assertSame(PacsStudy::REVIEW, $near->state);
        $this->assertSame([$cerca->id], $near->candidate_study_ids);
        $far = PacsStudy::where('study_instance_uid', '1.2.826.0.1.12')->sole();
        $this->assertSame(PacsStudy::UNMATCHED, $far->state);
        $this->assertSame($patient->id, $far->candidate_patient_id);
    }

    public function test_reintenta_lo_pendiente_cuando_el_estudio_se_registra_despues(): void
    {
        $patient = $this->ana();
        $today = now()->format('Ymd');
        $this->orthancStudy(['uid' => '1.2.826.0.1.13', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => $today]);

        $this->link();
        $this->assertSame(PacsStudy::UNMATCHED, PacsStudy::sole()->state);

        // Recepción registra el estudio después de que llegaron las imágenes: sin cambios nuevos en Orthanc.
        $study = $this->appStudy($patient, now()->toDateString(), [$this->rm]);
        $this->link();

        $this->assertSame(PacsStudy::LINKED, PacsStudy::sole()->state);
        $this->assertSame('1.2.826.0.1.13', $study->fresh()->pacs_study_uid);
    }

    public function test_si_orthanc_se_reindexa_el_cursor_vuelve_a_empezar(): void
    {
        $patient = $this->ana();
        $study = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        Setting::set(PacsLigar::CURSOR_KEY, 50000); // cursor del índice anterior
        $this->orthancStudy(['uid' => '1.2.826.0.1.14', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);

        $this->artisan('rad:pacs-ligar')->expectsOutputToContain('volvió a empezar')->assertSuccessful();

        $this->assertSame('1.2.826.0.1.14', $study->fresh()->pacs_study_uid);
        $this->assertSame($this->orthancSeq, (int) Setting::get(PacsLigar::CURSOR_KEY));
    }

    public function test_reindexado_con_mas_cambios_que_el_cursor_se_detecta_por_la_huella(): void
    {
        $patient = $this->ana();
        $first = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.18', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);
        $this->link();
        $this->assertSame(2, (int) Setting::get(PacsLigar::CURSOR_KEY));

        // Índice nuevo: el registro empieza otra vez en 1 con otros cambios y ya pasó el cursor viejo.
        $second = $this->appStudy($patient, '2023-06-01', [$this->rm]);
        $this->orthancStudies = [];
        $this->orthancChanges = [];
        $this->orthancSeq = 0;
        $this->orthancStudy(['uid' => '1.2.826.0.1.19', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230601']);
        $this->orthancStudy(['uid' => '1.2.826.0.1.18', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);

        $this->artisan('rad:pacs-ligar')->expectsOutputToContain('volvió a empezar')->assertSuccessful();

        $this->assertSame('1.2.826.0.1.19', $second->fresh()->pacs_study_uid);
        $this->assertSame('1.2.826.0.1.18', $first->fresh()->pacs_study_uid);
        $this->assertSame(2, PacsStudy::count());
    }

    public function test_cancelados_solo_si_no_hay_otro_y_vinculacion_manual_se_respeta(): void
    {
        $patient = $this->ana();
        $cancelado = $this->appStudy($patient, '2023-05-10', [$this->rm], ['status' => StudyStatus::CANCELADO]);
        $vigente = $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $manual = $this->appStudy($patient, '2023-05-10', [$this->us], ['pacs_study_uid' => '1.2.999.1']);
        $this->orthancStudy(['uid' => '1.2.826.0.1.15', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510', 'modalities' => ['MR']]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.16', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510', 'modalities' => ['US']]);

        $this->link();

        $this->assertSame([$vigente->id], PacsStudy::where('study_instance_uid', '1.2.826.0.1.15')->sole()->studies->pluck('id')->all());
        $this->assertNull($cancelado->fresh()->pacs_study_uid);
        // El UID vinculado a mano (fuera del índice) sigue de principal; el ligado se suma.
        $this->assertSame(['1.2.999.1', '1.2.826.0.1.16'], $manual->fresh()->pacsUids());
    }

    public function test_sin_pacs_configurado_no_hace_nada(): void
    {
        config(['services.pacs.password' => null]);

        $this->artisan('rad:pacs-ligar')->expectsOutputToContain('sin configurar')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(0, PacsStudy::count());
    }

    public function test_la_salida_son_conteos_sin_datos_de_pacientes(): void
    {
        $patient = $this->ana();
        $this->appStudy($patient, '2023-05-10', [$this->rm]);
        $this->orthancStudy(['uid' => '1.2.826.0.1.17', 'patient_id' => (string) $patient->id, 'name' => 'GOMEZ RUIZ^ANA LUCIA', 'date' => '20230510']);

        $this->artisan('rad:pacs-ligar')
            ->expectsOutputToContain('linked_patient_id=1')
            ->doesntExpectOutputToContain('GOMEZ')
            ->doesntExpectOutputToContain('1.2.826.0.1.17')
            ->assertSuccessful();
    }
}
