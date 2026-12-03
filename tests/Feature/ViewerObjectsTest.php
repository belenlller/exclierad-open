<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Interpretation;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Objetos del visor (IHE CPI y KIN) con DCMTK de verdad: el GSPS y el KO se crean con xml2dcm, se validan con
 * dcmpschk y dsrdump, se suben a un Orthanc simulado con el usuario de escritura y se releen con dcm2json. La
 * película se imprime contra un `dcmprscp` local en un puerto alto. Sin DCMTK instalado, estas pruebas se saltan.
 * Datos ficticios.
 */
class ViewerObjectsTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    private const STUDY = '1.2.826.0.1.3680043.10.1999.77.1';

    private const SERIES = '1.2.826.0.1.3680043.10.1999.77.2';

    private const SOP = '1.2.826.0.1.3680043.10.1999.77.3';

    private const CT = '1.2.840.10008.5.1.4.1.1.2';

    /** @var array<string, string> objetos subidos al Orthanc simulado, por id */
    private array $stored = [];

    /** @var list<array{user: string, path: string}> */
    private array $writes = [];

    /** Paciente y médico tal como los devuelve el Orthanc simulado (ficticios). */
    private string $pacsPatientName = 'PRUEBA^FANTOMA';

    private string $pacsReferring = '';

    private Study $study;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        config([
            'viewer.dcmtk_bin' => is_executable('/opt/homebrew/bin/xml2dcm') ? '/opt/homebrew/bin' : '/usr/bin',
            'services.pacs.base_url' => 'http://127.0.0.1:8042',
            'services.pacs.user' => 'app-lectura',
            'services.pacs.password' => 'lectura-de-prueba',
            'viewer.pacs_write.user' => 'visor-escritura',
            'viewer.pacs_write.password' => 'escritura-de-prueba',
            'viewer.local_objects_path' => storage_path('framework/testing/viewer-objects'),
            'viewer.print.ae_title' => '',
            'viewer.print.host' => '',
            'viewer.print.port' => 0,
        ]);
        Http::fake(fn (HttpRequest $r) => $this->orthanc($r));
        $patient = $this->patient(['first_name' => 'Fantoma', 'paternal_last_name' => 'Prueba']);
        $this->study = $this->study($patient, ['pacs_study_uid' => self::STUDY, 'study_date' => '2026-11-01']);
    }

    private function needsDcmtk(string ...$tools): void
    {
        foreach ($tools ?: ['xml2dcm', 'dcmpschk', 'dsrdump', 'dcm2json'] as $t) {
            if (! is_executable(config('viewer.dcmtk_bin').'/'.$t)) {
                $this->markTestSkipped("DCMTK no está instalado ({$t}).");
            }
        }
    }

    /** Copia temporal de un objeto que recibió el Orthanc simulado, para revisarlo con DCMTK. */
    private function tempDicom(string $bytes): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'visor-');
        file_put_contents($file, $bytes);

        return $file;
    }

    /** Orthanc simulado: búsqueda del estudio, alta de instancias (solo con el usuario de escritura) y lectura. */
    private function orthanc(HttpRequest $r)
    {
        $path = parse_url($r->url(), PHP_URL_PATH);
        $user = base64_decode(substr((string) ($r->header('Authorization')[0] ?? ''), 6));
        $user = explode(':', $user)[0];
        if ($r->method() === 'POST' && $path === '/instances') {
            $this->writes[] = ['user' => $user, 'path' => $path];
            if ($user !== 'visor-escritura') {
                return Http::response('Forbidden', 403);
            }
            $id = sprintf('%08x-%08x-%08x-%08x-%08x', count($this->stored) + 1, 2, 3, 4, 5);
            $this->stored[$id] = $r->body();

            return Http::response(['ID' => $id, 'Status' => 'Success'], 200);
        }
        if ($r->method() === 'POST' && $path === '/tools/find') {
            $q = $r->data();
            if (($q['Level'] ?? '') === 'Study') {
                return Http::response([[
                    'ID' => 'estudio-1',
                    'MainDicomTags' => ['StudyDate' => '20261101', 'StudyTime' => '101500', 'AccessionNumber' => 'ACC-77', 'StudyID' => '77', 'StudyDescription' => 'TC DE TORAX', 'ReferringPhysicianName' => $this->pacsReferring],
                    'PatientMainDicomTags' => ['PatientName' => $this->pacsPatientName, 'PatientID' => 'FANT-77', 'PatientBirthDate' => '19700101', 'PatientSex' => 'O'],
                ]]);
            }
            if (($q['Level'] ?? '') === 'Series') {
                $mod = $q['Query']['Modality'] ?? '';
                $ids = array_keys(array_filter($this->stored, fn ($b) => str_contains($b, $mod === 'PR' ? '1.2.840.10008.5.1.4.1.1.11.1' : '1.2.840.10008.5.1.4.1.1.88.59')));

                return Http::response($ids ? [['ID' => 'serie-'.$mod, 'Instances' => $ids]] : []);
            }
            if (($q['Level'] ?? '') === 'Instance') {
                return Http::response(($q['Query']['SOPInstanceUID'] ?? '') === self::SOP ? ['0000000a-0000000b-0000000c-0000000d-0000000e'] : []);
            }
        }
        if ($r->method() === 'GET' && preg_match('#^/instances/([0-9a-f-]+)/file$#', (string) $path, $m)) {
            if ($m[1] === '0000000a-0000000b-0000000c-0000000d-0000000e') {
                return Http::response(str_repeat("\0", 128).'DICM-imagen-original-ficticia', 200, ['Content-Type' => 'application/dicom']);
            }

            return isset($this->stored[$m[1]]) ? Http::response($this->stored[$m[1]], 200) : Http::response('', 404);
        }

        return Http::response('No permitido en la prueba', 405);
    }

    private function gspsPayload(): array
    {
        $img = ['series' => self::SERIES, 'sop' => self::SOP, 'sopClass' => self::CT, 'rows' => 256, 'columns' => 256, 'pixel_spacing' => [1.2, 1.2]];

        return [
            'study_uid' => self::STUDY,
            'label' => 'Nódulo pulmonar',
            'images' => [$img],
            'voi' => ['window' => 1500, 'center' => -600],
            'modality_lut' => ['slope' => 1, 'intercept' => -1024, 'type' => 'HU'],
            'annotations' => [
                ['tool' => 'EllipticalROI', 'sop' => self::SOP, 'points' => [[173, 137], [173, 103], [156, 120], [190, 120]], 'style' => ['color' => '#ff3030', 'lineWidth' => 3, 'fontSize' => 22, 'fontFamily' => 'Menlo, Consolas, monospace']],
                ['tool' => 'ArrowAnnotate', 'sop' => self::SOP, 'points' => [[160, 110], [200, 80]], 'text' => 'Nódulo', 'style' => ['color' => '#30c0ff', 'fontSize' => 24, 'textOnly' => true]],
                ['tool' => 'RectangleROI', 'sop' => self::SOP, 'points' => [[20, 20], [60, 20], [20, 40], [60, 40]]],
                ['tool' => 'PlanarFreehandROI', 'sop' => self::SOP, 'points' => [[1, 1], [2, 2]], 'polyline' => [[100, 100], [120, 100], [120, 130], [100, 125]]],
                ['tool' => 'Length', 'sop' => self::SOP, 'points' => [[10, 10], [50, 50]]],
                ['tool' => 'CircleROI', 'sop' => self::SOP, 'points' => [[80, 80], [90, 80]]],
            ],
        ];
    }

    public function test_el_gsps_se_valida_con_dcmtk_se_sube_con_el_usuario_de_escritura_y_se_relee_igual(): void
    {
        $this->needsDcmtk();
        $this->actingAs($this->staff(UserRole::MEDICO));

        $this->postJson('/api/viewer/presentation-states', $this->gspsPayload())
            ->assertCreated()
            ->assertJsonPath('stored_in', 'pacs')
            ->assertJsonPath('validation', 'dcmpschk: Test passed');

        // Solo un POST al PACS, y con el usuario de escritura, nunca con el de lectura.
        $this->assertSame([['user' => 'visor-escritura', 'path' => '/instances']], $this->writes);
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_PR_STORED', 'study_id' => $this->study->id]);

        $objects = $this->getJson('/api/viewer/objects?study='.self::STUDY)->assertOk()->json('objects');
        $this->assertCount(1, $objects);
        $pr = $objects[0];
        $this->assertSame('PR', $pr['type']);
        $this->assertSame('NODULO PULMONAR', $pr['label']);
        $this->assertEqualsWithDelta(1500, $pr['voi']['window'], 0.01);
        $byTool = collect($pr['graphics'])->keyBy('tool');
        $this->assertSame([[173, 137], [173, 103], [156, 120], [190, 120]], $byTool['EllipticalROI']['points']);
        $this->assertSame('#ff3030', $byTool['EllipticalROI']['style']['color']);
        $this->assertEquals(3, $byTool['EllipticalROI']['style']['lineWidth']);
        $this->assertSame(22, $byTool['EllipticalROI']['style']['fontSize']);
        $this->assertSame('Nódulo', $byTool['ArrowAnnotate']['text']);
        $this->assertSame([[160, 110], [200, 80]], $byTool['ArrowAnnotate']['points']);
        $this->assertTrue($byTool['ArrowAnnotate']['style']['textOnly']);
        $this->assertSame([[20, 20], [60, 20], [20, 40], [60, 40]], $byTool['RectangleROI']['points']);
        $this->assertCount(4, $byTool['PlanarFreehandROI']['polyline']);
        $this->assertSame([[10, 10], [50, 50]], $byTool['Length']['points']);
        $this->assertSame([[80, 80], [90, 80]], $byTool['CircleROI']['points']);
        $this->assertSame(self::SOP, $byTool['Length']['images'][0]['sop']);
    }

    /**
     * M-001: el nombre llega del PACS en mayúsculas con acento, ñ y diéresis (así lo publica la worklist del RIS) y el
     * autor también los lleva. El GSPS se guarda, pasa dcmpschk y declara ISO_IR 100 con los bytes en Latin-1; lo que
     * no cabe en Latin-1 se translitera en vez de quedar como «&#8805;». Nombres ficticios.
     */
    public function test_el_gsps_se_guarda_con_nombre_de_paciente_con_acentos_enie_y_dieresis(): void
    {
        $this->needsDcmtk('xml2dcm', 'dcmpschk', 'dcm2json');
        $this->pacsPatientName = 'NÚÑEZ ARGÜELLES^JESÚS';
        $this->pacsReferring = 'ÁLVAREZ ÍÑIGUEZ^ÓSCAR';
        $medico = $this->staff(UserRole::MEDICO);
        $medico->forceFill(['name' => 'Ángela Muñoz Güemes'])->save();
        $this->actingAs($medico);
        $payload = $this->gspsPayload();
        $payload['label'] = 'Nódulo ÚNICO';
        $payload['annotations'][1]['text'] = 'NÓDULO ÚNICO ≥ 5 mm → control';

        $this->postJson('/api/viewer/presentation-states', $payload)
            ->assertCreated()
            ->assertJsonPath('validation', 'dcmpschk: Test passed');

        // Lo declarado y lo escrito coinciden: ISO_IR 100 con los bytes en Latin-1, ni UTF-8 ni referencias «&#...;».
        $this->assertCount(1, $this->stored);
        $body = (string) array_values($this->stored)[0];
        $this->assertStringContainsString('ISO_IR 100', $body);
        $this->assertStringNotContainsString('ISO_IR 192', $body);
        $this->assertStringContainsString(mb_convert_encoding('NÚÑEZ ARGÜELLES^JESÚS', 'ISO-8859-1', 'UTF-8'), $body);
        $this->assertStringNotContainsString('NÚÑEZ', $body);
        $this->assertStringNotContainsString('&#', $body);

        // Lo que quedó en el PACS se revalida aparte con dcmpschk; dcmdump muestra la declaración tal cual y dcm2json
        // (que convierte a UTF-8 según esa declaración) devuelve los nombres intactos.
        $file = $this->tempDicom($body);
        $check = new Process([config('viewer.dcmtk_bin').'/dcmpschk', $file]);
        $check->run();
        $this->assertStringContainsString('Test passed', $check->getOutput().$check->getErrorOutput());
        $dump = (new Process([config('viewer.dcmtk_bin').'/dcmdump', '+P', '0008,0005', $file]))->mustRun()->getOutput();
        $this->assertStringContainsString('(0008,0005) CS [ISO_IR 100]', $dump);
        $ds = json_decode((new Process([config('viewer.dcmtk_bin').'/dcm2json', $file]))->mustRun()->getOutput(), true);
        @unlink($file);
        $this->assertSame('NÚÑEZ ARGÜELLES^JESÚS', $ds['00100010']['Value'][0]['Alphabetic']);
        $this->assertSame('ÁLVAREZ ÍÑIGUEZ^ÓSCAR', $ds['00080090']['Value'][0]['Alphabetic']);
        $this->assertSame('Ángela Muñoz Güemes', $ds['00700084']['Value'][0]['Alphabetic']);
        $this->assertSame('Nódulo ÚNICO', $ds['00700081']['Value'][0]);

        $pr = $this->getJson('/api/viewer/objects?study='.self::STUDY)->assertOk()->json('objects.0');
        $this->assertSame('NODULO UNICO', $pr['label']);
        $this->assertSame('NÓDULO ÚNICO >= 5 mm -> control', collect($pr['graphics'])->firstWhere('tool', 'ArrowAnnotate')['text']);
    }

    /**
     * Un estudio de fuera cuyo nombre no cabe en Latin-1: el GSPS declara ISO_IR 192 y copia el nombre sin tocarlo.
     * «Ż» (C5 BB en UTF-8) pasa dcmpschk; con «Ł» o «Ś» (C5 81, C5 9A) DCMTK 3.7 lo rechaza porque lee UTF-8 como
     * Latin-1. Ese es el riesgo que queda (docs/DICOM_CONFORMANCE_STATEMENT.md, sección 5). Nombre ficticio.
     */
    public function test_si_el_nombre_no_cabe_en_latin1_el_gsps_declara_utf8_y_no_lo_altera(): void
    {
        $this->needsDcmtk('xml2dcm', 'dcmpschk', 'dcmdump');
        $this->pacsPatientName = 'ŻAK^OLGA';
        $this->actingAs($this->staff(UserRole::MEDICO));

        $this->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertCreated();

        $file = $this->tempDicom((string) array_values($this->stored)[0]);
        $dump = (new Process([config('viewer.dcmtk_bin').'/dcmdump', '+P', '0008,0005', '+P', '0010,0010', $file]))->mustRun()->getOutput();
        @unlink($file);
        $this->assertStringContainsString('(0008,0005) CS [ISO_IR 192]', $dump);
        $this->assertStringContainsString('(0010,0010) PN [ŻAK^OLGA]', $dump);
    }

    /** Si dcmpschk rechaza el objeto, la respuesta no lleva su salida ni el nombre del paciente, y la bitácora tampoco. */
    public function test_si_dcmpschk_rechaza_el_gsps_el_mensaje_es_llano_y_sin_datos_del_paciente(): void
    {
        $this->needsDcmtk('xml2dcm');
        $this->pacsPatientName = 'NÚÑEZ ARGÜELLES^JESÚS';
        // Carpeta de DCMTK de la prueba: xml2dcm de verdad y un dcmpschk que rechaza como lo hace el real.
        $bin = storage_path('framework/testing/dcmtk-rechazo-'.uniqid());
        mkdir($bin, 0755, true);
        symlink(config('viewer.dcmtk_bin').'/xml2dcm', $bin.'/xml2dcm');
        file_put_contents($bin.'/dcmpschk', "#!/bin/sh\ncat <<'FIN'\n".implode("\n", [
            'W: Testing: objeto.dcm',
            'E: Error: Attribute value does not conform to data type definition.',
            'E:    Affected attribute: PatientName (0010,0010), Type PN',
            'E:    Attribute value   : [NÚÑEZ ARGÜELLES^JESÚS]',
            'W: Test failed - one or more errors.',
        ])."\nFIN\n");
        chmod($bin.'/dcmpschk', 0755);
        config(['viewer.dcmtk_bin' => $bin]);
        Log::spy();
        $this->actingAs($this->staff(UserRole::MEDICO));

        try {
            $message = $this->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertStatus(422)->json('message');
        } finally {
            File::deleteDirectory($bin);
        }

        $this->assertSame('El estado de presentación no pasó la validación de formato DICOM y no se guardó.', $message);
        $this->assertSame([], $this->writes);
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $msg, array $context) {
            $all = $msg.serialize($context);

            return $context['charset'] === 'ISO_IR 100'
                && in_array('Affected attribute: PatientName (0010,0010), Type PN', $context['errores'], true)
                && ! str_contains($all, 'NÚÑEZ') && ! str_contains($all, 'Attribute value   :');
        });
    }

    /** M-001, punto 3: el aviso de guardado fallido del visor (tests/js/visor-guardado.test.mjs). Sin Node, se salta. */
    public function test_el_aviso_de_guardado_fallido_del_visor_pasa_sus_pruebas_de_node(): void
    {
        $node = (new ExecutableFinder)->find('node', null, ['/opt/homebrew/bin', '/usr/local/bin', getenv('HOME').'/.local/bin']);
        if ($node === null) {
            $this->markTestSkipped('Node no está instalado en este equipo.');
        }
        $p = new Process([$node, '--test', '--test-reporter=tap', base_path('tests/js/visor-guardado.test.mjs')], base_path());
        $p->setTimeout(120);
        $p->run();

        $this->assertSame(0, $p->getExitCode(), $p->getOutput().$p->getErrorOutput());
        $this->assertMatchesRegularExpression('/# fail 0/', $p->getOutput());
        $this->assertMatchesRegularExpression('/# pass [1-9]/', $p->getOutput());
    }

    public function test_el_ko_se_valida_con_dsrdump_y_se_relee_con_su_nota(): void
    {
        $this->needsDcmtk();
        $this->actingAs($this->staff(UserRole::MEDICO));

        $this->postJson('/api/viewer/key-objects', [
            'study_uid' => self::STUDY,
            'description' => 'Nódulo de 40 mm (ficticio)',
            'images' => [['series' => self::SERIES, 'sop' => self::SOP, 'sopClass' => self::CT]],
        ])->assertCreated()->assertJsonPath('stored_in', 'pacs');
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_KO_STORED']);

        $ko = collect($this->getJson('/api/viewer/objects?study='.self::STUDY)->json('objects'))->firstWhere('type', 'KO');
        $this->assertSame('Of Interest', $ko['title']);
        $this->assertSame('Nódulo de 40 mm (ficticio)', $ko['description']);
        $this->assertSame(self::SOP, $ko['images'][0]['sop']);
        $this->assertSame(self::SERIES, $ko['images'][0]['series']);
    }

    public function test_sin_usuario_de_escritura_el_visor_no_toca_el_pacs_y_lo_dice(): void
    {
        $this->needsDcmtk();
        config(['viewer.pacs_write.password' => null]);
        $this->actingAs($this->staff(UserRole::MEDICO));

        $this->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertStatus(503)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'PACS_ORTHANC_WRITE_PASSWORD'));
        $this->assertSame([], $this->writes);
    }

    public function test_permisos_escribir_pide_interpretar_leer_pide_ver_imagenes_y_la_sede(): void
    {
        // El técnico ve imágenes de su sede pero no firma: no guarda GSPS ni KO.
        $this->actingAs($this->staff(UserRole::TECNICO));
        $this->getJson('/api/viewer/objects?study='.self::STUDY)->assertOk();
        $this->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertForbidden();
        $this->postJson('/api/viewer/key-objects', ['study_uid' => self::STUDY, 'images' => [['series' => self::SERIES, 'sop' => self::SOP, 'sopClass' => self::CT]]])->assertForbidden();

        // El médico referente no tiene ver-imagenes.
        $this->actingAs($this->staff(UserRole::DOCTOR));
        $this->getJson('/api/viewer/objects?study='.self::STUDY)->assertForbidden();
        $this->getJson('/api/viewer/report?study='.self::STUDY)->assertForbidden();

        // Recepción de otra sede no abre el estudio.
        $otra = Branch::create(['name' => 'Sucursal Norte']);
        $recep = $this->staff(UserRole::RECEPCION);
        $recep->forceFill(['branch_id' => $otra->id])->save();
        $this->actingAs($recep);
        $this->getJson('/api/viewer/objects?study='.self::STUDY)->assertForbidden();

        // UID inválido: 404 sin tocar nada.
        $this->actingAs($this->staff(UserRole::MEDICO));
        $this->getJson('/api/viewer/objects?study=1.2.abc')->assertNotFound();
        $this->assertSame([], $this->writes);
    }

    public function test_el_informe_firmado_se_ve_en_el_visor_y_el_borrador_solo_con_ver_interpretaciones(): void
    {
        $author = $this->staff(UserRole::MEDICO);
        Interpretation::create([
            'study_id' => $this->study->id, 'study_type_id' => $this->studyType->id, 'user_id' => $author->id,
            'text' => '<p>Nódulo sólido de 40 mm.</p><p>Resto sin alteraciones (ficticio).</p>', 'impresion' => 'Nódulo pulmonar.',
            'is_current' => true, 'version' => 1, 'status' => StudyStatus::APROBADO->value, 'approved_at' => now(), 'approved_by' => $author->id,
        ]);

        $this->actingAs($this->staff(UserRole::RECEPCION));
        $this->getJson('/api/viewer/report?study='.self::STUDY)->assertOk()
            ->assertJsonPath('reports.0.text', "Nódulo sólido de 40 mm.\nResto sin alteraciones (ficticio).")
            ->assertJsonPath('reports.0.status_label', 'Firmado');
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_REPORT_VIEW']);

        Interpretation::query()->update(['status' => StudyStatus::EN_PROCESO->value, 'approved_at' => null]);
        $this->getJson('/api/viewer/report?study='.self::STUDY)->assertOk()->assertJsonCount(0, 'reports');
        $this->actingAs($this->staff(UserRole::MEDICO));
        $this->getJson('/api/viewer/report?study='.self::STUDY)->assertOk()->assertJsonPath('reports.0.status_label', 'Borrador sin firma');
    }

    public function test_previos_del_mismo_paciente_por_fecha_y_modalidad(): void
    {
        $patient = $this->study->patient;
        PacsStudy::create(['orthanc_id' => 'o-1', 'study_instance_uid' => self::STUDY, 'study_date' => '2026-11-01', 'modalities' => 'CT', 'state' => 'linked']);
        foreach ([['1.2.826.0.1.3680043.10.1999.77.10', '2025-11-01', 'CT'], ['1.2.826.0.1.3680043.10.1999.77.11', '2024-05-01', 'MR'], ['1.2.826.0.1.3680043.10.1999.77.12', '2027-01-01', 'CT']] as [$uid, $date, $mod]) {
            PacsStudy::create(['orthanc_id' => 'o-'.$uid, 'study_instance_uid' => $uid, 'study_date' => $date, 'modalities' => $mod, 'state' => 'linked', 'description' => 'Previo '.$mod]);
            $this->study($patient, ['pacs_study_uid' => $uid, 'study_date' => $date]);
        }
        $this->actingAs($this->staff(UserRole::MEDICO));

        $this->getJson('/api/viewer/priors?study='.self::STUDY.'&same_modality=1&max=3')->assertOk()
            ->assertJsonCount(1, 'priors')
            ->assertJsonPath('priors.0.study_uid', '1.2.826.0.1.3680043.10.1999.77.10')
            ->assertJsonPath('same_modality_ct', true);
        $this->getJson('/api/viewer/priors?study='.self::STUDY.'&same_modality=0&max=3')->assertOk()
            ->assertJsonCount(2, 'priors')
            ->assertJsonPath('priors.1.modality', 'MR');
    }

    public function test_el_original_se_descarga_con_bitacora(): void
    {
        $this->actingAs($this->staff(UserRole::MEDICO));
        $resp = $this->get('/api/viewer/original/'.self::STUDY.'/'.self::SERIES.'/'.self::SOP)->assertOk();
        $this->assertSame('application/dicom', $resp->headers->get('Content-Type'));
        $this->assertStringContainsString('DICM-imagen-original-ficticia', $resp->streamedContent());
        $this->assertDatabaseHas('audit_log', ['action' => 'PACS_ORIGINAL_DOWNLOAD']);
        $this->get('/api/viewer/original/'.self::STUDY.'/'.self::SERIES.'/1.2.3.4')->assertNotFound();
    }

    public function test_imagen_digitalizada_y_serie_reformateada_se_guardan_como_captura_secundaria(): void
    {
        $this->needsDcmtk('xml2dcm');
        $this->actingAs($this->staff(UserRole::TECNICO));
        $this->postJson('/api/viewer/secondary-captures', ['study_uid' => self::STUDY, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()]])
            ->assertCreated()->assertJsonPath('images', 1)->assertJsonPath('stored_in', 'pacs');
        $this->postJson('/api/viewer/secondary-captures', ['study_uid' => self::STUDY, 'kind' => 'reformat', 'description' => 'REFORMATEO 3 X 2 MM', 'images' => [$this->jpegDataUrl(), $this->jpegDataUrl(), $this->jpegDataUrl()]])
            ->assertCreated()->assertJsonPath('images', 3);
        $this->assertCount(4, $this->writes);
        $this->assertSame(['visor-escritura'], array_values(array_unique(array_column($this->writes, 'user'))));
        // Cada objeto subido es una captura secundaria con el paciente y el estudio del PACS.
        foreach ($this->stored as $bytes) {
            $this->assertStringContainsString('1.2.840.10008.5.1.4.1.1.7', $bytes);
            $this->assertStringContainsString(self::STUDY, $bytes);
            $this->assertStringContainsString('FANT-77', $bytes);
        }
        $this->assertSame(2, AuditLog::where('action', 'PACS_SC_STORED')->count());

        $this->actingAs($this->staff(UserRole::RECEPCION));
        $this->postJson('/api/viewer/secondary-captures', ['study_uid' => self::STUDY, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()]])->assertForbidden();
    }

    /** Revisión de seguridad 2.0, B2: lo que guarda el visor tiene cuota diaria por persona y por instalación. */
    public function test_b2_cuota_diaria_del_visor_por_persona_y_por_instalacion(): void
    {
        $this->needsDcmtk('xml2dcm', 'dcmpschk');
        config(['medios.quota.viewer_user_mb_day' => 1, 'medios.quota.viewer_total_mb_day' => 1]);
        $medico = $this->staff(UserRole::MEDICO);
        $this->actingAs($medico)->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertCreated();
        $written = count($this->writes);

        // Lo que falta del día no alcanza: ni se escribe en el PACS.
        \Illuminate\Support\Facades\RateLimiter::increment('visor-bytes:'.now()->format('Ymd').':u'.$medico->id, 86400, 1024 * 1024);
        $this->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertStatus(429)
            ->assertJsonPath('message', 'Ya guardaste desde el visor lo permitido por hoy.');
        // Otra persona: su cuota está libre, la de la instalación ya no.
        $otra = $this->staff(UserRole::MEDICO);
        $this->actingAs($otra)->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertCreated();
        $written = count($this->writes);
        \Illuminate\Support\Facades\RateLimiter::increment('visor-bytes:'.now()->format('Ymd').':total', 86400, 1024 * 1024);
        $this->actingAs($otra)->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertStatus(429)
            ->assertJsonPath('message', 'El servidor ya guardó desde el visor lo permitido por hoy; intenta mañana.');
        $this->assertCount($written, $this->writes);

        // Al día siguiente vuelve a haber cuota.
        $this->travel(1)->days();
        $this->actingAs($medico)->postJson('/api/viewer/presentation-states', $this->gspsPayload())->assertCreated();
    }

    /** Modo demostración: las capturas (lo más pesado del visor) se pueden apagar para los visitantes (DEMO_PUBLICO_CAPTURAS=false). */
    public function test_demo_publico_apaga_las_capturas_de_las_cuentas_demo(): void
    {
        $this->needsDcmtk('xml2dcm');
        config(['demo.publico' => true, 'demo.publico_limites.viewer_captures' => false]);
        $demo = $this->staff(UserRole::TECNICO);
        $demo->forceFill(['is_demo' => true])->save();
        $this->actingAs($demo)->postJson('/api/viewer/secondary-captures', ['study_uid' => self::STUDY, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()]])
            ->assertForbidden()->assertJsonPath('message', 'Las capturas del visor no se guardan en este demo.');
        $this->assertSame([], $this->writes);
        // Una cuenta normal fuera de DEMO_PUBLICO_ADMINS tampoco; un administrador real de la instalación, sí.
        $normal = $this->staff(UserRole::TECNICO);
        $this->actingAs($normal)->postJson('/api/viewer/secondary-captures', ['study_uid' => self::STUDY, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()]])
            ->assertForbidden();
        $normal->forceFill(['username' => 'tecnico.real'])->save();
        config(['demo.publico_admins' => ['tecnico.real']]);
        $this->actingAs($normal)->postJson('/api/viewer/secondary-captures', ['study_uid' => self::STUDY, 'kind' => 'digitized', 'images' => [$this->jpegDataUrl()]])
            ->assertCreated();
    }

    public function test_pelicula_sin_impresora_lo_dice(): void
    {
        $this->actingAs($this->staff(UserRole::TECNICO));
        $this->postJson('/api/viewer/film', ['study_uid' => self::STUDY, 'images' => [$this->jpegDataUrl()], 'rows' => 1, 'columns' => 1, 'film_size' => '14INX17IN'])
            ->assertStatus(503);
        $this->actingAs($this->staff(UserRole::RECEPCION));
        $this->postJson('/api/viewer/film', ['study_uid' => self::STUDY, 'images' => [$this->jpegDataUrl()], 'rows' => 1, 'columns' => 1, 'film_size' => '14INX17IN'])
            ->assertForbidden();
    }

    /** Impresión DICOM de verdad: dcmprscp de DCMTK escucha en un puerto alto y recibe la sesión de película. */
    public function test_pelicula_se_imprime_en_una_impresora_dicom_real(): void
    {
        $this->needsDcmtk('xml2dcm', 'dcmpsprt', 'dcmprscu', 'dcmprscp');
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('PHP sin GD.');
        }
        $dir = storage_path('framework/testing/print-scp-'.uniqid());
        @mkdir($dir.'/db', 0777, true);
        @mkdir($dir.'/log', 0777, true);
        $port = random_int(20000, 40000);
        file_put_contents($dir.'/scp.cfg', "[[GENERAL]]\n[PRINT]\nDirectory = spool\n[DATABASE]\nDirectory = db\n[[COMMUNICATION]]\n[PRUEBA]\nAetitle = PRUEBA_PRN\nHostname = localhost\nPort = {$port}\nType = LOCALPRINTER\nDisplayFormat = 1,1\\2,1\\1,2\\2,2\nFilmSizeID = 14INX17IN\\8INX10IN\nMediumType = BLUE FILM\\PAPER\nMaxPDU = 32768\nSupports12Bit = true\nSupportsPresentationLUT = true\n");
        $scp = new Process([config('viewer.dcmtk_bin').'/dcmprscp', '-c', 'scp.cfg', '-p', 'PRUEBA'], $dir);
        $scp->start();
        try {
            usleep(800000);
            config(['viewer.print.ae_title' => 'PRUEBA_PRN', 'viewer.print.host' => 'localhost', 'viewer.print.port' => $port]);
            $this->actingAs($this->staff(UserRole::TECNICO));
            $resp = $this->postJson('/api/viewer/film', [
                'study_uid' => self::STUDY, 'images' => [$this->jpegDataUrl(), $this->jpegDataUrl()],
                'rows' => 1, 'columns' => 2, 'film_size' => '14INX17IN', 'copies' => 1,
            ]);
            $this->assertSame(200, $resp->status(), (string) $resp->getContent());
            $resp->assertJsonPath('images', 2)->assertJsonPath('layout', '1x2');
            $this->assertDatabaseHas('audit_log', ['action' => 'PACS_FILM_PRINT']);
            // La impresora guardó la sesión (Stored Print) y una imagen por cuadro (Hardcopy Grayscale).
            $this->assertCount(1, glob($dir.'/db/SP_*.dcm'));
            $this->assertCount(2, glob($dir.'/db/HG_*.dcm'));
        } finally {
            $scp->stop(1);
            \Illuminate\Support\Facades\File::deleteDirectory($dir);
        }
    }

    private function jpegDataUrl(): string
    {
        $im = imagecreatetruecolor(64, 48);
        imagefilledellipse($im, 32, 24, 40, 30, imagecolorallocate($im, 220, 220, 220));
        ob_start();
        imagejpeg($im);

        return 'data:image/jpeg;base64,'.base64_encode((string) ob_get_clean());
    }
}
