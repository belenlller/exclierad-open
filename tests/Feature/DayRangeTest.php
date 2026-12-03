<?php

namespace Tests\Feature;

use App\Support\DayRange;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DayRange filtra por día sin DATE(col) (para que MySQL use el índice de study_date) y debe dar
 * exactamente lo mismo que whereDate, incluidos los bordes del día y los valores que no son una fecha.
 */
class DayRangeTest extends TestCase
{
    use RefreshDatabase;

    private const ROWS = [
        '2026-11-22 23:59:59',
        '2026-11-23 00:00:00',
        '2026-11-23 09:30:00',
        '2026-11-23 23:59:59',
        '2026-11-24 00:00:00',
        '2026-11-24 12:00:00',
        '2026-12-01 08:00:00',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('day_range_probe', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at')->nullable();
        });
        foreach (self::ROWS as $at) {
            DB::table('day_range_probe')->insert(['at' => $at]);
        }
        DB::table('day_range_probe')->insert(['at' => null]);
    }

    /** @return list<int> */
    private function ids(callable $apply): array
    {
        return $apply(DB::table('day_range_probe'))->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function test_desde_y_hasta_dan_lo_mismo_que_where_date(): void
    {
        $cases = [
            ['2026-11-23', '2026-11-23'],
            ['2026-11-22', '2026-11-24'],
            ['2026-11-24', '2026-12-31'],
            ['2026-11-30', '2026-11-01'],
        ];
        foreach ($cases as [$from, $to]) {
            $expected = $this->ids(fn ($q) => $q->whereDate('at', '>=', $from)->whereDate('at', '<=', $to));
            $actual = $this->ids(fn ($q) => DayRange::until(DayRange::from($q, 'at', $from), 'at', $to));
            $this->assertSame($expected, $actual, "rango $from → $to");
        }
    }

    public function test_un_dia_con_carbon(): void
    {
        $day = Carbon::create(2026, 11, 23, 15, 0, 0);
        $this->assertSame(
            $this->ids(fn ($q) => $q->whereDate('at', $day)),
            $this->ids(fn ($q) => DayRange::on($q, 'at', $day)),
        );
        $this->assertCount(3, $this->ids(fn ($q) => DayRange::on($q, 'at', $day)));
    }

    public function test_lo_que_no_es_un_dia_sigue_por_where_date(): void
    {
        foreach (['', 'hoy', '2026-02-31', '2026-11-23 10:00'] as $raw) {
            $sql = DayRange::from(DB::table('day_range_probe'), 'at', $raw)->toSql();
            $this->assertSame(DB::table('day_range_probe')->whereDate('at', '>=', $raw)->toSql(), $sql, "valor «{$raw}»");
        }
        $this->assertStringNotContainsString('strftime', DayRange::from(DB::table('day_range_probe'), 'at', '2026-11-23')->toSql());
    }
}
