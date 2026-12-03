<?php

namespace Tests\Feature;

use App\Domain\Pacs\DicomWebProxy;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use App\Models\ViewerPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\TestCase;

/**
 * Segunda matriz, visor: preferencias de disposición y monitor por modalidad (19 y 34), interruptor del
 * administrador «sin compresión con pérdida» (28) y línea de tiempo de estudios del paciente (29).
 * Quién puede y quién no. Datos ficticios.
 */
class ViewerPreferencesTest extends TestCase
{
    use BuildsPortalFixtures;
    use RefreshDatabase;

    private const CURRENT = '1.2.826.0.1.3680043.10.1999.88.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
    }

    public function test_cada_quien_guarda_y_lee_solo_sus_preferencias(): void
    {
        $medico = $this->staff(UserRole::MEDICO);
        $otro = $this->staff(UserRole::RADIOLOGO_MAESTRO);
        $this->actingAs($medico);
        $this->putJson('/api/viewer/preferences/MG', [
            'layout' => ['protocol_id' => 'exclie.mammo', 'stage' => 0, 'rows' => 2, 'columns' => 2, 'extra' => 'x'],
            'screen' => ['label' => 'Monitor 5MP', 'left' => 1920, 'top' => 0, 'width' => 2048, 'height' => 2560],
        ])->assertOk()->assertJsonPath('layout.protocol_id', 'exclie.mammo');
        $this->assertSame(['protocol_id' => 'exclie.mammo', 'stage' => 0, 'rows' => 2, 'columns' => 2], ViewerPreference::first()->layout);

        $this->getJson('/api/viewer/settings')->assertOk()
            ->assertJsonPath('preferences.MG.screen.left', 1920)
            ->assertJsonPath('lossless_only', false);

        $this->actingAs($otro);
        $this->getJson('/api/viewer/settings')->assertOk()->assertJsonMissingPath('preferences.MG');
        $this->deleteJson('/api/viewer/preferences/MG')->assertOk();
        $this->assertSame(1, ViewerPreference::where('user_id', $medico->id)->count(), 'borrar no toca las del otro');

        $this->actingAs($medico);
        $this->putJson('/api/viewer/preferences/MG', ['learn' => false])->assertOk()->assertJsonPath('learn', false)
            ->assertJsonPath('layout.rows', 2);
        $this->deleteJson('/api/viewer/preferences/MG')->assertOk();
        $this->assertSame(0, ViewerPreference::count());
    }

    public function test_validacion_del_alcance_y_de_los_datos(): void
    {
        $this->actingAs($this->staff(UserRole::MEDICO));
        $this->putJson('/api/viewer/preferences/mg', ['learn' => true])->assertUnprocessable();
        $this->putJson('/api/viewer/preferences/'.urlencode('<x>'), ['learn' => true])->assertUnprocessable();
        $this->putJson('/api/viewer/preferences/CT', ['layout' => ['protocol_id' => 'a b<script>']])->assertUnprocessable();
        $this->putJson('/api/viewer/preferences/CT', ['screen' => ['left' => 0]])->assertUnprocessable();
        $this->putJson('/api/viewer/preferences/*', ['layout' => ['rows' => 1, 'columns' => 2]])->assertOk();
    }

    public function test_sin_ver_imagenes_no_hay_preferencias_ni_linea_de_tiempo(): void
    {
        $this->actingAs($this->staff(UserRole::DOCTOR));
        $this->getJson('/api/viewer/settings')->assertForbidden();
        $this->putJson('/api/viewer/preferences/CT', ['learn' => true])->assertForbidden();
        $this->getJson('/api/viewer/timeline?study='.self::CURRENT)->assertForbidden();
        $this->assertSame(0, ViewerPreference::count());
    }

    public function test_solo_el_administrador_cambia_el_interruptor_sin_perdida_y_queda_en_bitacora(): void
    {
        $this->actingAs($this->staff(UserRole::MEDICO));
        $this->putJson('/configuracion/visor', ['lossless_only' => true])->assertForbidden();
        $this->getJson('/configuracion/visor')->assertForbidden();
        $this->assertFalse((bool) Setting::get('viewer_lossless_only', false));

        $this->actingAs($this->staff(UserRole::ADMIN));
        $this->putJson('/configuracion/visor', ['lossless_only' => true])->assertOk()->assertJsonPath('lossless_only', true);
        $this->getJson('/configuracion/visor')->assertOk()->assertJsonPath('lossless_only', true);
        $log = AuditLog::where('action', 'VIEWER_SETTINGS_CHANGED')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(['lossless_only' => false], $log->old_values);
        $this->assertSame(['lossless_only' => true], $log->new_values);
        $this->putJson('/configuracion/visor', ['lossless_only' => 'quizá'])->assertUnprocessable();
    }

    public function test_sin_perdida_manda_sobre_la_sintaxis_configurada_y_la_del_cliente(): void
    {
        $proxy = app(DicomWebProxy::class);
        $frames = 'studies/1/series/2/instances/3/frames/1';
        $any = 'multipart/related; type="application/octet-stream"; transfer-syntax=*';
        $lossy = 'multipart/related; type="application/octet-stream"; transfer-syntax=1.2.840.10008.1.2.4.50';

        config(['viewer.frames_transfer_syntax' => '1.2.840.10008.1.2.4.51']);
        $this->assertStringContainsString('1.2.840.10008.1.2.4.51', $proxy->framesAccept($frames, $any), 'apagado: se respeta lo configurado');
        $this->assertSame($lossy, $proxy->framesAccept($frames, $lossy), 'apagado: se respeta lo que pide el cliente');

        Setting::set('viewer_lossless_only', true);
        $this->assertSame($any, $proxy->framesAccept($frames, $any), 'encendido: sin la sintaxis con pérdida configurada');
        $this->assertSame($any, $proxy->framesAccept($frames, $lossy), 'encendido: el cliente tampoco puede pedir pérdida');

        // Lo sin pérdida configurado se conserva con el interruptor encendido.
        config(['viewer.frames_transfer_syntax' => '1.2.840.10008.1.2.4.80']);
        $this->assertStringContainsString('1.2.840.10008.1.2.4.80', $proxy->framesAccept($frames, $any));
        // La metadata no se toca.
        $this->assertSame($lossy, $proxy->framesAccept('studies/1/metadata', $lossy));
    }

    public function test_linea_de_tiempo_con_todos_los_estudios_del_paciente_en_orden(): void
    {
        $patient = $this->patient(['first_name' => 'Fantoma', 'paternal_last_name' => 'Linea']);
        $otro = $this->patient(['first_name' => 'Fantoma', 'paternal_last_name' => 'Ajeno']);
        $rows = [
            [self::CURRENT, '2026-11-01', 'CT\\SR', $patient],
            ['1.2.826.0.1.3680043.10.1999.88.2', '2024-03-10', 'MR', $patient],
            ['1.2.826.0.1.3680043.10.1999.88.3', '2025-07-20', 'CR', $patient],
            ['1.2.826.0.1.3680043.10.1999.88.9', '2025-01-01', 'CT', $otro],
        ];
        foreach ($rows as [$uid, $date, $mod, $p]) {
            PacsStudy::create(['orthanc_id' => 'o-'.$uid, 'study_instance_uid' => $uid, 'study_date' => $date, 'modalities' => $mod, 'state' => 'linked', 'description' => 'Fantoma '.$mod]);
            $this->study($p, ['pacs_study_uid' => $uid, 'study_date' => $date]);
        }
        $current = Study::where('pacs_study_uid', self::CURRENT)->first();
        $this->approvedReport($current);

        $this->actingAs($this->staff(UserRole::MEDICO));
        $res = $this->getJson('/api/viewer/timeline?study='.self::CURRENT)->assertOk()->assertJsonCount(3, 'entries');
        $this->assertSame(['2024-03-10', '2025-07-20', '2026-11-01'], array_column($res->json('entries'), 'date'));
        $res->assertJsonPath('entries.2.current', true)
            ->assertJsonPath('entries.2.modalities', ['CT'])
            ->assertJsonPath('entries.2.signed_report', true)
            ->assertJsonPath('entries.0.current', false)
            ->assertJsonPath('entries.0.signed_report', false);

        $this->getJson('/api/viewer/timeline?study=no-es-uid')->assertNotFound();
    }
}
