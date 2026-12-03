<?php

namespace Tests\Feature;

use App\Domain\Ai\Services\AiCreditService;
use App\Domain\Illustration\IllustrationStage;
use App\Domain\Illustration\MammographyFinding;
use App\Domain\Illustration\Services\IllustrationModelClient;
use App\Domain\Illustration\Services\IllustrationService;
use App\Domain\Illustration\Services\IllustrationStamp;
use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Http\Middleware\EnsureIlustracionEnabled;
use App\Models\AiUsageLog;
use App\Models\AiWallet;
use App\Models\Branch;
use App\Models\ConsentForm;
use App\Models\Interpretation;
use App\Models\Modality;
use App\Models\Patient;
use App\Models\Payer;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyIllustration;
use App\Models\StudyImage;
use App\Models\StudyType;
use App\Models\User;
use App\Models\UserViewOverride;
use App\Support\DemoAccess;
use App\Support\ViewAccess;
use Database\Seeders\AiModelsSeeder;
use Database\Seeders\DemoCatalogSeeder;
use Database\Seeders\DemoMammographySeeder;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\FeatureFlagsSeeder;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ilustración para paciente en mastografía: las diez condiciones que aprobó el responsable del producto el 2026-11-20.
 * No se prueba la estética: se prueban los candados que hacen defendible enseñarle a una paciente una
 * imagen generada sobre su propia mastografía.
 *
 * Todo con datos ficticios: una «mastografía» sintética hecha con GD, un PACS falso y un Gemini falso
 * (Http::fake). Nunca se llama a un servicio real.
 */
class MammographyIllustrationTest extends TestCase
{
    use RefreshDatabase;

    // Por TLS: en exclierad-2.0 el PACS solo se alcanza por loopback o https (PacsEndpoint).
    private const PACS = 'https://pacs.prueba.local';

    private const STUDY_UID = '1.2.826.0.1.3680043.8.498.1';

    private const SERIES_UID = '1.2.826.0.1.3680043.8.498.1.2';

    private const SOP_MLO = '1.2.826.0.1.3680043.8.498.1.2.3';

    private const SOP_CC = '1.2.826.0.1.3680043.8.498.1.2.4';

