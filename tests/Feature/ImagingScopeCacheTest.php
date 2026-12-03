<?php

namespace Tests\Feature;

use App\Domain\Pacs\PacsLinker;
use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\PacsStudy;
use App\Models\Setting;
use App\Models\Study;
use App\Models\StudyType;
use App\Models\User;
use App\Support\ImagingScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Sedes de un StudyInstanceUID con dos búsquedas indexadas y memorizadas (C-3 de la prueba de carga), sin
 * cambiar quién ve qué (D-19): mismo resultado que Study::withPacsUid y la memoria se olvida en cuanto
 * cambia una liga o la sede de un estudio. Orthanc simulado; datos ficticios.
 */
class ImagingScopeCacheTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private Branch $norte;

    private Branch $tercera;

    private StudyType $rm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withCredentials();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $this->rm = $this->studyTypeFor('RM', 'Resonancia magnética de cráneo');
        $this->branch->update(['is_main' => true]);
        $this->norte = Branch::create(['name' => 'Segunda sede de prueba']);
        $this->tercera = Branch::create(['name' => 'Tercera sede de prueba']);
    }

    private function user(UserRole $role, Branch $branch): User
    {
        return User::create(['name' => 'Usuario '.$role->name, 'email' => strtolower($role->name).'.'.Str::random(6).'@test.local',
            'password' => bcrypt('secret'), 'role' => $role->value, 'branch_id' => $branch->id]);
    }

    /**
     * Escenario variado: UID ligado desde el PACS, UID principal puesto a mano, un UID en dos estudios de
     * sedes distintas, uno sin ligar y uno que no existe.
     *
     * @return array{0: Study, 1: Study, 2: Study}
     */
    private function scenario(): array
    {
        $ana = $this->patient(['first_name' => 'Ana', 'paternal_last_name' => 'Gómez', 'birth_date' => '1980-03-15']);
        $matriz = $this->appStudy($ana, '2023-05-10', [$this->rm]);
        $norte = $this->appStudy($ana, '2024-09-02', [$this->rm], ['branch_id' => $this->norte->id]);
        $this->orthancStudy(['uid' => '1.2.9.1', 'patient_id' => (string) $ana->id, 'name' => 'GOMEZ^ANA', 'dob' => '19800315', 'date' => '20230510']);
        $this->orthancStudy(['uid' => '1.2.9.2', 'patient_id' => (string) $ana->id, 'name' => 'GOMEZ^ANA', 'dob' => '19800315', 'date' => '20240902']);
        $this->orthancStudy(['uid' => '1.2.9.8', 'patient_id' => '999999', 'name' => 'SIN^LIGA', 'date' => '20230510']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();

        // Un UID vinculado a mano (no viene del PACS indexado) en un estudio de la tercera sede, y el mismo
        // UID ligado del PACS también como principal de otro estudio: dos sedes para un UID.
        $tercera = $this->appStudy($ana, '2024-10-01', [$this->rm], ['branch_id' => $this->tercera->id]);
        $tercera->update(['pacs_study_uid' => '1.2.9.5']);
        $otro = $this->appStudy($ana, '2024-10-02', [$this->rm], ['branch_id' => $this->tercera->id]);
        $otro->update(['pacs_study_uid' => '1.2.9.2']);

        return [$matriz->fresh(), $norte->fresh(), $tercera->fresh()];
    }

    /** Lo que daba la versión anterior (el `OR EXISTS` de Study::withPacsUid). */
    private static function previousBranches(string $uid): array
    {
        return Study::withPacsUid($uid)->distinct()->pluck('branch_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    public function test_da_las_mismas_sedes_que_el_or_exists_de_antes(): void
    {
        $this->scenario();

        foreach (['1.2.9.1', '1.2.9.2', '1.2.9.5', '1.2.9.8', '9.9.9.9'] as $uid) {
            $this->assertSame(self::previousBranches($uid), self::sorted(ImagingScope::branchesOfUid($uid)), "UID {$uid}");
        }
        $this->assertSame(self::sorted([$this->norte->id, $this->tercera->id]), self::sorted(ImagingScope::branchesOfUid('1.2.9.2')));
        $this->assertSame([], ImagingScope::branchesOfUid('9.9.9.9'));
    }

    public function test_quien_ve_que_no_cambia_para_ningun_puesto_ni_sede(): void
    {
        $this->scenario();
        $uids = ['1.2.9.1', '1.2.9.2', '1.2.9.5', '1.2.9.8', '9.9.9.9'];

        foreach ([UserRole::TECNICO, UserRole::RECEPCION, UserRole::CAPTURISTA, UserRole::ADMINISTRATIVO, UserRole::MEDICO, UserRole::ADMIN] as $role) {
            foreach ([$this->branch, $this->norte, $this->tercera] as $branch) {
                $user = $this->user($role, $branch);
                foreach ($uids as $uid) {
                    // La regla de antes, con el scope del OR EXISTS.
                    $before = ImagingScope::seesAll($user) || (($branches = self::previousBranches($uid)) !== []
                        ? in_array((int) $user->branch_id, $branches, true)
                        : PacsStudy::visibleTo($user)->where('study_instance_uid', $uid)->exists());
                    $this->assertSame($before, ImagingScope::allowsUid($user, $uid), "{$role->name} en {$branch->name}, UID {$uid}");
                }
            }
        }
    }

    public function test_no_usa_el_or_exists_y_la_segunda_vez_no_consulta_la_base(): void
    {
        $this->scenario();

        DB::enableQueryLog();
        ImagingScope::branchesOfUid('1.2.9.2');
        $first = collect(DB::getQueryLog())->pluck('query');
        DB::flushQueryLog();
        ImagingScope::branchesOfUid('1.2.9.2');
        $second = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertCount(2, $first);
        $this->assertTrue($first->every(fn ($sql) => ! str_contains(strtolower($sql), 'exists')), $first->implode("\n"));
        $this->assertCount(0, $second->filter(fn ($sql) => str_contains($sql, 'studies')));
    }

    public function test_reasignar_una_liga_en_la_bandeja_cambia_el_acceso_al_instante(): void
    {
        [$matriz, $norte] = $this->scenario();
        $tecnicoMatriz = $this->user(UserRole::TECNICO, $this->branch);
        $tecnicoNorte = $this->user(UserRole::TECNICO, $this->norte);

        $this->actingAs($tecnicoMatriz)->getJson('/api/dicomweb/studies/1.2.9.1/metadata')->assertOk();
        $this->actingAs($tecnicoNorte)->getJson('/api/dicomweb/studies/1.2.9.1/metadata')->assertForbidden();

        // Recepción reasigna el estudio del PACS al folio de la segunda sede.
        $pacs = PacsStudy::where('study_instance_uid', '1.2.9.1')->sole();
        $this->actingAs($this->user(UserRole::ADMIN, $this->branch))
            ->post("/imagenes/revision/{$pacs->id}/reasignar", ['study_id' => $norte->id])->assertRedirect();
        $this->assertNotContains($matriz->id, $pacs->links()->pluck('study_id')->all());

        $this->actingAs($tecnicoMatriz)->getJson('/api/dicomweb/studies/1.2.9.1/metadata')->assertForbidden();
        $this->actingAs($tecnicoNorte)->getJson('/api/dicomweb/studies/1.2.9.1/metadata')->assertOk();
    }

    public function test_descartar_una_liga_o_mover_el_estudio_de_sede_cambia_el_acceso_al_instante(): void
    {
        [, $norte] = $this->scenario();
        $tecnicoNorte = $this->user(UserRole::TECNICO, $this->norte);
        $tecnicoTercera = $this->user(UserRole::TECNICO, $this->tercera);
        $this->assertTrue(ImagingScope::allowsUid($tecnicoNorte, '1.2.9.2'));

        // El estudio de la segunda sede pasa a la tercera.
        $norte->update(['branch_id' => $this->tercera->id]);
        $this->assertFalse(ImagingScope::allowsUid($tecnicoNorte, '1.2.9.2'));
        $this->assertTrue(ImagingScope::allowsUid($tecnicoTercera, '1.2.9.2'));

        // Descartado en la bandeja: sin ligas del PACS solo queda el estudio que lo tiene a mano (tercera sede).
        $pacs = PacsStudy::where('study_instance_uid', '1.2.9.2')->sole();
        app(PacsLinker::class)->discard($pacs, $this->user(UserRole::ADMIN, $this->branch), 'prueba');
        $this->assertSame(self::previousBranches('1.2.9.2'), self::sorted(ImagingScope::branchesOfUid('1.2.9.2')));
    }

    public function test_vincular_un_uid_a_mano_cambia_el_acceso_al_instante(): void
    {
        [, , $tercera] = $this->scenario();
        $tecnicoTercera = $this->user(UserRole::TECNICO, $this->tercera);
        $this->assertFalse(ImagingScope::allowsUid($tecnicoTercera, '1.2.9.7'));

        $tercera->update(['pacs_study_uid' => '1.2.9.7']);
        $this->assertTrue(ImagingScope::allowsUid($tecnicoTercera, '1.2.9.7'));
        // El UID que tenía antes deja de darle acceso.
        $this->assertFalse(ImagingScope::allowsUid($tecnicoTercera, '1.2.9.5'));
    }
}
