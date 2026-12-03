<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ExpenseEntry;
use App\Models\IncomeEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Finanzas: la columna «Categoría» muestra el nombre y no el código entero de `type` (inventario del demo,
 * 2026-11-23). Datos ficticios.
 */
class FinanzasCategoriaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_la_categoria_llega_con_nombre(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);
        $hoy = now();

        IncomeEntry::create(['branch_id' => $this->main->id, 'user_id' => $admin->id, 'amount' => 100,
            'concept' => 'Cobro ficticio', 'type' => 3, 'entry_date' => $hoy]);
        IncomeEntry::create(['branch_id' => $this->main->id, 'user_id' => $admin->id, 'amount' => 50,
            'concept' => 'Código desconocido', 'type' => 99, 'entry_date' => $hoy]);
        ExpenseEntry::create(['branch_id' => $this->main->id, 'user_id' => $admin->id, 'amount' => 20,
            'concept' => 'Renta ficticia', 'type' => 7, 'entry_date' => $hoy]);

        $this->actingAs($admin)
            ->get(route('finances.index', ['start_date' => $hoy->toDateString(), 'end_date' => $hoy->toDateString()]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('incomeEntries', fn ($rows) => collect($rows)->pluck('type_label')->sort()->values()->all()
                    === ['Cobro de estudios', 'Otro'])
                ->where('expenseEntries.0.type_label', 'Renta'));
    }

    public function test_un_movimiento_manual_guarda_codigo_y_muestra_su_nombre(): void
    {
        $admin = $this->staff(UserRole::ADMIN, null);

        $this->actingAs($admin)->post(route('finances.entries.store'), [
            'mode' => 'expense', 'amount' => 10, 'concept' => 'Caja chica ficticia',
            'branch_id' => $this->main->id, 'entry_date' => now()->toDateString(), 'type' => 'petty_cash',
        ])->assertRedirect();

        $this->assertSame(5, (int) ExpenseEntry::first()->type);

        $this->actingAs($admin)->get(route('finances.index'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('expenseEntries.0.type_label', 'Caja chica'));
    }
}
