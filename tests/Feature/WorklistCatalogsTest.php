<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\PriceList;
use App\Models\StudyType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Lista de trabajo ligera (C-1 de la prueba de carga): los catálogos pesados (servicios, médicos que
 * envían y precios por convenio) llegan como prop diferida y memorizada, y los filtros recargan solo la
 * lista y sus totales. La memoria se olvida al editar un catálogo. Todo ficticio.
 */
class WorklistCatalogsTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const LIST_PROPS = 'studies,kpis,filters,loyalty';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    /** Petición parcial de Inertia como la que hace el navegador (filtros o carga diferida). */
    private function partial(string $url, string $only, string $version): TestResponse
    {
        return $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Inertia-Partial-Component' => 'Worklist',
            'X-Inertia-Partial-Data' => $only,
        ])->get($url);
    }

    private function version(): string
    {
        return (string) $this->get('/main')->viewData('page')['version'];
    }

    /** Consultas SQL que hace una petición. @return \Illuminate\Support\Collection<int, string> */
    private function queriesOf(callable $request): \Illuminate\Support\Collection
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        return $queries;
    }

    public function test_la_primera_carga_no_trae_los_catalogos_pesados_y_llegan_diferidos(): void
    {
        $doctor = Doctor::create(['name' => 'Dra. Ficticia Envía', 'active' => true, 'specialty' => 'Medicina interna']);
        Doctor::create(['name' => 'Dr. Inactivo', 'active' => false]);
        PriceList::create(['study_type_id' => $this->studyType->id, 'payer_id' => $this->payer->id, 'price' => 1234.5]);
        $study = $this->studyIn($this->main, StudyStatus::EN_PROCESO);

        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->get('/main')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Worklist')
                ->where('studies.0.id', $study->id)
                ->has('catalogs.payers')->has('catalogs.branches')->has('catalogs.paymentMethods')
                ->missing('catalogs.studyTypes')->missing('catalogs.doctors')->missing('catalogs.pricingMatrix')
                ->missing('heavyCatalogs')
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    // Solo lo que la pantalla usa: id y nombre.
                    ->where('heavyCatalogs.doctors', [['id' => $doctor->id, 'name' => 'Dra. Ficticia Envía']])
                    ->where('heavyCatalogs.studyTypes', [['id' => $this->studyType->id, 'name' => 'RM de prueba']])
                    ->where("heavyCatalogs.pricingMatrix.{$this->studyType->id}.{$this->payer->id}", fn ($p) => (float) $p === 1234.5)
                    ->missing('studies')->missing('catalogs')));
    }

    public function test_la_carga_diferida_no_vuelve_a_armar_la_lista_y_la_segunda_vez_sale_de_memoria(): void
    {
        Doctor::create(['name' => 'Dra. Ficticia Envía', 'active' => true]);
        $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $version = $this->version();

        $first = $this->queriesOf(fn () => $this->partial('/main', 'heavyCatalogs', $version)->assertOk()->assertJsonPath('props.heavyCatalogs.doctors.0.name', 'Dra. Ficticia Envía'));
        $this->assertFalse($first->contains(fn ($sql) => str_contains($sql, 'order by "study_date" desc')), 'no arma la lista de estudios');
        $this->assertTrue($first->contains(fn ($sql) => str_contains($sql, 'from "doctors"')));

        $second = $this->queriesOf(fn () => $this->partial('/main', 'heavyCatalogs', $version)->assertOk());
        foreach (['from "doctors"', 'from "study_types"', 'from "price_list"'] as $table) {
            $this->assertFalse($second->contains(fn ($sql) => str_contains($sql, $table)), "memorizado: sin consultar {$table}");
        }
        $this->assertFalse($second->contains(fn ($sql) => str_contains($sql, 'from "payers" where "active"')), 'sin los catálogos ligeros');
    }

    public function test_un_filtro_recarga_solo_la_lista_sin_catalogos(): void
    {
        $this->studyIn($this->main, StudyStatus::EN_PROCESO);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $version = $this->version();

        $queries = $this->queriesOf(function () use ($version) {
            $props = $this->partial('/main?status='.StudyStatus::EN_PROCESO->value, self::LIST_PROPS, $version)->assertOk()->json('props');
            $this->assertSame(['filters', 'kpis', 'loyalty', 'studies'], collect(array_keys($props))
                ->intersect(['filters', 'kpis', 'loyalty', 'studies', 'catalogs', 'heavyCatalogs', 'showMoney'])->sort()->values()->all());
            $this->assertCount(1, $props['studies']);
            $this->assertSame((string) StudyStatus::EN_PROCESO->value, (string) $props['filters']['status']);
        });

        // Las consultas de los catálogos (las de la lista cargan sus propias relaciones por id).
        foreach (['from "doctors" where "active"', '"study_types"."name" from "study_types"', 'from "price_list"',
            'from "payers" where "active"', 'from "discount_reasons"'] as $catalog) {
            $this->assertFalse($queries->contains(fn ($sql) => str_contains($sql, $catalog)), "sin catálogos: {$catalog}");
        }
    }

    public function test_el_tecnico_no_recibe_precios_aunque_esten_memorizados(): void
    {
        PriceList::create(['study_type_id' => $this->studyType->id, 'payer_id' => $this->payer->id, 'price' => 900]);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main))->get('/main')
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $r) => $r->has("heavyCatalogs.pricingMatrix.{$this->studyType->id}")));

        $this->actingAs($this->staff(UserRole::TECNICO, $this->main))->get('/main')
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $r) => $r->where('heavyCatalogs.pricingMatrix', [])));
    }

    public function test_editar_un_catalogo_olvida_lo_memorizado(): void
    {
        $price = PriceList::create(['study_type_id' => $this->studyType->id, 'payer_id' => $this->payer->id, 'price' => 900]);
        $this->actingAs($this->staff(UserRole::RECEPCION, $this->main));
        $load = fn (callable $assert) => $this->get('/main')->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $r) => $assert($r)));

        $load(fn (Assert $r) => $r->has('heavyCatalogs.doctors', 0)->has('heavyCatalogs.studyTypes', 1));

        // Médico nuevo (p. ej. dado de alta al registrar un estudio), servicio nuevo y precio cambiado.
        $doctor = Doctor::create(['name' => 'Dr. Recién Dado de Alta', 'active' => true]);
        $nuevo = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'RM nueva', 'active' => true]);
        $price->update(['price' => 950]);

        $load(fn (Assert $r) => $r->where('heavyCatalogs.doctors.0.id', $doctor->id)
            ->where('heavyCatalogs.studyTypes.1.id', $nuevo->id)
            ->where("heavyCatalogs.pricingMatrix.{$this->studyType->id}.{$this->payer->id}", fn ($p) => (float) $p === 950.0));

        // Baja de un médico.
        $doctor->update(['active' => false]);
        $load(fn (Assert $r) => $r->has('heavyCatalogs.doctors', 0));
    }

    public function test_cada_unidad_ve_los_servicios_que_ofrece_y_al_cambiar_su_lista_se_olvida(): void
    {
        $soloMain = StudyType::create(['modality_id' => $this->modality->id, 'name' => 'Solo en la principal', 'active' => true]);
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $recepcionMain = $this->staff(UserRole::RECEPCION, $this->main);
        $studyTypesOf = fn ($user, callable $assert) => $this->actingAs($user)->get('/main')
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $r) => $assert($r)));

        // Antes de restringir, la principal ofrece todo (y queda memorizado).
        $studyTypesOf($recepcionMain, fn (Assert $r) => $r->has('heavyCatalogs.studyTypes', 2));

        // El Administrador restringe el catálogo de la principal desde Catálogos › Unidades.
        $save = fn (array $ids) => $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'id' => $this->main->id, 'name' => $this->main->name, 'catalog_restricted' => true, 'study_type_ids' => $ids,
        ])->assertSessionHasNoErrors();
        $save([$soloMain->id]);

        $studyTypesOf($recepcionMain, fn (Assert $r) => $r->where('heavyCatalogs.studyTypes', [['id' => $soloMain->id, 'name' => 'Solo en la principal']]));
        $studyTypesOf($this->staff(UserRole::RECEPCION, $this->other), fn (Assert $r) => $r->has('heavyCatalogs.studyTypes', 2));

        // Cambiar la lista de servicios de la unidad también se ve al instante.
        $save([$soloMain->id, $this->studyType->id]);
        $studyTypesOf($recepcionMain, fn (Assert $r) => $r->has('heavyCatalogs.studyTypes', 2));
    }
}
