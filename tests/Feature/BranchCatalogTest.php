<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Study;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Ficha de la unidad (paso 1 del diseño de sucursales): la migración no toca los
 * datos existentes y solo marca como principal la unidad única; Catálogos → Unidades la edita solo
 * el Admin, con una sola principal, y una unidad inactiva ya no recibe citas.
 */
class BranchCatalogTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_10_25_100000_add_profile_fields_to_branches_table.php';

    // ── Migración ────────────────────────────────────────────────────────────

    public function test_la_migracion_marca_como_principal_la_unica_unidad_sin_tocar_sus_datos(): void
    {
        Branch::query()->delete();
        $migration = require database_path(self::MIGRATION);
        $migration->down();

        $id = DB::table('branches')->insertGetId(['name' => 'Unidad importada', 'created_at' => now(), 'updated_at' => now()]);
        $user = $this->staff(UserRole::RECEPCION, Branch::find($id));

        $migration->up();

        $branch = DB::table('branches')->find($id);
        $this->assertSame(1, (int) $branch->is_main);
        $this->assertSame('MAT', $branch->code);
        $this->assertSame(1, (int) $branch->active);
        $this->assertSame('Unidad importada', $branch->name);
        $this->assertSame($id, $user->fresh()->branch_id);
    }

    public function test_con_varias_unidades_la_migracion_no_escoge_principal(): void
    {
        $migration = require database_path(self::MIGRATION);
        $migration->down();
        $migration->up();

        $this->assertSame(0, DB::table('branches')->where('is_main', true)->count());
        $this->assertSame(0, DB::table('branches')->whereNotNull('code')->count());
    }

    // ── Catálogos → Unidades ─────────────────────────────────────────────────

    public function test_el_admin_da_de_alta_una_unidad_con_su_ficha(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'code' => 'nue', 'name' => 'Unidad nueva', 'short_name' => 'Nueva', 'address' => 'Calle 1',
            'phone' => '(614) 000 0000', 'whatsapp' => '526140000000', 'schedule_text' => 'L–V 7–19',
            'logo_path' => 'brands/demo/nueva.svg', 'is_main' => false, 'active' => true, 'sort_order' => 3,
        ])->assertSessionHasNoErrors();

        $branch = Branch::where('code', 'NUE')->sole();
        $this->assertSame('Nueva', $branch->displayShortName());
        $this->assertSame('brands/demo/nueva.svg', $branch->logo_path);
        $this->assertSame(1, AuditLog::where('action', 'BRANCH_CREATE')->where('model_id', $branch->id)->count());
    }

    public function test_solo_el_admin_edita_unidades(): void
    {
        $administrativo = $this->staff(UserRole::ADMINISTRATIVO, $this->main);

        $this->actingAs($administrativo)->post(route('catalogs.branches.store'), ['name' => 'Otra más'])->assertForbidden();
        $this->assertSame(2, Branch::count());
    }

    public function test_hay_una_sola_principal_y_no_se_desmarca_ni_se_desactiva(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->main->update(['is_main' => true]);

        // Marcar otra como principal desmarca la anterior.
        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->other->id, 'name' => $this->other->name, 'is_main' => true])
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->other->id], Branch::where('is_main', true)->pluck('id')->all());

        // La principal no se desmarca sola ni se desactiva.
        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->other->id, 'name' => $this->other->name, 'is_main' => false])
            ->assertSessionHasErrors('is_main');
        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->other->id, 'name' => $this->other->name, 'is_main' => true, 'active' => false])
            ->assertSessionHasErrors('active');
        $this->assertTrue($this->other->fresh()->is_main);
        $this->assertTrue($this->other->fresh()->active);
    }

    public function test_valida_whatsapp_clave_y_ruta_del_logotipo(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->main->update(['code' => 'PRI']);

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'name' => 'Con errores', 'code' => 'pri', 'whatsapp' => '+52 614', 'logo_path' => 'brands/../../.env',
        ])->assertSessionHasErrors(['code', 'whatsapp', 'logo_path']);
        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['name' => 'Fuera', 'logo_path' => '/etc/logo.png'])
            ->assertSessionHasErrors('logo_path');
    }

    public function test_una_unidad_inactiva_no_recibe_citas_ni_aparece_en_la_agenda(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);
        $this->other->update(['active' => false]);

        $this->actingAs($admin)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page->where('branches', fn ($b) => collect($b)->pluck('id')->all() === [$this->main->id]));
        $this->actingAs($admin)->post(route('agenda.store'), $this->appointment($this->other))->assertSessionHasErrors('branch_id');
        $this->assertSame(0, Study::count());
    }

    // ── Marca mínima por unidad ──────────────────────────────────────────────

    public function test_la_barra_muestra_el_nombre_corto_y_el_logotipo_de_la_unidad(): void
    {
        $this->other->update(['short_name' => 'Sede dos', 'logo_path' => 'brands/demo/sede-dos/logo.svg']);
        $recepcion = $this->staff(UserRole::RECEPCION, $this->other);

        $this->actingAs($recepcion)->get(route('agenda.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('branchScope.branches.0.short_name', 'Sede dos')
                ->where('branchScope.branches.0.logo_url', fn ($url) => str_ends_with((string) $url, '/brands/demo/sede-dos/logo.svg')));
    }
}
