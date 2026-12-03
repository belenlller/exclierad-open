<?php

namespace Tests\Feature;

use App\Domain\Colaboracion\CollabState;
use App\Domain\Pacs\Viewer\LocalUidMap;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Events\Colaboracion\CollabBroadcast;
use App\Models\CollabSession;
use App\Models\Setting;
use App\Models\StudyImage;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\Feature\Concerns\MakesDicomMedia;
use Tests\TestCase;

/**
 * Segunda revisión de seguridad 2.0, colaboración: S2 y S3 invertidas (las pruebas de la rama local
 * `seguridad/revision-2-0-segunda` pasaban mientras el defecto existía; estas pasan porque ya no existe), para poder
 * encender la colaboración en el demo público. Datos ficticios.
 */
class ColaboracionPresupuestoTest extends TestCase
{
    use BuildsBranchFixtures;
    use MakesDicomMedia;
    use RefreshDatabase;

    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Setting::flushCache();
        config([
            'colaboracion.enabled' => true,
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'llave-de-prueba',
            'broadcasting.connections.reverb.secret' => 'secreto-de-prueba',
            'broadcasting.connections.reverb.app_id' => '1001',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 9,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);
        app(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');
        Event::fake([CollabBroadcast::class]);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function zipStudyImage(string $studyUid): StudyImage
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $slice = $this->dicomTmp.'/'.uniqid('ct', true).'.dcm';
        $this->makeCtSlice($slice, ['patient_id' => 'ZIP-1', 'name' => 'PRUEBA^ZIP', 'study' => $studyUid, 'series' => $studyUid.'.1']);
        $path = 'dicom/'.uniqid('z', true).'.zip';
        Storage::disk('local')->put($path, (string) file_get_contents($this->zipOf(['IM0001.dcm' => $slice])));
        $img = StudyImage::create(['study_id' => $study->id, 'status' => 'ready', 'disk' => 'local', 'zip_path' => $path]);
        $this->cleanup[] = storage_path('app/private/dicom-cache/'.$img->id);

        return $img;
    }

    private function pacsSession($user): string
    {
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $study->forceFill(['pacs_study_uid' => '2.25.9100000000000000'.random_int(10000, 99999)])->save();

        return $this->actingAs($user)->postJson('/colaboracion', ['study_id' => $study->id])->assertCreated()->json('uuid');
    }

    private function ann(string $uuid, string $u, int $pad, string $op = 'add')
    {
        return $this->postJson("/colaboracion/{$uuid}/estado", [
            'c' => 'abcd1234', 's' => 1, 'k' => 'ann',
            'p' => $op === 'del' ? ['op' => 'del', 'u' => $u] : ['op' => $op, 'a' => ['u' => $u, 'md' => ['toolName' => 'Length'], 'd' => ['x' => str_repeat('A', $pad)]]],
        ]);
    }

    /** S3 invertida: abrir o entrar a una sesión sobre un ZIP ya no le quita el UID a otro ZIP. */
    public function test_s3_la_colaboracion_no_reasigna_el_uid_de_otro_zip(): void
    {
        Storage::fake('local');
        $this->setUpDicomMedia();
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $this->actingAs($medico);

        $uid = '2.25.900000000000000000077';
        $first = $this->zipStudyImage($uid);
        $second = $this->zipStudyImage($uid);

        // Variante 1: la sesión se abre sobre B cuando A ya tiene el UID: se rechaza al abrir.
        $this->getJson("/api/dicomweb/launch/{$first->id}")->assertOk();
        $this->postJson('/colaboracion', ['study_id' => $second->study_id, 'study_image_id' => $second->id])->assertStatus(409);
        $this->assertSame("LOCAL-{$first->id}", LocalUidMap::resolve($uid));

        // Variante 2: la sesión sobre B ya existía (se abrió antes de que A se cargara): entrar da 409.
        Cache::forget("dicomweb.uid.{$uid}");
        $uuid = $this->postJson('/colaboracion', ['study_id' => $second->study_id, 'study_image_id' => $second->id])->assertCreated()->json('uuid');
        $this->getJson("/api/dicomweb/launch/{$first->id}")->assertOk();
        $this->get("/colaboracion/{$uuid}/entrar")->assertStatus(409);
        $this->assertSame("LOCAL-{$first->id}", LocalUidMap::resolve($uid), 'El UID sigue abriendo el primer ZIP');
        $this->getJson("/api/dicomweb/launch/{$first->id}")->assertOk();

        // Y sin dueño, la sesión sobre B sí entra y liga su UID (el visor lo pide por él).
        Cache::forget("dicomweb.uid.{$uid}");
        $this->get("/colaboracion/{$uuid}/entrar")->assertRedirect();
        $this->assertSame("LOCAL-{$second->id}", LocalUidMap::resolve($uid));
        // Ya no queda ninguna escritura directa de la caché de UID fuera de LocalUidMap.
        $this->assertSame(0, preg_match('/dicomweb\.uid\./', (string) file_get_contents(app_path('Http/Controllers/Colaboracion/CollabSessionController.php'))));
    }

    /** S2 invertida: la foto del visor de una sesión tiene presupuesto en bytes y en número de anotaciones. */
    public function test_s2_el_estado_de_la_colaboracion_tiene_presupuesto_por_sesion(): void
    {
        config(['cache.default' => 'database', 'demo.publico' => true]);
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $medico->forceFill(['is_demo' => true])->save();
        $uuid = $this->pacsSession($medico);
        $before = (int) DB::table('cache')->sum(DB::raw('length(value)'));

        // Las mismas 100 anotaciones de ~7.7 KB de la revisión: a partir de la 68 ya no caben (512 KB por sesión).
        $accepted = 0;
        $rejected = 0;
        for ($i = 0; $i < 100; $i++) {
            $status = $this->ann($uuid, 'relleno-'.$i, 7700)->status();
            $status === 204 ? $accepted++ : ($status === 413 ? $rejected++ : $this->fail("Estado inesperado {$status}"));
        }
        $this->assertGreaterThan(0, $rejected);
        $this->assertLessThanOrEqual(68, $accepted);
        $session = CollabSession::where('uuid', $uuid)->firstOrFail();
        $this->assertLessThanOrEqual(524288, CollabState::annotationBytes($session));
        $grown = (int) DB::table('cache')->sum(DB::raw('length(value)')) - $before;
        // Lo guardado no pasa del presupuesto (más el índice y la serialización).
        $this->assertLessThan(700_000, $grown, 'La caché no crece más allá del presupuesto de la sesión');

        // Borrar una libera lugar; cambiar una que existe a algo más grande que lo que queda se rechaza.
        $this->ann($uuid, 'relleno-0', 0, 'del')->assertNoContent();
        $this->ann($uuid, 'relleno-nueva', 7700)->assertNoContent();
        $this->ann($uuid, 'relleno-1', 7999 - 60, 'mod')->assertStatus(413);
    }

    public function test_s2_tope_de_anotaciones_por_sesion(): void
    {
        config(['colaboracion.state_max_annotations' => 3]);
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $uuid = $this->pacsSession($medico);
        foreach (['a1', 'a2', 'a3'] as $u) {
            $this->ann($uuid, $u, 10)->assertNoContent();
        }
        $this->ann($uuid, 'a4', 10)->assertStatus(413);
        $this->ann($uuid, 'a1', 20, 'mod')->assertNoContent(); // cambiar una existente sí
        $state = $this->getJson("/colaboracion/{$uuid}")->assertOk()->json('state.anns');
        $this->assertSame(['a1', 'a2', 'a3'], array_keys($state));
        // Uid numérico: el índice no lo confunde con una posición.
        $this->ann($uuid, 'a2', 0, 'del')->assertNoContent();
        $this->ann($uuid, '0', 10)->assertNoContent();
        $this->assertSame(['a1', 'a3', '0'], array_map('strval', array_keys($this->getJson("/colaboracion/{$uuid}")->json('state.anns'))));
    }

    public function test_s2_tope_de_sesiones_activas_por_cuenta_y_en_la_instalacion(): void
    {
        config(['colaboracion.max_active_sessions_per_user' => 2, 'colaboracion.max_active_sessions' => 3]);
        $a = $this->staff(UserRole::MEDICO, $this->main);
        $b = $this->staff(UserRole::MEDICO, $this->main);
        $this->pacsSession($a);
        $this->pacsSession($a);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $study->forceFill(['pacs_study_uid' => '2.25.91999'])->save();
        $this->actingAs($a)->postJson('/colaboracion', ['study_id' => $study->id])->assertStatus(429);
        $this->pacsSession($b);
        $this->actingAs($b)->postJson('/colaboracion', ['study_id' => $study->id])->assertStatus(429); // tope de la instalación

        // Una vencida no cuenta: depurar la cierra y borra su foto.
        CollabSession::query()->where('host_user_id', $a->id)->update(['started_at' => now()->subHours(13)]);
        $this->artisan('colaboracion:depurar')->assertSuccessful();
        $this->assertSame(2, CollabSession::where('host_user_id', $a->id)->where('status', 'ended')->count());
        $this->actingAs($a)->postJson('/colaboracion', ['study_id' => $study->id])->assertCreated();
    }

    public function test_s2_depurar_borra_las_filas_vencidas_de_la_cache_en_base(): void
    {
        config(['cache.default' => 'database']);
        Cache::put('vigente', 'x', 3600);
        DB::table('cache')->insert(['key' => config('cache.prefix').'vencida', 'value' => serialize('y'), 'expiration' => time() - 10]);
        $this->artisan('colaboracion:depurar')->assertSuccessful();
        $this->assertSame(0, DB::table('cache')->where('key', config('cache.prefix').'vencida')->count());
        $this->assertSame('x', Cache::get('vigente'));
    }

    public function test_s2_limite_de_cambios_por_sesion(): void
    {
        config(['colaboracion.state_per_session_per_minute' => 3]);
        $medico = $this->staff(UserRole::MEDICO, $this->main);
        $uuid = $this->pacsSession($medico);
        $view = fn () => $this->postJson("/colaboracion/{$uuid}/estado", ['c' => 'abcd1234', 's' => 1, 'k' => 'view', 'p' => ['k' => 'p0', 'z' => 1]]);
        $view()->assertNoContent();
        $view()->assertNoContent();
        $view()->assertNoContent();
        $view()->assertStatus(429);
    }
}