    private const GEMINI = 'generativelanguage.googleapis.com/*';

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            'services.gemini.api_key' => 'llave-ficticia-de-pruebas',
            'services.pacs.base_url' => self::PACS,
            'services.pacs.user' => 'lector',
            'services.pacs.password' => 'ficticia',
            'services.illustration.disk' => 'local',
        ]);
        $this->seed(AiModelsSeeder::class);
        app(AiCreditService::class)->grantBonus(1000, 'pruebas');
        $this->branch = Branch::create(['name' => 'Sucursal de prueba']);
    }

    // ── Andamiaje ────────────────────────────────────────────────────────────

    private function user(UserRole $role, ?Branch $branch = null): User
    {
        return User::create([
            'name' => 'Dra. '.$role->name.' Ficticia',
            'email' => strtolower($role->name).uniqid().'@test.local',
            'password' => bcrypt('secret'),
            'role' => $role->value,
            'branch_id' => ($branch ?? $this->branch)->id,
            'active' => true,
        ]);
    }

    private function study(?User $radiologist = null, string $modality = 'MG', ?Branch $branch = null): Study
    {
        $mod = Modality::firstOrCreate(['code' => $modality], ['name' => $modality === 'MG' ? 'Mastografía' : 'Ultrasonido']);
        $type = StudyType::create([
            'modality_id' => $mod->id, 'name' => 'Servicio de prueba '.uniqid(),
            'is_interpretable' => true, 'active' => true,
        ]);
        $patient = Patient::create([
            'first_name' => 'Paciente', 'paternal_last_name' => 'Ficticia Prueba', 'birth_date' => '1970-01-01',
            'gender' => 'F', 'municipality' => 'NO ESPECIFICADO', 'phone_primary' => '5500000000',
        ]);
        $study = Study::create([
            'patient_id' => $patient->id,
            'branch_id' => ($branch ?? $this->branch)->id,
            'payer_id' => Payer::firstOrCreate(['name' => 'Convenio de prueba'])->id,
            'radiologist_id' => $radiologist?->id,
            'pacs_study_uid' => self::STUDY_UID,
            'study_date' => now(),
            'status' => StudyStatus::EN_PROCESO,
        ]);
        $study->studyTypes()->attach($type->id);

        return $study;
    }

    private function signConsent(Study $study, string $type = IllustrationService::CONSENT_TYPE): ConsentForm
    {
        return ConsentForm::create([
            'patient_id' => $study->patient_id, 'study_id' => $study->id, 'type' => $type,
            'content' => 'Consentimiento ficticio firmado en papel.', 'signed_at' => now(),
        ]);
    }

    /** «Mastografía» sintética 600×800: fondo negro, mama con textura determinista. */
    private function mammogram(): string
    {
        $w = 600;
        $h = 800;
        $img = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $inside = (($x / 520) ** 2 + (($y - 400) / 380) ** 2) < 1;
                $v = $inside ? (int) (90 + 50 * sin($x / 9.0) * cos($y / 13.0) + 30 * sin(($x + $y) / 23.0)) : 12;
                $v = max(0, min(255, $v));
                imagesetpixel($img, $x, $y, ($v << 16) | ($v << 8) | $v);
            }
        }
        ob_start();
        imagejpeg($img, null, 95);

        return (string) ob_get_clean();
    }

    private function pacsResponder(): \Closure
    {
        $jpeg = $this->mammogram();

        return function (HttpRequest $r) use ($jpeg) {
            $url = $r->url();
            if (str_contains($url, '/rendered')) {
                return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_contains($url, '/series/'.self::SERIES_UID.'/instances')) {
                return Http::response([
                    ['00080018' => ['vr' => 'UI', 'Value' => [self::SOP_MLO]], '00185101' => ['vr' => 'CS', 'Value' => ['MLO']],
                        '00200062' => ['vr' => 'CS', 'Value' => ['L']], '00200013' => ['vr' => 'IS', 'Value' => [1]]],
                    ['00080018' => ['vr' => 'UI', 'Value' => [self::SOP_CC]], '00185101' => ['vr' => 'CS', 'Value' => ['CC']],
                        '00200062' => ['vr' => 'CS', 'Value' => ['L']], '00200013' => ['vr' => 'IS', 'Value' => [2]]],
                ]);
            }
            if (str_ends_with(parse_url($url, PHP_URL_PATH), '/series')) {
                return Http::response([
                    ['0020000E' => ['vr' => 'UI', 'Value' => [self::SERIES_UID]], '00080060' => ['vr' => 'CS', 'Value' => ['MG']]],
                    ['0020000E' => ['vr' => 'UI', 'Value' => ['1.2.3.9']], '00080060' => ['vr' => 'CS', 'Value' => ['SR']]],
                ]);
            }

            return Http::response('no encontrado', 404);
        };
    }

    /** Imagen que mandó la pantalla al modelo, decodificada. */
    private static function sentImage(HttpRequest $r): \GdImage
    {
        $parts = $r->data()['contents'][0]['parts'] ?? [];
        $b64 = $parts[1]['inline_data']['data'] ?? '';

        return imagecreatefromstring(base64_decode($b64));
    }

    private static function geminiImage(\GdImage $img, array $usage = [1290, 1120]): PromiseInterface
    {
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();

        return Http::response([
            'candidates' => [['content' => ['parts' => [
                ['text' => 'Aquí está la ilustración.'],
                ['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($png)]],
            ]]]],
            'usageMetadata' => ['promptTokenCount' => $usage[0], 'candidatesTokenCount' => $usage[1]],
        ]);
    }

    /** Modelo «obediente»: cambia solo el centro (dentro del círculo); el anillo queda igual. */
    private function goodModel(): \Closure
    {
        return function (HttpRequest $r) {
            $img = self::sentImage($r);
            $s = imagesx($img);
            imagefilledellipse($img, intdiv($s, 2), intdiv($s, 2), (int) ($s * 0.2), (int) ($s * 0.2), 0xF0F0F0);

            return self::geminiImage($img);
        };
    }

    /** Modelo que «redibuja todo»: invierte la imagen (deriva altísima fuera de la zona). */
    private function driftingModel(): \Closure
    {
        return function (HttpRequest $r) {
            $img = self::sentImage($r);
            imagefilter($img, IMG_FILTER_NEGATE);

            return self::geminiImage($img);
        };
    }

    private function fakeAll(?\Closure $gemini = null): void
    {
        Http::fake([
            self::PACS.'/*' => $this->pacsResponder(),
            self::GEMINI => $gemini ?? $this->goodModel(),
        ]);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'source_key' => 'pacs:'.self::STUDY_UID.':'.self::SERIES_UID.':'.self::SOP_MLO,
            'finding' => MammographyFinding::MASA->value,
            'stage' => IllustrationStage::INICIAL->value,
            'region' => ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.08],
        ], $extra);
    }

    private function generate(User $user, Study $study, array $extra = [])
    {
        return $this->actingAs($user)->postJson("/studies/{$study->id}/ilustraciones", $this->payload($extra));
    }

    private function geminiCalls(): int
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'generativelanguage.googleapis.com'))->count();
    }

    /** Escenario completo: médico asignado, consentimiento firmado y una ilustración lista. */
    private function readyIllustration(): array
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);
        $this->generate($medico, $study)->assertOk()->assertJsonPath('illustration.status', 'ready');

        return [$medico, $study, StudyIllustration::firstOrFail()];
    }

    // ── 7. Bandera (encendida por omisión) y permiso por rol ──────────────────

    public function test_en_una_instalacion_nueva_la_bandera_queda_encendida_y_el_seeder_no_la_pisa(): void
    {
        // Sin ajuste en la base: encendida.
        $this->assertFalse(Setting::has(EnsureIlustracionEnabled::FLAG));
        $this->assertTrue(EnsureIlustracionEnabled::enabled());

        // Instalación nueva: el seeder pone el valor por omisión (encendida).
        $this->seed(FeatureFlagsSeeder::class);
        Setting::flushCache();
        $this->assertTrue(Setting::get(EnsureIlustracionEnabled::FLAG));

        // Si el administrador la apagó, el seeder (que corre en cada arranque) no la vuelve a encender.
        Setting::set(EnsureIlustracionEnabled::FLAG, false);
        $this->seed(FeatureFlagsSeeder::class);
        Setting::flushCache();
        $this->assertFalse(Setting::get(EnsureIlustracionEnabled::FLAG));
        $this->assertFalse(EnsureIlustracionEnabled::enabled());
    }

    public function test_con_la_bandera_apagada_todas_las_rutas_dan_404_y_no_se_llama_a_nadie(): void
    {
        [$medico, $study, $ill] = $this->readyIllustration();
        Http::fake();
        Setting::set(EnsureIlustracionEnabled::FLAG, false);

        $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertNotFound();
        $this->generate($medico, $study)->assertNotFound();
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento")->assertNotFound();
        $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->assertNotFound();
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$ill->id}/aprobar")->assertNotFound();
        Http::assertNothingSent();

        // La vista se apaga también para la pantalla.
        $this->assertFalse(ViewAccess::allows($medico, 'proc.ilustracion'));
    }

    public function test_los_roles_sin_permiso_reciben_403_y_no_se_llama_al_modelo(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        foreach ([UserRole::TECNICO, UserRole::RECEPCION, UserRole::CAPTURISTA, UserRole::ADMINISTRATIVO,
            UserRole::RADIOLOGO_RESIDENTE, UserRole::DOCTOR, UserRole::DEPENDENCIA] as $role) {
            $u = $this->user($role);
            $this->actingAs($u)->getJson("/studies/{$study->id}/ilustraciones")->assertForbidden();
            $this->generate($u, $study)->assertForbidden();
            $this->actingAs($u)->postJson("/studies/{$study->id}/ilustraciones/consentimiento")->assertForbidden();
            $this->assertFalse(ViewAccess::allows($u, 'proc.ilustracion'), $role->name);
        }

        $this->assertSame(0, $this->geminiCalls());
        $this->assertSame(0, StudyIllustration::count());
    }

    public function test_un_permiso_de_vista_no_puede_dar_la_pestana_a_un_rol_sin_el_gate(): void
    {
        $tecnico = $this->user(UserRole::TECNICO);
        // Override por usuario intentando encenderla: la vista es sensible y no escala.
        UserViewOverride::create(['user_id' => $tecnico->id, 'view_key' => 'proc.ilustracion', 'capability' => 'ver', 'enabled' => true]);

        $this->assertFalse(ViewAccess::allows($tecnico, 'proc.ilustracion'));
        $this->actingAs($tecnico)->getJson('/studies/'.$this->study()->id.'/ilustraciones')->assertForbidden();
    }

    public function test_solo_el_radiologo_asignado_de_la_unidad_o_el_admin_alcanzan_el_estudio(): void
    {
        $this->fakeAll();
        $asignado = $this->user(UserRole::MEDICO);
        $study = $this->study($asignado);

        // Médico externo de la misma unidad, no asignado: 403 (IDOR por id de estudio). En exclierad-2.0 el
        // externo es el radiólogo que solo ve sus asignados; el radiólogo de planta ve todos los de su unidad.
        $this->actingAs($this->user(UserRole::DOCTOR_EXTERNO))->getJson("/studies/{$study->id}/ilustraciones")->assertForbidden();
        $this->actingAs($this->user(UserRole::MEDICO))->getJson("/studies/{$study->id}/ilustraciones")->assertOk();

        // Médico asignado pero de OTRA unidad: 403.
        $otraUnidad = Branch::create(['name' => 'Otra sucursal de prueba']);
        $foraneo = $this->user(UserRole::MEDICO, $otraUnidad);
        $study->update(['radiologist_id' => $foraneo->id]);
        $this->actingAs($foraneo)->getJson("/studies/{$study->id}/ilustraciones")->assertForbidden();
        $study->update(['radiologist_id' => $asignado->id]);

        $this->actingAs($asignado)->getJson("/studies/{$study->id}/ilustraciones")->assertOk();
        $this->actingAs($this->user(UserRole::ADMIN))->getJson("/studies/{$study->id}/ilustraciones")->assertOk();
        // La radióloga maestra ve todos los procedimientos de su unidad.
        $this->actingAs($this->user(UserRole::RADIOLOGO_MAESTRO))->getJson("/studies/{$study->id}/ilustraciones")->assertOk();
    }

    public function test_la_imagen_de_un_estudio_ajeno_no_se_alcanza_cambiando_ids(): void
    {
        [$medico, $study, $ill] = $this->readyIllustration();

        // Un médico externo no asignado, o un médico de otra unidad, pide la imagen por id: 403.
        $this->actingAs($this->user(UserRole::DOCTOR_EXTERNO))->get("/ilustraciones/{$ill->id}/imagen")->assertForbidden();
        $this->actingAs($this->user(UserRole::MEDICO, Branch::create(['name' => 'Otra sucursal de prueba'])))
            ->get("/ilustraciones/{$ill->id}/imagen")->assertForbidden();

        // La ilustración no se aprueba ni descarta a través de OTRO estudio, aunque sea del mismo médico.
        $otro = $this->study($medico);
        $this->actingAs($medico)->postJson("/studies/{$otro->id}/ilustraciones/{$ill->id}/aprobar")->assertNotFound();
        $this->actingAs($medico)->postJson("/studies/{$otro->id}/ilustraciones/{$ill->id}/descartar")->assertNotFound();
        $this->assertSame(StudyIllustration::STATUS_READY, $ill->fresh()->status);
    }

    // ── 4. Consentimiento firmado obligatorio ─────────────────────────────────

    public function test_sin_consentimiento_firmado_no_se_genera_y_no_se_llama_al_modelo(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);

        // Sin consentimiento.
        $this->generate($medico, $study)->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'consentimiento'));

        // Consentimiento preparado pero sin firmar.
        ConsentForm::create(['patient_id' => $study->patient_id, 'study_id' => $study->id,
            'type' => IllustrationService::CONSENT_TYPE, 'content' => 'Borrador.']);
        $this->generate($medico, $study)->assertStatus(422);

        // Firmado, pero de OTRO tipo (biopsia): no sirve.
        $this->signConsent($study, 'biopsia');
        $this->generate($medico, $study)->assertStatus(422);

        // Firmado y del tipo correcto, pero de OTRO estudio: no sirve.
        $this->signConsent($this->study($medico));
        $this->generate($medico, $study)->assertStatus(422);

        $this->assertSame(0, $this->geminiCalls());
        $this->assertSame(0, StudyIllustration::where('study_id', $study->id)->count());
    }

    public function test_el_consentimiento_se_prepara_y_se_firma_en_la_misma_pestana(): void
    {
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);

        $r1 = $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento")->assertOk();
        $this->assertFalse($r1->json('signed'));
        $consent = ConsentForm::findOrFail($r1->json('id'));
        $this->assertSame(IllustrationService::CONSENT_TYPE, $consent->type);
        $this->assertStringContainsString('No es una predicción de mi caso', $consent->content);
        $this->assertStringContainsString('servicio externo', $consent->content);
        $this->assertStringContainsString($study->patient->full_name, $consent->content);

        // No duplica.
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento")
            ->assertOk()->assertJsonPath('id', $consent->id);

        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento/{$consent->id}/firmar", ['witness' => 'Testigo Ficticio'])
            ->assertOk()->assertJsonPath('signed', true);
        $this->assertNotNull($consent->fresh()->signed_at);
        $this->assertDatabaseHas('audit_log', ['action' => 'CONSENT_SIGNED', 'study_id' => $study->id, 'model_id' => $consent->id]);

        // Firmar dos veces: 422. Firmar por aquí un consentimiento de otro tipo: 404.
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento/{$consent->id}/firmar")->assertStatus(422);
        $biopsia = ConsentForm::create(['patient_id' => $study->patient_id, 'study_id' => $study->id, 'type' => 'biopsia', 'content' => 'x']);
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento/{$biopsia->id}/firmar")->assertNotFound();
        $this->assertNull($biopsia->fresh()->signed_at);

        // El formulario genérico de consentimientos (texto libre) no puede crear este tipo.
        $this->actingAs($medico)->post("/studies/{$study->id}/consents", ['type' => IllustrationService::CONSENT_TYPE, 'content' => 'texto libre'])
            ->assertSessionHasErrors('type');
    }

    // ── Generación: recorte, rótulo, tokens ───────────────────────────────────

    public function test_genera_desde_el_recorte_registra_los_tokens_reales_y_deja_constancia(): void
    {
        [$medico, $study, $ill] = $this->readyIllustration();

        // Al modelo fue SOLO el recorte cuadrado (1024×1024), no la vista completa (600×800).
        $sent = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'generativelanguage'))->first()[0];
        $img = self::sentImage($sent);
        $this->assertSame([1024, 1024], [imagesx($img), imagesy($img)]);
        // La llave viaja en la cabecera, nunca en la URL.
        $this->assertSame('llave-ficticia-de-pruebas', $sent->header('x-goog-api-key')[0] ?? null);
        $this->assertStringNotContainsString('llave-ficticia', $sent->url());
        $this->assertStringContainsString('gemini-3-pro-image:generateContent', $sent->url());
        $this->assertSame(['TEXT', 'IMAGE'], $sent->data()['generationConfig']['responseModalities']);
        $this->assertEqualsWithDelta(0.3, $sent->data()['generationConfig']['temperature'], 0.0001);

        $this->assertSame(StudyIllustration::STATUS_READY, $ill->status);
        $this->assertSame(1, $ill->attempts);
        $this->assertLessThan((float) $ill->drift_threshold, $ill->drift_scores[0]);
        $this->assertSame('MLO izquierda', $ill->source_label);
        $this->assertNotNull($ill->content_sha256);

        // Tokens REALES al monedero de IA, con su función y el cargo atribuido a la ilustración.
        $log = AiUsageLog::where('feature', 'ilustracion_mastografia')->firstOrFail();
        $this->assertSame(1290, $log->input_tokens);
        $this->assertSame(1120, $log->output_tokens);
        $this->assertFalse($log->is_error);
        $this->assertSame([$log->id], $ill->ai_usage_log_ids);
        $this->assertSame(1290, $ill->input_tokens);
        $this->assertGreaterThan(0, (float) $ill->credits_charged);
        $this->assertLessThan(1000.0, (float) AiWallet::firstOrFail()->balance);

        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_GENERATED', 'study_id' => $study->id, 'model_id' => $ill->id]);
    }

    public function test_el_rotulo_esta_quemado_en_los_pixeles_de_la_imagen_servida(): void
    {
        [$medico, , $ill] = $this->readyIllustration();

        $served = $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Robots-Tag', 'noindex, noimageindex')
            ->getContent();
        $this->assertStringContainsString('no-store', (string) $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->headers->get('Cache-Control'));

        // El texto del rótulo, literal, con médico, folio, fecha, hallazgo y etapa.
        $this->assertStringContainsString('ILUSTRACIÓN GENERADA — NO ES UNA PREDICCIÓN DE SU CASO NI UN DIAGNÓSTICO', $ill->stamp_text);
        $this->assertStringContainsString($medico->name, $ill->stamp_text);
        $this->assertStringContainsString("Folio {$ill->id}", $ill->stamp_text);
        $this->assertStringContainsString(now()->format('d/m/Y'), $ill->stamp_text);
        $this->assertStringContainsString('Masa o nódulo', $ill->stamp_text);
        $this->assertStringContainsString('Etapa inicial', $ill->stamp_text);

        // Y en los PÍXELES: la imagen crece con una franja al pie (la mastografía no se tapa), oscura y con
        // texto claro; arriba a la izquierda, la etiqueta.
        $img = imagecreatefromstring($served);
        $w = imagesx($img);
        $h = imagesy($img);
        $this->assertSame(600, $w);
        $this->assertGreaterThan(800, $h, 'La franja se añade debajo de la imagen.');
        // El aviso va en blanco puro (luminancia > 240) y los datos del caso en gris claro (180 a 240),
        // así se comprueba cada uno por separado y no basta con que haya «algo» escrito.
        [$band, $white, $soft, $total] = [0, 0, 0, 0];
        for ($y = 806; $y < $h; $y += 2) {
            for ($x = 0; $x < $w; $x += 2) {
                $c = imagecolorat($img, $x, $y);
                [$r, $g, $b] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
                $l = $this->lum($img, $x, $y);
                $total++;
                // Fondo de la franja: slate-900 (15, 23, 42), con tolerancia de JPEG.
                $band += (abs($r - 15) < 14 && abs($g - 23) < 14 && abs($b - 42) < 14) ? 1 : 0;
                $white += $l > 240 ? 1 : 0;
                $soft += ($l > 180 && $l <= 240 && $y > 800 + ($h - 800) / 2) ? 1 : 0;
            }
        }
        $this->assertGreaterThan(0.6, $band / $total, 'Fondo de la franja con su color.');
        $this->assertGreaterThan(150, $white, 'El aviso está escrito en la franja.');
        $this->assertGreaterThan(30, $soft, 'Los datos del caso están escritos debajo del aviso.');

        // La etiqueta va a la esquina superior que es fondo (aquí la derecha: la «mama» sintética está a
        // la izquierda), para no tapar tejido.
        [$tagRight, $tagLeft] = [0, 0];
        for ($y = 10; $y < 30; $y++) {
            for ($x = 10; $x < 200; $x++) {
                $tagLeft += $this->lum($img, $x, $y) > 235 ? 1 : 0;
                $tagRight += $this->lum($img, $w - 1 - $x, $y) > 235 ? 1 : 0;
            }
        }
        $this->assertGreaterThan(30, $tagRight, 'Etiqueta «ILUSTRACIÓN GENERADA» en la esquina de fondo.');
        $this->assertSame(0, $tagLeft, 'La esquina con tejido queda libre.');

        // Una franja sin texto (p. ej. una imagen en blanco) no pasaría: el estampador sí escribe.
        $blank = imagecreatetruecolor(600, 800);
        $stamped = app(IllustrationStamp::class)->stamp($blank, ['Médico: x · Folio 1', 'Hallazgo: y']);
        $this->assertGreaterThan(800, $stamped['height']);
        $this->assertNotSame(md5((string) $this->jpegOf($blank)), md5($stamped['binary']));
    }

    public function test_la_cruda_del_modelo_no_es_accesible_por_ninguna_ruta(): void
    {
        [$medico, $study, $ill] = $this->readyIllustration();
        $raw = Storage::disk('local')->get($ill->raw_path);
        $input = Storage::disk('local')->get($ill->input_path);
        $stamped = Storage::disk('local')->get($ill->stamped_path);
        $this->assertNotEmpty($raw);
        $this->assertNotSame($raw, $stamped);

        // Las respuestas JSON no llevan rutas de archivo ni la instrucción.
        foreach ([
            $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->getContent(),
            json_encode($ill->fresh()->toArray()),
        ] as $json) {
            foreach (['raw_path', 'input_path', 'stamped_path', $ill->raw_path, $ill->input_path, 'prompt_sent'] as $needle) {
                $this->assertStringNotContainsString(str_replace('/', '\/', $needle), $json);
                $this->assertStringNotContainsString($needle, $json);
            }
        }

        // Toda ruta GET del módulo, con el id de la ilustración: ninguna entrega la cruda ni el recorte.
        $gets = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_contains($r->uri(), 'ilustracion'));
        $this->assertGreaterThanOrEqual(3, $gets->count());
        foreach ($gets as $route) {
            $uri = '/'.strtr($route->uri(), ['{study}' => $study->id, '{studyIllustration}' => $ill->id]);
            $body = $this->actingAs($medico)->get($uri)->getContent();
            $this->assertNotSame($raw, $body, $uri);
            $this->assertNotSame($input, $body, $uri);
        }
        $this->assertSame($stamped, $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->getContent());

        // El disco privado no sirve archivos sin firma.
        $this->assertNotSame(200, $this->actingAs($medico)->get('/storage/'.$ill->raw_path)->getStatusCode());

        // Y por construcción: el controlador ni siquiera nombra los archivos de auditoría.
        $src = file_get_contents(app_path('Http/Controllers/StudyIllustrationController.php'));
        $this->assertStringNotContainsString('raw_path', $src);
        $this->assertStringNotContainsString('input_path', $src);
    }

    // ── 2 y 6. Nada al estudio, al PACS, a la interpretación ni al informe ────

    public function test_no_crea_imagenes_del_estudio_no_escribe_en_el_pacs_ni_toca_la_interpretacion(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);
        $type = $study->studyTypes()->first();
        $interp = Interpretation::create([
            'study_id' => $study->id, 'study_type_id' => $type->id, 'user_id' => $medico->id,
            'text' => 'Texto original de la interpretación.', 'status' => StudyStatus::EN_PROCESO->value, 'is_current' => true,
        ]);
        $antes = [
            'study_images' => DB::table('study_images')->count(),
            'clinical_files' => DB::table('clinical_files')->count(),
            'interpretations' => DB::table('interpretations')->count(),
        ];

        foreach ([IllustrationStage::INICIAL, IllustrationStage::INTERMEDIA, IllustrationStage::AVANZADA] as $i => $stage) {
            $batch = $i === 0 ? null : StudyIllustration::firstOrFail()->batch_uid;
            $this->generate($medico, $study, ['stage' => $stage->value, 'batch_uid' => $batch])->assertOk();
        }
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/".StudyIllustration::firstOrFail()->id.'/aprobar')->assertOk();

        $this->assertSame($antes, [
            'study_images' => DB::table('study_images')->count(),
            'clinical_files' => DB::table('clinical_files')->count(),
            'interpretations' => DB::table('interpretations')->count(),
        ]);
        $this->assertSame('Texto original de la interpretación.', $interp->fresh()->text);
        $this->assertSame(StudyStatus::EN_PROCESO, $study->fresh()->status);

        // Al PACS solo se le LEYÓ (GET): ni STOW, ni POST /instances, ni nada que escriba.
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::PACS) && $r->method() !== 'GET');
        $this->assertGreaterThan(0, Http::recorded(fn (HttpRequest $r) => str_starts_with($r->url(), self::PACS))->count());
    }

    // ── 3. Fuera del portal, del PDF del informe y de las ligas de resultados ─

    public function test_la_ilustracion_no_esta_al_alcance_del_portal_del_pdf_ni_de_las_ligas(): void
    {
        // Por construcción: tabla propia, y solo el módulo la nombra. Si alguien la conecta al portal,
        // al PDF o a las ligas de resultados, esta prueba lo detecta y obliga a decidirlo a conciencia.
        $permitidos = [
            'app/Models/StudyIllustration.php',
            'app/Policies/StudyIllustrationPolicy.php',
            'app/Http/Controllers/StudyIllustrationController.php',
            'app/Providers/AppServiceProvider.php',
            'routes/web.php',
            'resources/js/Components/Ilustracion/MammographyIllustrationTab.vue',
        ];
        $hallazgos = [];
        foreach (['app', 'resources', 'routes'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir), \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (! $f->isFile() || ! preg_match('/\.(php|vue|js)$/', $f->getFilename())) {
                    continue;
                }
                $rel = str_replace(base_path().'/', '', $f->getPathname());
                if (str_starts_with($rel, 'app/Domain/Illustration/') || in_array($rel, $permitidos, true)) {
                    continue;
                }
                if (preg_match('/StudyIllustration|study_illustrations|\/ilustraciones|illustrations\./', (string) file_get_contents($f->getPathname()))) {
                    $hallazgos[] = $rel;
                }
            }
        }
        $this->assertSame([], $hallazgos, 'Solo el módulo puede nombrar a las ilustraciones.');

        // Y el portal del paciente usa el guard `patient`: las rutas del módulo exigen sesión de personal.
        [, $study, $ill] = $this->readyIllustration();
        auth()->logout();
        $this->get("/ilustraciones/{$ill->id}/imagen")->assertRedirect();
        $this->getJson("/studies/{$study->id}/ilustraciones")->assertUnauthorized();
    }

    // ── 1 (deriva) y rechazos del modelo ──────────────────────────────────────

    public function test_deriva_alta_reintenta_una_vez_y_luego_queda_rechazada_sin_imagen(): void
    {
        $this->fakeAll($this->driftingModel());
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $this->generate($medico, $study)->assertOk()
            ->assertJsonPath('illustration.status', 'rejected')
            ->assertJsonPath('illustration.url', null);

        $ill = StudyIllustration::firstOrFail();
        $this->assertSame(2, $this->geminiCalls(), 'Un intento y UN reintento, no más.');
        $this->assertSame(2, $ill->attempts);
        $this->assertCount(2, $ill->drift_scores);
        foreach ($ill->drift_scores as $d) {
            $this->assertGreaterThan((float) $ill->drift_threshold, $d);
        }
        $this->assertStringContainsString('fuera de la zona marcada', $ill->refusal_reason);
        $this->assertNull($ill->stamped_path);
        $this->assertNotNull($ill->raw_path, 'La cruda se archiva para auditoría.');
        $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->assertNotFound();

        // Los dos intentos consumieron tokens reales: los dos quedan en el monedero.
        $this->assertSame(2, AiUsageLog::where('feature', 'ilustracion_mastografia')->where('is_error', false)->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_REJECTED', 'model_id' => $ill->id]);
    }

    public function test_si_el_reintento_respeta_la_imagen_queda_lista(): void
    {
        $intentos = 0;
        $malo = $this->driftingModel();
        $bueno = $this->goodModel();
        $this->fakeAll(function (HttpRequest $r) use (&$intentos, $malo, $bueno) {
            return ++$intentos === 1 ? $malo($r) : $bueno($r);
        });
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $this->generate($medico, $study)->assertOk()->assertJsonPath('illustration.status', 'ready');
        $ill = StudyIllustration::firstOrFail();
        $this->assertSame(2, $ill->attempts);
        $this->assertGreaterThan((float) $ill->drift_threshold, $ill->drift_scores[0]);
        $this->assertLessThan((float) $ill->drift_threshold, $ill->drift_scores[1]);
    }

    public function test_respuesta_sin_imagen_queda_rechazada_con_su_motivo_y_sin_cobro(): void
    {
        $this->fakeAll(fn () => Http::response([
            'candidates' => [['finishReason' => 'SAFETY', 'content' => ['parts' => [['text' => 'No puedo editar esta imagen.']]]]],
            'usageMetadata' => ['promptTokenCount' => 1290, 'candidatesTokenCount' => 12],
        ]));
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $this->generate($medico, $study)->assertOk()->assertJsonPath('illustration.status', 'rejected');
        $ill = StudyIllustration::firstOrFail();
        $this->assertStringContainsString('SAFETY', $ill->refusal_reason);
        $this->assertStringContainsString('no devolvió imagen', $ill->refusal_reason);
        $this->assertNull($ill->stamped_path);
        $this->assertSame(1, $this->geminiCalls(), 'Una negativa no se reintenta.');

        $log = AiUsageLog::where('feature', 'ilustracion_mastografia')->firstOrFail();
        $this->assertTrue($log->is_error);
        $this->assertSame(1290, $log->input_tokens, 'Los tokens reales quedan registrados.');
        $this->assertSame(1000.0, (float) AiWallet::firstOrFail()->balance, 'Sin imagen no se cobra.');
    }

    public function test_falla_tecnica_del_proveedor_queda_en_error_visible(): void
    {
        $this->fakeAll(fn () => Http::response('caído', 500));
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $res = $this->generate($medico, $study)->assertOk()->assertJsonPath('illustration.status', 'error')
            ->assertJsonPath('illustration.error_message', IllustrationService::PROVIDER_ERROR_MESSAGE);
        $ill = StudyIllustration::firstOrFail();
        // Revisión de seguridad 2026-12-02: el mensaje del proveedor («Gemini respondió 500.») ya no se guarda ni
        // llega a la pantalla; se ve el genérico y el detalle queda en el registro del servidor.
        $this->assertSame(IllustrationService::PROVIDER_ERROR_MESSAGE, $ill->error_message);
        $this->assertStringNotContainsString('Gemini', (string) $res->getContent());
        $this->assertNull($ill->stamped_path);
        $this->assertTrue(AiUsageLog::where('feature', 'ilustracion_mastografia')->firstOrFail()->is_error);
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_ERROR', 'model_id' => $ill->id]);
    }

    // ── 9. Sin llave, sin mastografía, base en vivo: se explica y no se llama ──

    public function test_sin_llave_de_gemini_la_pestana_lo_explica_y_no_genera(): void
    {
        $this->fakeAll();
        config(['services.gemini.api_key' => '']);
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $r = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk();
        $this->assertFalse($r->json('availability.available'));
        $this->assertStringContainsString('llave', $r->json('availability.reason'));
        $this->assertStringNotContainsString('llave-ficticia', $r->getContent());

        $this->generate($medico, $study)->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'llave'));
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_un_estudio_sin_mastografia_no_se_ilustra(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico, 'US');
        $this->signConsent($study);

        $r = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk();
        $this->assertFalse($r->json('availability.available'));
        $this->assertSame([], $r->json('views'));
        $this->generate($medico, $study)->assertStatus(422);
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/consentimiento")->assertStatus(422);
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_con_la_base_en_vivo_no_se_manda_ninguna_imagen_fuera(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);
        Setting::set(DemoAccess::CLINIC_LIVE, true);

        $this->generate($medico, $study)->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'pacientes reales'));
        $this->assertSame(0, $this->geminiCalls());

        // Solo con autorización expresa por configuración (decisión pendiente del responsable del producto).
        config(['services.illustration.allow_live_patients' => true]);
        $this->generate($medico, $study)->assertOk();
    }

    public function test_sin_saldo_de_ia_no_se_genera(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);
        AiWallet::query()->update(['balance' => 0]);

        $this->generate($medico, $study)->assertStatus(402);
        $this->assertSame(0, $this->geminiCalls());
    }

    // ── La vista de origen pertenece al estudio ───────────────────────────────

    public function test_una_vista_que_no_es_del_estudio_se_rechaza(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        // Instancia inventada (o de otro estudio del PACS).
        $this->generate($medico, $study, ['source_key' => 'pacs:'.self::STUDY_UID.':'.self::SERIES_UID.':1.2.3.4.5.6'])->assertStatus(422);
        // Un UID de estudio que no es de este estudio, aunque la instancia exista en el PACS.
        $this->generate($medico, $study, ['source_key' => 'pacs:1.2.3.4:'.self::SERIES_UID.':'.self::SOP_MLO])->assertStatus(422);
        $this->actingAs($medico)->get("/studies/{$study->id}/ilustraciones/vista?key=pacs:1.2.3:4.5:6.7")->assertNotFound();

        // PNG cargado de OTRO estudio.
        $ajeno = $this->study($medico);
        $img = StudyImage::create(['study_id' => $ajeno->id, 'status' => 'ready', 'disk' => 'local', 'png_paths' => ['x.png'], 'image_count' => 1]);
        Storage::disk('local')->put('x.png', $this->mammogram());
        $this->generate($medico, $study, ['source_key' => "local:{$img->id}:0"])->assertStatus(422);

        $this->assertSame(0, $this->geminiCalls());

        // Las vistas válidas sí se listan, con su rótulo, y su vista previa sí se sirve.
        $views = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->json('views');
        $this->assertSame(['MLO izquierda', 'CC izquierda'], array_column($views, 'label'));
        $this->actingAs($medico)->get($views[0]['preview_url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_entradas_raras_de_la_vista_previa_dan_404_y_un_estudio_ausente_del_pacs_no_es_una_falla(): void
    {
        // El PACS no conoce el estudio (404 en todo).
        Http::fake([self::PACS.'/*' => Http::response('', 404)]);
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);

        // `key` como arreglo o ausente: 404, no 500.
        $this->actingAs($medico)->get("/studies/{$study->id}/ilustraciones/vista?key[]=x")->assertNotFound();
        $this->actingAs($medico)->get("/studies/{$study->id}/ilustraciones/vista")->assertNotFound();

        // Sin vistas y sin aviso de falla de conexión.
        $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()
            ->assertJsonPath('views', [])
            ->assertJsonPath('pacs_error', null)
            ->assertJsonPath('pacs_linked', true);
    }

    public function test_el_pacs_solo_se_consulta_por_loopback_o_tls_como_el_visor(): void
    {
        // HTTP plano a otra máquina: PacsEndpoint apaga el PACS (las credenciales irían en claro).
        Http::fake();
        config(['services.pacs.base_url' => 'http://pacs.prueba.local:8042']);
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);

        $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()->assertJsonPath('views', []);
        Http::assertNothingSent();
    }

    public function test_tambien_ilustra_sobre_un_png_cargado_del_propio_estudio(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $study->update(['pacs_study_uid' => null]);
        $this->signConsent($study);
        Storage::disk('local')->put("studies/{$study->id}/x.png", $this->mammogram());
        $img = StudyImage::create(['study_id' => $study->id, 'status' => 'ready', 'disk' => 'local',
            'png_paths' => ["studies/{$study->id}/x.png"], 'image_count' => 1]);

        $this->generate($medico, $study, ['source_key' => "local:{$img->id}:0"])->assertOk()
            ->assertJsonPath('illustration.status', 'ready');
        Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), self::PACS));
    }

    // ── 5. Instrucciones: evolución típica, en inglés, archivadas literales ───

    public function test_las_instrucciones_describen_la_evolucion_tipica_en_ingles_y_se_archivan_literales(): void
    {
        [, $study, $ill] = $this->readyIllustration();
        $client = app(IllustrationModelClient::class);

        $this->assertSame($client->instruction(MammographyFinding::MASA, IllustrationStage::INICIAL, $ill->crop), $ill->prompt_sent);
        $this->assertStringNotContainsString($study->patient->full_name, $ill->prompt_sent);
        $this->assertStringNotContainsString('Ficticia', $ill->prompt_sent);

        $vistas = [];
        $g = ['side' => 512, 'ccx' => 256, 'ccy' => 256, 'r' => 128];
        foreach (MammographyFinding::cases() as $f) {
            foreach (IllustrationStage::cases() as $s) {
                $p = $client->instruction($f, $s, $g);
                $this->assertMatchesRegularExpression('/^[\x20-\x7E]+$/', $p, 'Instrucción en inglés (ASCII).');
                $this->assertStringContainsString('typically', $p);
                $this->assertStringContainsString('not a prediction', $p);
                $this->assertStringContainsString('Outside that circle keep every pixel', $p);
                $this->assertStringContainsString('50% of the width', $p);
                $vistas[] = $p;
                // Y la descripción en español habla de cómo SUELE verse, no del caso.
                $this->assertStringStartsWith('Suele verse', $f->typicalDescription($s));
            }
        }
        $this->assertCount(9, array_unique($vistas), 'Cada hallazgo y etapa tiene su propia instrucción.');
    }

    public function test_un_lote_lleva_hasta_tres_etapas_de_la_misma_zona(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $batch = $this->generate($medico, $study)->assertOk()->json('batch_uid');
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch])->assertOk();
        // La misma etapa otra vez: 422.
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch])->assertStatus(422);
        // Otra zona u otro hallazgo en el mismo lote: 422.
        $this->generate($medico, $study, ['stage' => 'avanzada', 'batch_uid' => $batch, 'region' => ['cx' => 0.3, 'cy' => 0.5, 'radius' => 0.08]])->assertStatus(422);
        $this->generate($medico, $study, ['stage' => 'avanzada', 'batch_uid' => $batch, 'finding' => 'distorsion'])->assertStatus(422);
        // Lote de otro estudio: 422.
        $this->generate($medico, $study, ['stage' => 'avanzada', 'batch_uid' => '00000000-0000-4000-8000-000000000000'])->assertStatus(422);
        $this->generate($medico, $study, ['stage' => 'avanzada', 'batch_uid' => $batch])->assertOk();
        $this->assertSame(3, StudyIllustration::where('batch_uid', $batch)->where('status', 'ready')->count());
        $this->assertSame(3, $this->geminiCalls());
        // Una cuarta etapa, aunque sea otra: 422.
        $this->generate($medico, $study, ['stage' => 'inicial', 'batch_uid' => $batch])->assertStatus(422);
    }

    // ── Lotes anteriores: siguen a la vista hasta que el médico los descarta ──

    public function test_un_lote_nuevo_no_descarta_los_listos_de_lotes_anteriores(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $a = $this->generate($medico, $study)->assertOk()->json('batch_uid');
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $a])->assertOk();
        // Lote nuevo (antes, esto descartaba en silencio los dos listos del lote A).
        $b = $this->generate($medico, $study)->assertOk()->json('batch_uid');
        $this->assertNotSame($a, $b);

        $this->assertSame(2, StudyIllustration::where('batch_uid', $a)->where('status', 'ready')->count());
        $this->assertSame(0, DB::table('audit_log')->where('action', 'ILLUSTRATION_DISCARDED')->count(), 'Nadie descartó nada.');

        // La pestaña lista los dos lotes, cada etapa con su lote y su hora para agruparlas.
        $list = collect($this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()->json('illustrations'));
        $this->assertSame(3, $list->count());
        $this->assertEqualsCanonicalizing([$a, $b], $list->pluck('batch_uid')->unique()->values()->all());
        $this->assertTrue($list->every(fn ($i) => $i['status'] === 'ready' && $i['url'] && $i['created_at']));

        // Se van solo cuando el médico los descarta, uno por uno y con bitácora.
        $primero = StudyIllustration::where('batch_uid', $a)->orderBy('id')->firstOrFail();
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$primero->id}/descartar")->assertOk();
        $ids = collect($this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->json('illustrations'))->pluck('id');
        $this->assertNotContains($primero->id, $ids);
        $this->assertCount(2, $ids);
        $this->assertSame(1, DB::table('audit_log')->where('action', 'ILLUSTRATION_DISCARDED')->count());
    }

    // ── Etapas huérfanas «en proceso» (la petición murió: recarga de PHP-FPM, red) ──

    /** Fila como la que deja una petición que murió a medias: «en proceso» y sin imagen. */
    private function stuckRow(Study $study, array $attrs = [], int $ageSeconds = 0): StudyIllustration
    {
        $ill = StudyIllustration::create(array_merge([
            'study_id' => $study->id,
            'patient_id' => $study->patient_id,
            'consent_form_id' => ConsentForm::where('study_id', $study->id)->value('id'),
            'batch_uid' => (string) Str::uuid(),
            'stage_no' => 2,
            'finding_key' => MammographyFinding::MASA->value,
            'finding_label' => MammographyFinding::MASA->label(),
            'stage_key' => IllustrationStage::INTERMEDIA->value,
            'stage_label' => IllustrationStage::INTERMEDIA->label(),
            'source' => ['key' => $this->payload()['source_key'], 'type' => 'pacs'],
            'source_label' => 'MLO izquierda',
            'region' => ['cx' => 0.5, 'cy' => 0.5, 'radius' => 0.08],
            'status' => StudyIllustration::STATUS_PROCESSING,
        ], $attrs));
        DB::table('study_illustrations')->where('id', $ill->id)->update(['created_at' => now()->subSeconds($ageSeconds)]);

        return $ill->fresh();
    }

    public function test_una_etapa_huerfana_se_da_por_interrumpida_al_listar_sin_cobro_y_con_bitacora(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $vieja = $this->stuckRow($study, [], 4 * 60);   // murió hace 4 min (límite: 3)
        $reciente = $this->stuckRow($study, [], 60);    // quizá sigue viva: no se toca
        // Otra que murió DESPUÉS de cobrar el primer intento (tokens reales ya gastados).
        $cobrada = $this->stuckRow($study, ['stage_key' => 'avanzada', 'stage_label' => 'Etapa avanzada'], 10 * 60);
        $log = app(AiCreditService::class)->chargeUsage(
            app(IllustrationService::class)->aiModel(), 1290, 1120, 'ilustracion_mastografia', $medico->id, null,
            "ilustracion_{$cobrada->id}_estudio_{$study->id}", 14000, false,
        );
        $saldo = (float) AiWallet::firstOrFail()->balance;
        $logs = AiUsageLog::count();

        $r = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk();

        $vieja->refresh();
        $this->assertSame(StudyIllustration::STATUS_ERROR, $vieja->status);
        $this->assertSame('La generación se interrumpió; vuelva a generar esta etapa.', $vieja->error_message);
        $this->assertSame(0.0, (float) $vieja->credits_charged);
        $this->assertNull($vieja->url());
        $this->assertSame(StudyIllustration::STATUS_PROCESSING, $reciente->fresh()->status);
        $item = collect($r->json('illustrations'))->firstWhere('id', $vieja->id);
        $this->assertSame('error', $item['status']);
        $this->assertSame(180, $r->json('processing_timeout'));

        // Interrumpir no cobra nada; el cobro que ya existía se atribuye a su fila con su costo real.
        $this->assertSame($saldo, (float) AiWallet::firstOrFail()->balance);
        $this->assertSame($logs, AiUsageLog::count());
        $cobrada->refresh();
        $this->assertSame([$log->id], $cobrada->ai_usage_log_ids);
        $this->assertEqualsWithDelta((float) $log->credits_input + (float) $log->credits_output, (float) $cobrada->credits_charged, 0.0001);

        // Bitácora: una entrada por fila, aunque la pestaña se abra otra vez (o en dos pantallas).
        $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk();
        $this->assertSame(1, DB::table('audit_log')->where('action', 'ILLUSTRATION_INTERRUPTED')->where('model_id', $vieja->id)->count());
        $this->assertSame(2, DB::table('audit_log')->where('action', 'ILLUSTRATION_INTERRUPTED')->count());

        // Se puede descartar.
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$vieja->id}/descartar")
            ->assertOk()->assertJsonPath('illustration.status', 'discarded');
        $this->assertSame(0, $this->geminiCalls());
    }

    public function test_una_etapa_huerfana_no_bloquea_volver_a_generarla_y_el_limite_es_configurable(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);
        $batch = $this->generate($medico, $study)->assertOk()->json('batch_uid');
        $atorada = $this->stuckRow($study, ['batch_uid' => $batch], 4 * 60);

        // Con un límite de 10 min la de hace 4 min todavía cuenta como viva: ocupa su etapa.
        config(['services.illustration.processing_timeout' => 600]);
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch])
            ->assertStatus(422)->assertJsonPath('message', 'Esa etapa ya está en el lote.');
        $this->assertSame(StudyIllustration::STATUS_PROCESSING, $atorada->fresh()->status);

        // Con el límite por omisión (3 min) se cierra al generar y la etapa se vuelve a pedir.
        config(['services.illustration.processing_timeout' => 180]);
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch])
            ->assertOk()->assertJsonPath('illustration.status', 'ready');
        $this->assertSame(StudyIllustration::STATUS_ERROR, $atorada->fresh()->status);
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_INTERRUPTED', 'model_id' => $atorada->id]);
        $this->assertSame(2, StudyIllustration::where('batch_uid', $batch)->where('status', 'ready')->count());
    }

    public function test_reintentar_una_etapa_que_fallo_la_reemplaza_sin_esperar_el_limite(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);
        $batch = $this->generate($medico, $study)->assertOk()->json('batch_uid');
        // La petición de la etapa intermedia dio 502 a los 10 s; su fila sigue «en proceso».
        $atorada = $this->stuckRow($study, ['batch_uid' => $batch], 10);

        // Sin decir que es un reintento, no se duplica: puede seguir viva.
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch])->assertStatus(422);

        // El reintento tiene que ser de ESE lote y de ESA etapa, y de este estudio.
        $this->generate($medico, $study, ['stage' => 'intermedia', 'replace_id' => $atorada->id])->assertStatus(422);
        $this->generate($medico, $study, ['stage' => 'avanzada', 'batch_uid' => $batch, 'replace_id' => $atorada->id])->assertStatus(422);
        $ajeno = $this->study($medico);
        $this->signConsent($ajeno);
        $deOtro = $this->stuckRow($ajeno, [], 10);
        $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch, 'replace_id' => $deOtro->id])->assertStatus(422);
        $this->assertSame(StudyIllustration::STATUS_PROCESSING, $atorada->fresh()->status);
        $this->assertSame(StudyIllustration::STATUS_PROCESSING, $deOtro->fresh()->status);

        $r = $this->generate($medico, $study, ['stage' => 'intermedia', 'batch_uid' => $batch, 'replace_id' => $atorada->id])
            ->assertOk()->assertJsonPath('illustration.status', 'ready');
        $this->assertSame($batch, $r->json('batch_uid'));
        $atorada->refresh();
        $this->assertSame(StudyIllustration::STATUS_ERROR, $atorada->status);
        $this->assertSame(IllustrationService::INTERRUPTED_MESSAGE, $atorada->error_message);
        $this->assertTrue(DB::table('audit_log')->where('action', 'ILLUSTRATION_INTERRUPTED')->where('model_id', $atorada->id)
            ->where('description', 'like', '%reintentó%')->exists());

        // Tope de costo por lote: con 6 filas (contando errores) ya no se reintenta más.
        foreach (range(1, 3) as $i) {
            $this->stuckRow($study, ['batch_uid' => $batch, 'stage_key' => 'avanzada', 'stage_label' => 'Etapa avanzada', 'status' => StudyIllustration::STATUS_ERROR]);
        }
        $this->generate($medico, $study, ['stage' => 'avanzada', 'batch_uid' => $batch])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'tope de 6 intentos'));
    }

    public function test_un_resultado_tardio_no_revive_una_etapa_ya_interrumpida(): void
    {
        // Mientras el modelo «tarda», otra pantalla da la etapa por interrumpida (o el médico la reintenta).
        $bueno = $this->goodModel();
        $this->fakeAll(function (HttpRequest $r) use ($bueno) {
            StudyIllustration::where('status', StudyIllustration::STATUS_PROCESSING)->update([
                'status' => StudyIllustration::STATUS_ERROR, 'error_message' => IllustrationService::INTERRUPTED_MESSAGE,
            ]);

            return $bueno($r);
        });
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $this->generate($medico, $study)->assertOk()
            ->assertJsonPath('illustration.status', 'error')
            ->assertJsonPath('illustration.url', null);

        $ill = StudyIllustration::firstOrFail();
        $this->assertSame(IllustrationService::INTERRUPTED_MESSAGE, $ill->error_message);
        $this->assertNull($ill->stamped_path, 'La imagen tardía no se enseña.');
        // El costo real sí queda en su fila (el modelo respondió y se cobró).
        $this->assertGreaterThan(0, (float) $ill->credits_charged);
        $this->assertCount(1, $ill->ai_usage_log_ids);
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_LATE_RESULT', 'model_id' => $ill->id]);
        $this->assertDatabaseMissing('audit_log', ['action' => 'ILLUSTRATION_GENERATED', 'model_id' => $ill->id]);
        $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->assertNotFound();
    }

    // ── Zona sobre el fondo: el servidor no gasta una llamada ─────────────────

    public function test_una_zona_casi_toda_fondo_no_llama_al_modelo(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        // Esquina superior derecha de la «mastografía» sintética: fondo puro.
        $this->generate($medico, $study, ['region' => ['cx' => 0.95, 'cy' => 0.06, 'radius' => 0.05]])->assertOk()
            ->assertJsonPath('illustration.status', 'rejected')
            ->assertJsonPath('illustration.refusal_reason', fn ($m) => str_contains($m, 'casi toda fondo'));
        $this->assertSame(0, $this->geminiCalls());
        $this->assertSame(0, AiUsageLog::count());
        $this->assertSame(1000.0, (float) AiWallet::firstOrFail()->balance);
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_REJECTED', 'model_id' => StudyIllustration::firstOrFail()->id]);

        // Sobre el tejido sí genera.
        $this->generate($medico, $study)->assertOk()->assertJsonPath('illustration.status', 'ready');
    }

    // ── Rótulo de las vistas: proyección desde ViewCodeSequence; si no hay, se numeran ──

    /**
     * PACS como la mastografía del demo (CMMD): las instancias traen ImageLaterality pero no
     * ViewPosition; la proyección viene en ViewCodeSequence de los metadatos de la serie.
     */
    private function pacsSinViewPosition(?array $metadata): \Closure
    {
        $jpeg = $this->mammogram();
        $inst = fn (string $sop, string $lat, int $n) => [
            '00080018' => ['vr' => 'UI', 'Value' => [$sop]], '00200062' => ['vr' => 'CS', 'Value' => [$lat]],
            '00200013' => ['vr' => 'IS', 'Value' => [$n]],
        ];

        return function (HttpRequest $r) use ($jpeg, $inst, $metadata) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if (str_contains($path, '/rendered')) {
                return Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']);
            }
            if (str_ends_with($path, '/series/'.self::SERIES_UID.'/metadata')) {
                return $metadata === null ? Http::response('', 404) : Http::response($metadata);
            }
            if (str_ends_with($path, '/series/'.self::SERIES_UID.'/instances')) {
                return Http::response([
                    $inst('1.2.3.1', 'L', 1), $inst('1.2.3.2', 'L', 2), $inst('1.2.3.3', 'R', 3), $inst('1.2.3.4', 'R', 4),
                ]);
            }
            if (str_ends_with($path, '/series')) {
                return Http::response([['0020000E' => ['vr' => 'UI', 'Value' => [self::SERIES_UID]], '00080060' => ['vr' => 'CS', 'Value' => ['MG']]]]);
            }

            return Http::response('no encontrado', 404);
        };
    }

    private static function viewCode(string $sop, string $code, string $meaning): array
    {
        return [
            '00080018' => ['vr' => 'UI', 'Value' => [$sop]],
            '00540220' => ['vr' => 'SQ', 'Value' => [[
                '00080100' => ['vr' => 'SH', 'Value' => [$code]],
                '00080102' => ['vr' => 'SH', 'Value' => ['SCT']],
                '00080104' => ['vr' => 'LO', 'Value' => [$meaning]],
            ]]],
        ];
    }

    public function test_las_vistas_se_rotulan_con_view_code_sequence_si_no_traen_view_position(): void
    {
        Http::fake([self::PACS.'/*' => $this->pacsSinViewPosition([
            self::viewCode('1.2.3.1', '399162004', 'cranio-caudal'),
            self::viewCode('1.2.3.2', '399368009', 'medio-lateral oblique'),
            // Código que no está en la tabla: sale por el texto.
            self::viewCode('1.2.3.3', 'R-99999', 'Cranio-Caudal'),
            self::viewCode('1.2.3.4', '', 'medio-lateral oblique'),
        ])]);
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);

        $views = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()->json('views');
        $this->assertSame(['CC izquierda', 'MLO izquierda', 'CC derecha', 'MLO derecha'], array_column($views, 'label'));
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() !== 'GET');
    }

    public function test_sin_proyeccion_las_vistas_con_el_mismo_lado_se_numeran(): void
    {
        Http::fake([self::PACS.'/*' => $this->pacsSinViewPosition(null), self::GEMINI => $this->goodModel()]);
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        $views = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()->json('views');
        $labels = array_column($views, 'label');
        $this->assertSame(['Vista izquierda 1', 'Vista izquierda 2', 'Vista derecha 1', 'Vista derecha 2'], $labels);
        $this->assertCount(4, array_unique($labels), 'Ningún rótulo se repite en el selector.');

        // La ilustración guarda el rótulo que vio el médico.
        $this->generate($medico, $study, ['source_key' => $views[1]['key']])->assertOk()
            ->assertJsonPath('illustration.source_label', 'Vista izquierda 2');
    }

    public function test_numerar_repetidos_no_toca_los_rotulos_unicos(): void
    {
        $out = \App\Domain\Illustration\Services\MammographySources::numberRepeated([
            ['label' => 'CC derecha'], ['label' => 'CC derecha'], ['label' => 'MLO derecha'], ['label' => 'Imagen cargada 1'],
        ]);
        $this->assertSame(['CC derecha 1', 'CC derecha 2', 'MLO derecha', 'Imagen cargada 1'], array_column($out, 'label'));
    }

    // ── Aprobadas: cada renglón se distingue y ninguna se pierde de la lista ───

    public function test_las_aprobadas_se_listan_todas_con_hora_vista_etapa_y_quien_aprobo(): void
    {
        $this->fakeAll();
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);
        $this->signConsent($study);

        // Dos aprobadas idénticas en hallazgo, etapa y vista, el mismo día: lo que las distingue es el
        // folio y la hora (antes la lista solo enseñaba la fecha y se veían iguales).
        $this->travelTo(now()->setTime(10, 0));
        $this->generate($medico, $study)->assertOk();
        $uno = StudyIllustration::latest('id')->firstOrFail();
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$uno->id}/aprobar")->assertOk();
        $this->travelTo(now()->setTime(10, 7));
        $this->generate($medico, $study)->assertOk();
        $dos = StudyIllustration::latest('id')->firstOrFail();
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$dos->id}/aprobar")->assertOk();

        // Muchas no aprobadas más recientes: las aprobadas no se caen del tope de la lista.
        foreach (range(1, 65) as $i) {
            $this->stuckRow($study, ['status' => StudyIllustration::STATUS_REJECTED]);
        }

        $list = collect($this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()->json('illustrations'));
        $aprobadas = $list->where('status', 'approved')->values();
        $this->assertSame([$dos->id, $uno->id], $aprobadas->pluck('id')->all());
        foreach ($aprobadas as $a) {
            $this->assertSame('Masa o nódulo', $a['finding_label']);
            $this->assertSame('Etapa inicial', $a['stage_label']);
            $this->assertSame('MLO izquierda', $a['source_label']);
            $this->assertSame($medico->name, $a['approved_by_name']);
        }
        $this->assertStringContainsString('T10:07', $aprobadas[0]['approved_at']);
        $this->assertStringContainsString('T10:00', $aprobadas[1]['approved_at']);

        // La pantalla pinta folio, hallazgo, etapa, vista, fecha CON hora y quién aprobó.
        $vue = (string) file_get_contents(resource_path('js/Components/Ilustracion/MammographyIllustrationTab.vue'));
        $this->assertMatchesRegularExpression('/Folio \{\{ a\.id \}\}.*a\.finding_label.*a\.stage_label.*a\.source_label/s', $vue);
        $this->assertMatchesRegularExpression('/Aprobó \{\{ a\.approved_by_name.*formatDateTime\(a\.approved_at\)/s', $vue);
        $this->assertMatchesRegularExpression("/formatDateTime = .*hour: '2-digit', minute: '2-digit'/s", $vue);
    }

    // ── Rótulo legible en la pestaña (386 px de ancho, video a 1080p), sin tapar la mama ──

    public function test_el_aviso_del_rotulo_crece_con_el_ancho_y_se_lee_con_la_imagen_a_386_px(): void
    {
        $stamp = app(IllustrationStamp::class);
        $bold = resource_path('fonts/DejaVuSans-Bold.ttf');
        $this->assertFileExists($bold);
        $vista = IllustrationStamp::PREVIEW_WIDTH;
        $this->assertSame(386, $vista);
        // 1709 es el ancho de trabajo de la mastografía del demo (1914×2294 llevada a 2048 de alto);
        // 2048 es el máximo que deja `work_max_side`.
        foreach ([600, 800, 1168, 1709, 2048] as $w) {
            $h = (int) round($w * 1.2);
            // «Mama» con textura en toda la imagen: así se ve si la franja tapa algo.
            $img = imagecreatetruecolor($w, $h);
            for ($y = 0; $y < $h; $y += 1) {
                $v = 60 + (int) (40 * sin($y / 17.0));
                imageline($img, 0, $y, $w - 1, $y, ($v << 16) | ($v << 8) | $v);
            }
            $out = $stamp->stamp($img, ['Médico: Dra. Ficticia · Folio 1 · 20/11/2026 13:20', 'Hallazgo: Masa o nódulo · Etapa inicial (evolución típica, no su caso)']);
            $res = imagecreatefromstring($out['binary']);

            // La franja se AÑADE al pie: la imagen conserva su alto y debajo crece.
            $this->assertSame($h, $out['band_top']);
            $this->assertGreaterThan($h, $out['height']);

            // Mayúsculas del aviso con la imagen a 386 px de ancho (como la enseña la pestaña): al menos
            // 11 px. Con la regla anterior (ancho / 52) salían de 7.2 px en 1709 de ancho.
            $box = imagettfbbox($out['warn_size'], 0, $bold, 'H');
            $capVista = abs($box[7] - $box[1]) * $vista / $w;
            $this->assertGreaterThanOrEqual(IllustrationStamp::MIN_CAP_PX, $capVista, "Aviso legible a {$vista} px ({$w} px de ancho: {$capVista} px).");
            $this->assertGreaterThanOrEqual((int) floor(IllustrationStamp::warnSizeFor($w) * 0.9), $out['warn_size']);
            $this->assertSame(IllustrationStamp::WARNING, implode(' ', $out['warn_lines']), 'El aviso completo, aunque vaya partido.');
            $this->assertLessThanOrEqual(3, count($out['warn_lines']), "A lo más tres renglones ({$w} px).");

            // A 386 px de ancho la imagen rotulada cabe en el alto de la pestaña (560 px): así se ve a
            // ese ancho y no se encoge más por alto.
            $this->assertLessThanOrEqual(560, $out['height'] * $vista / ($w), "Cabe a {$vista} px de ancho en 560 px de alto ({$w} px).");

            // Y en los píxeles: alto del primer renglón del aviso (blanco puro en la franja), llevado a
            // 386 px. Solo cuentan renglones con trazo (≥ 5 píxeles), y el acento de la Ó, que va suelto
            // arriba y a tamaños grandes también tiene trazo, se salta: un tramo de menos de la mitad
            // del alto de las mayúsculas no es el renglón.
            $capPx = abs($box[7] - $box[1]);
            [$top, $bottom] = [null, null];
            for ($y = $h + 4; $y < imagesy($res); $y++) {
                $blancos = 0;
                for ($x = 0; $x < $w; $x += 2) {
                    $blancos += $this->lum($res, $x, $y) > 240 ? 1 : 0;
                }
                if ($blancos >= 5) {
                    $top ??= $y;
                    $bottom = $y;
                } elseif ($top !== null) {
                    if ($bottom - $top + 1 >= $capPx / 2) {
                        break;
                    }
                    [$top, $bottom] = [null, null];
                }
            }
            $this->assertNotNull($top, "Aviso escrito en la franja ({$w} px).");
            $altoVista = ($bottom - $top + 1) * $vista / $w;
            $this->assertGreaterThanOrEqual(IllustrationStamp::MIN_CAP_PX, $altoVista, "El aviso se lee con la imagen a {$vista} px de ancho ({$w} px: {$altoVista} px).");

            // Fuera de la etiqueta de la esquina, la imagen de arriba no cambia (salvo la compresión JPEG).
            $dif = 0;
            $n = 0;
            for ($y = (int) round($h * 0.1); $y < $h - 2; $y += 7) {
                for ($x = 0; $x < $w; $x += 7) {
                    $dif += abs($this->lum($res, $x, $y) - $this->lum($img, $x, $y));
                    $n++;
                }
            }
            $this->assertLessThan(3.0, $dif / $n, "La franja no tapa la imagen ({$w} px).");
        }

        // El tamaño es proporcional al ancho (antes 33 y 12).
        $this->assertSame(57, IllustrationStamp::warnSizeFor(1709));
        $this->assertSame(20, IllustrationStamp::warnSizeFor(600));
    }

    public function test_la_etiqueta_de_la_esquina_crece_en_proporcion_sin_pisar_tejido_y_los_datos_no_se_recortan(): void
    {
        // Mastografía sintética del ancho real del demo (1709×2048): mama pegada a la izquierda que
        // llega al borde de arriba (vista MLO); a la derecha, fondo negro.
        [$w, $h] = [1709, 2048];
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, 0x060606);
        $edge = fn (int $y) => (int) ($w * (0.45 + 0.4 * sin(M_PI * $y / $h)));
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $edge($y); $x += 1) {
                $v = 90 + (int) (40 * sin($x / 23.0) * cos($y / 31.0));
                imagesetpixel($img, $x, $y, ($v << 16) | ($v << 8) | $v);
            }
        }
        $out = app(IllustrationStamp::class)->stamp($img, [
            'Médico: Dra. Ficticia Demo · Folio 123 · 20/11/2026 13:20',
            'Hallazgo: Masa o nódulo · Etapa inicial (evolución típica, no su caso)',
        ]);
        $res = imagecreatefromstring($out['binary']);
        $c = $out['corner'];

        // Al tamaño objetivo (ancho / 36 = 47; antes 28), a la derecha y sin un solo píxel de tejido.
        [$target, $floor] = IllustrationStamp::cornerSizesFor($w);
        $this->assertSame([47, 28], [$target, $floor]);
        $this->assertSame($target, $c['size']);
        $this->assertGreaterThan($edge(0) + 20, $c['x'], 'La etiqueta cae en la esquina de fondo, lejos del borde de la mama.');
        $this->assertSame(0.0, (float) $c['tissue']);
        $this->assertSame(IllustrationStamp::CORNER, implode(' ', $c['lines']));
        $this->assertLessThan(0.1 * $h, $c['y'] + $c['h'], 'La etiqueta no baja más de un décimo de la imagen.');

        // El tejido queda intacto: cada píxel de mama en la franja superior (donde va la etiqueta) es
        // el original, salvo la compresión JPEG.
        $dif = 0;
        $n = 0;
        for ($y = 0; $y < $c['y'] + $c['h'] + 10; $y += 3) {
            for ($x = 0; $x < $edge($y) - 3; $x += 3) {
                $dif += abs($this->lum($res, $x, $y) - $this->lum($img, $x, $y));
                $n++;
            }
        }
        $this->assertLessThan(3.0, $dif / $n, 'La etiqueta no tapa tejido.');

        // La franja empieza justo debajo de la imagen y no se sobrepone a ella.
        $this->assertSame($h, $out['band_top']);
        $this->assertGreaterThan($h, $out['height']);
        $ultimo = 0;
        for ($x = 0; $x < $edge($h - 3) - 3; $x += 3) {
            $ultimo += abs($this->lum($res, $x, $h - 3) - $this->lum($img, $x, $h - 3));
        }
        $this->assertLessThan(3.0, $ultimo / max(1, intdiv($edge($h - 3) - 3, 3)), 'El último renglón de la mama sigue a la vista.');

        // Los datos del caso se parten en renglones, ya no se recortan con «…».
        $datos = implode(' ', array_column($out['detail_lines'], 1));
        $this->assertStringNotContainsString('…', $datos);
        $this->assertStringContainsString('no su caso)', $datos);
        $this->assertGreaterThanOrEqual((int) floor(IllustrationStamp::detailSizeFor($w) * 0.9), min(array_column($out['detail_lines'], 0)));
    }

    // ── «Ver en grande»: misma ruta autorizada, sin descarga ni enlace ──────────

    public function test_ver_en_grande_abre_la_misma_imagen_rotulada_en_un_dialogo_sin_descarga(): void
    {
        $vue = (string) file_get_contents(resource_path('js/Components/Ilustracion/MammographyIllustrationTab.vue'));

        // Diálogo de la app (shadcn-vue sobre Reka: Esc cierra y trae botón «Cerrar»), no uno nativo.
        $this->assertStringContainsString("import { Dialog } from '@/Components/ui/dialog';", $vue);
        $this->assertSame(1, preg_match('/<Dialog v-model:open="bigOpen".*?<\/Dialog>/s', $vue, $m));
        $dialogo = $m[0];
        $dialogClose = (string) file_get_contents(resource_path('js/Components/ui/dialog/Dialog.vue'));
        $this->assertStringContainsString('aria-label="Cerrar"', $dialogClose);

        // La imagen del diálogo es la MISMA url que trae la tarjeta (ruta con Policy), al alto de la
        // ventana; nada de descarga, enlace ni ruta nueva.
        $this->assertStringContainsString(':src="bigView.url"', $dialogo);
        $this->assertStringContainsString('h-[calc(98vh-3rem-3px)]', $dialogo);
        $this->assertStringContainsString('object-contain', $dialogo);
        $this->assertStringContainsString('oncontextmenu="return false"', $dialogo);
        foreach (['download', '<a ', 'href', 'window.open', 'ilustraciones/'] as $prohibido) {
            $this->assertStringNotContainsString($prohibido, $dialogo, "El diálogo no lleva «{$prohibido}».");
        }
        $this->assertMatchesRegularExpression('/function openBig\(it\) \{\s*if \(it\?\.url\) bigView\.value = it;\s*\}/', $vue);

        // Un botón en la vista principal, en cada renglón con imagen de los lotes y en cada aprobada.
        $this->assertStringContainsString('@click="openBig(selected)"', $vue);
        $this->assertStringContainsString('v-if="it.url" type="button" size="sm" variant="ghost"', $vue);
        $this->assertStringContainsString('@click="openBig(it)"', $vue);
        $this->assertStringContainsString('v-if="a.url" type="button" size="sm" variant="ghost"', $vue);
        $this->assertStringContainsString('@click="openBig(a)"', $vue);
        // Sin botones anidados: la aprobada ya no es un <button> que envuelve a otro.
        $this->assertDoesNotMatchRegularExpression('/<button v-for="a in approvedAll"/', $vue);

        // La vista de la pestaña deja la imagen a 386 px de ancho: alto máximo 560 (prueba del rótulo).
        $this->assertStringContainsString(':src="selected.url" class="max-h-[560px] w-full object-contain"', $vue);
    }

    // ── Descartar pide confirmación, igual que aprobar ─────────────────────────

    public function test_descartar_pide_confirmacion_en_la_pantalla_como_aprobar(): void
    {
        $vue = (string) file_get_contents(resource_path('js/Components/Ilustracion/MammographyIllustrationTab.vue'));
        foreach (['approve', 'discard'] as $fn) {
            $this->assertSame(1, preg_match('/async function '.$fn.'\(ill\) \{(.*?)\n\}/s', $vue, $m), $fn);
            $body = $m[1];
            $confirm = strpos($body, 'confirmDialog(');
            $this->assertNotFalse($confirm, "{$fn} pide confirmación con el diálogo de la app.");
            $this->assertNotFalse(strpos($body, 'if (!ok) return;'), "{$fn} no hace nada si se cancela.");
            $this->assertLessThan(strpos($body, 'fetch('), $confirm, "{$fn} confirma ANTES de llamar al servidor.");
        }
        $this->assertStringContainsString("confirmText: 'Descartar'", $vue);
    }

    // ── 8. Aprobar, descartar, inmutabilidad y bitácora ───────────────────────

    public function test_aprobar_sella_audita_y_la_aprobada_no_se_edita_ni_se_descarta_ni_se_borra(): void
    {
        [$medico, $study, $ill] = $this->readyIllustration();

        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$ill->id}/aprobar")
            ->assertOk()->assertJsonPath('illustration.status', 'approved');
        $ill->refresh();
        $this->assertSame($medico->id, $ill->approved_by);
        $this->assertDatabaseHas('document_seals', ['sealable_type' => StudyIllustration::class, 'sealable_id' => $ill->id]);
        $this->assertTrue(app(IllustrationService::class)->verify($ill));
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_APPROVED', 'model_id' => $ill->id]);

        // Sigue sirviéndose (rotulada).
        $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->assertOk();

        // No se descarta, ni se aprueba otra vez.
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$ill->id}/descartar")->assertStatus(422);
        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$ill->id}/aprobar")->assertStatus(422);
        $this->assertSame(StudyIllustration::STATUS_APPROVED, $ill->fresh()->status);

        // Ni por código: no se edita ni se borra.
        try {
            $ill->update(['notes' => 'cambio']);
            $this->fail('Una aprobada no debe editarse.');
        } catch (\RuntimeException) {
        }
        try {
            $ill->delete();
            $this->fail('Una aprobada no debe borrarse.');
        } catch (\RuntimeException) {
        }
        $this->assertSame(1, StudyIllustration::count());

        // Un lote nuevo no toca la aprobada.
        $this->generate($medico, $study)->assertOk();
        $this->assertSame(StudyIllustration::STATUS_APPROVED, $ill->fresh()->status);

        // Y no hay ruta de borrado para ninguna.
        $deletes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('DELETE', $r->methods(), true) && str_contains($r->uri(), 'ilustracion'));
        $this->assertCount(0, $deletes);
    }

    public function test_descartar_queda_en_la_bitacora_y_deja_de_servirse(): void
    {
        [$medico, $study, $ill] = $this->readyIllustration();

        $this->actingAs($medico)->postJson("/studies/{$study->id}/ilustraciones/{$ill->id}/descartar")
            ->assertOk()->assertJsonPath('illustration.status', 'discarded');
        $this->assertDatabaseHas('audit_log', ['action' => 'ILLUSTRATION_DISCARDED', 'model_id' => $ill->id]);
        $this->actingAs($medico)->get("/ilustraciones/{$ill->id}/imagen")->assertNotFound();
        $this->assertSame(1, StudyIllustration::count(), 'Descartar no borra el registro.');
    }

    // ── 10. Migración aditiva y reversible; configuración solo admin ──────────

    public function test_la_migracion_es_aditiva_y_su_down_suelta_solo_su_tabla(): void
    {
        $migration = require database_path('migrations/2026_11_20_120000_create_study_illustrations_table.php');
        $tablas = fn () => collect(Schema::getTables())->pluck('name')->sort()->values()->all();
        $antes = $tablas();

        $migration->down();
        $this->assertFalse(Schema::hasTable('study_illustrations'));
        $this->assertSame(array_values(array_diff($antes, ['study_illustrations'])), $tablas());

        $migration->up();
        $this->assertTrue(Schema::hasTable('study_illustrations'));
        $this->assertSame($antes, $tablas());
    }

    public function test_solo_el_admin_cambia_la_bandera_y_queda_en_bitacora(): void
    {
        $this->actingAs($this->user(UserRole::MEDICO))
            ->put('/configuracion/ilustracion-mastografia', ['ilustracion_enabled' => false])->assertForbidden();
        $this->assertTrue(EnsureIlustracionEnabled::enabled());

        $this->actingAs($this->user(UserRole::ADMIN))
            ->put('/configuracion/ilustracion-mastografia', ['ilustracion_enabled' => false])->assertRedirect();
        Setting::flushCache();
        $this->assertFalse(EnsureIlustracionEnabled::enabled());
        $this->assertDatabaseHas('audit_log', ['action' => 'SETTINGS_ILUSTRACION']);
    }

    // ── Demo público: créditos de las imágenes ────────────────────────────────

    public function test_la_pestana_enlaza_los_creditos_de_las_imagenes_en_el_demo(): void
    {
        Http::fake([self::PACS.'/*' => Http::response([], 200)]);
        $medico = $this->user(UserRole::MEDICO);
        $study = $this->study($medico);

        // Fuera del demo público (y de la red de demostración) la página de créditos no existe: no se enlaza.
        $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()->assertJsonPath('credits_url', null);

        config(['demo.publico' => true]);
        $url = $this->actingAs($medico)->getJson("/studies/{$study->id}/ilustraciones")->json('credits_url');
        $this->assertSame('/creditos-imagenes', $url);
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('material adaptado', $html);
        $this->assertStringContainsString('https://doi.org/10.7937/tcia.eqde-4b16', $html);
        $this->assertStringContainsString('National Cancer Institute Imaging Data Commons', $html);
        $this->assertStringContainsString('https://doi.org/10.1148/rg.230180', $html);
        $this->assertStringNotContainsString('—', $html);
    }

    // ── Demo ──────────────────────────────────────────────────────────────────

    public function test_el_seeder_del_demo_deja_una_mastografia_lista_para_ilustrar_sin_consentimiento_firmado(): void
    {
        $this->seed(DemoCatalogSeeder::class);
        $this->seed(DemoUsersSeeder::class);
        $this->seed(DemoMammographySeeder::class);
        $this->seed(DemoMammographySeeder::class); // idempotente

        $patient = Patient::where('email', DemoMammographySeeder::PATIENT_EMAIL)->sole();
        $study = Study::where('patient_id', $patient->id)->sole();
        $radiologo = User::where('is_demo', true)->where('role', UserRole::MEDICO)->firstOrFail();
        $this->assertSame(DemoMammographySeeder::PACS_STUDY_UID, $study->pacs_study_uid);
        $this->assertSame($radiologo->id, $study->radiologist_id);
        $this->assertTrue(app(IllustrationService::class)->isMammography($study));
        $this->assertSame(0, ConsentForm::where('study_id', $study->id)->count(), 'El consentimiento se firma en pantalla.');
        $this->assertFalse(Setting::has(EnsureIlustracionEnabled::FLAG), 'El seeder no toca la bandera.');

        // El radiólogo demo abre la pestaña de ese estudio.
        Http::fake([self::PACS.'/*' => Http::response([], 200)]);
        $this->actingAs($radiologo)->getJson("/studies/{$study->id}/ilustraciones")->assertOk()
            ->assertJsonPath('availability.available', true)
            ->assertJsonPath('pacs_linked', true);
    }

    public function test_con_la_base_en_vivo_el_seeder_del_demo_no_siembra(): void
    {
        Setting::set(DemoAccess::CLINIC_LIVE, true);
        $this->seed(DemoMammographySeeder::class);
        $this->assertFalse(Patient::where('email', DemoMammographySeeder::PATIENT_EMAIL)->exists());
    }

    // ── Utilidades de píxeles ─────────────────────────────────────────────────

    private function lum(\GdImage $img, int $x, int $y): float
    {
        $c = imagecolorat($img, $x, $y);

        return 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
    }

    private function jpegOf(\GdImage $img): string
    {
        ob_start();
        imagejpeg($img, null, 90);

        return (string) ob_get_clean();
    }
}
