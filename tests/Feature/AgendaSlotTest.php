<?php

namespace Tests\Feature;

use App\Enums\StudyStatus;
use App\Enums\UserRole;
use App\Models\AgendaBlock;
use App\Models\BranchHour;
use App\Models\Study;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/**
 * Agenda real por unidad y equipo (paso 4 del diseño de sucursales): horario de
 * la unidad, bloqueos, capacidad del equipo y duración del estudio. Sin horario capturado la agenda
 * se comporta como antes.
 */
class AgendaSlotTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    private User $recepcion;

    private CarbonImmutable $monday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->recepcion = $this->staff(UserRole::RECEPCION, $this->main);
        $this->monday = CarbonImmutable::now()->next(CarbonImmutable::MONDAY)->setTime(10, 0);
    }

    private function book(CarbonImmutable $start, int $minutes = 30, array $extra = [])
    {
        return $this->actingAs($this->recepcion)->post(route('agenda.store'), $this->appointment($this->main, [
            'study_date' => $start->toDateTimeString(),
            'scheduled_end' => $start->addMinutes($minutes)->toDateTimeString(),
            ...$extra,
        ]));
    }

    private function weekdaysHours(): void
    {
        foreach (range(1, 5) as $d) {
            BranchHour::create(['branch_id' => $this->main->id, 'weekday' => $d, 'opens_at' => '07:00', 'closes_at' => '19:00']);
        }
    }

    public function test_sin_horario_capturado_no_se_valida_horario(): void
    {
        $this->book($this->monday->setTime(22, 30))->assertSessionHasNoErrors();
        $this->assertSame(1, Study::count());
    }

    public function test_con_horario_la_cita_cabe_en_el_horario_del_dia(): void
    {
        $this->weekdaysHours();

        $this->book($this->monday->next(CarbonImmutable::SUNDAY)->setTime(10, 0))->assertSessionHasErrors('study_date');
        $this->book($this->monday->setTime(18, 45))->assertSessionHasErrors('study_date');
        $this->book($this->monday->setTime(6, 30))->assertSessionHasErrors('study_date');
        $this->assertSame(0, Study::count());

        $this->book($this->monday->setTime(7, 0))->assertSessionHasNoErrors();
        $this->book($this->monday->setTime(18, 30))->assertSessionHasNoErrors();
        $this->assertSame(2, Study::count());
    }

    public function test_un_bloqueo_de_la_unidad_o_del_equipo_aparta_el_rango(): void
    {
        $rm = $this->equipmentIn($this->main, 'RM-1');
        $otro = $this->equipmentIn($this->main, 'RM-2');
        AgendaBlock::create(['branch_id' => $this->main->id, 'equipment_id' => $otro->id, 'reason' => 'Mantenimiento',
            'starts_at' => $this->monday, 'ends_at' => $this->monday->addHour()]);

        // El bloqueo de otro equipo no aparta este.
        $this->book($this->monday, 30, ['equipment_id' => $rm->id])->assertSessionHasNoErrors();
        $this->book($this->monday, 30, ['equipment_id' => $otro->id])->assertSessionHasErrors('study_date');

        // Un bloqueo de toda la unidad aparta todos los equipos y las citas sin equipo.
        AgendaBlock::create(['branch_id' => $this->main->id, 'reason' => 'Día cerrado',
            'starts_at' => $this->monday->setTime(12, 0), 'ends_at' => $this->monday->setTime(14, 0)]);
        $this->book($this->monday->setTime(13, 0))->assertSessionHasErrors('study_date');
        $this->assertSame(1, Study::count());
    }

    public function test_la_capacidad_del_equipo_impide_empalmes(): void
    {
        $rm = $this->equipmentIn($this->main, 'RM-1');

        $this->book($this->monday, 60, ['equipment_id' => $rm->id])->assertSessionHasNoErrors();
        $this->book($this->monday->addMinutes(30), 30, ['equipment_id' => $rm->id])->assertSessionHasErrors('equipment_id');
        // Justo al terminar la anterior sí cabe; sin equipo no ocupa capacidad.
        $this->book($this->monday->addMinutes(60), 30, ['equipment_id' => $rm->id])->assertSessionHasNoErrors();
        $this->book($this->monday->addMinutes(30))->assertSessionHasNoErrors();
        $this->assertSame(3, Study::count());

        // Una cita cancelada libera el lugar.
        Study::where('equipment_id', $rm->id)->orderBy('study_date')->first()->update(['status' => StudyStatus::CANCELADO]);
        $this->book($this->monday->addMinutes(15), 30, ['equipment_id' => $rm->id])->assertSessionHasNoErrors();
    }

    public function test_un_equipo_con_capacidad_dos_acepta_dos_citas_simultaneas(): void
    {
        $us = $this->equipmentIn($this->main, 'US-1');
        $us->update(['capacity' => 2]);

        $this->book($this->monday, 30, ['equipment_id' => $us->id])->assertSessionHasNoErrors();
        $this->book($this->monday, 30, ['equipment_id' => $us->id])->assertSessionHasNoErrors();
        $this->book($this->monday, 30, ['equipment_id' => $us->id])->assertSessionHasErrors('equipment_id');
    }

    public function test_sin_fin_la_cita_dura_lo_que_suman_sus_estudios(): void
    {
        $this->studyType->update(['duration_minutes' => 45]);
        $data = $this->appointment($this->main, ['study_date' => $this->monday->toDateTimeString()]);
        unset($data['scheduled_end']);

        $this->actingAs($this->recepcion)->post(route('agenda.store'), $data)->assertSessionHasNoErrors();
        $this->assertSame($this->monday->addMinutes(45)->toDateTimeString(), Study::sole()->scheduled_end->toDateTimeString());
    }

    public function test_el_admin_captura_horario_de_la_unidad_y_duracion_del_estudio(): void
    {
        $admin = $this->staff(UserRole::ADMIN, $this->main);

        $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'id' => $this->main->id, 'name' => $this->main->name,
            'hours' => [['weekday' => 1, 'opens_at' => '07:00', 'closes_at' => '19:00'], ['weekday' => 6, 'opens_at' => '08:00', 'closes_at' => '14:00']],
        ])->assertSessionHasNoErrors();
        $this->assertSame([1, 6], $this->main->hours()->pluck('weekday')->all());

        // El horario se reemplaza completo; el cierre va después de la apertura.
        $this->actingAs($admin)->post(route('catalogs.branches.store'), [
            'id' => $this->main->id, 'name' => $this->main->name, 'hours' => [['weekday' => 2, 'opens_at' => '19:00', 'closes_at' => '07:00']],
        ])->assertSessionHasErrors('hours.0.closes_at');
        $this->actingAs($admin)->post(route('catalogs.branches.store'), ['id' => $this->main->id, 'name' => $this->main->name, 'hours' => []])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, $this->main->hours()->count());

        $this->actingAs($admin)->post(route('catalogs.services.store'), [
            'id' => $this->studyType->id, 'name' => $this->studyType->name, 'modality_id' => $this->modality->id,
            'is_interpretable' => true, 'active' => true, 'duration_minutes' => 50,
        ])->assertSessionHasNoErrors();
        $this->assertSame(50, $this->studyType->fresh()->duration_minutes);
    }
}
