<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Doctor;
use App\Models\PriceList;
use App\Models\StudyType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Catálogos pesados de la lista de trabajo (C-1 de la prueba de carga): servicios (~3,100), médicos que
 * envían (~2,800) y la matriz de precios por convenio (~7,100). Iban completos en cada carga de /main
 * (2 MB de los 2.2 MB de la página). Ahora:
 *  - solo lo que la pantalla usa (id y nombre de servicios y médicos);
 *  - memorizados CACHE_SECONDS y olvidados al editar un servicio, un médico, un precio o una unidad
 *    (AppServiceProvider::forgetWorklistCatalogsOnChange);
 *  - como prop diferida de Inertia (`heavyCatalogs`): llegan después de pintar la lista, y los filtros y
 *    búsquedas no los vuelven a pedir.
 */
final class WorklistCatalogs
{
    public const CACHE_SECONDS = 600;

    private const PREFIX = 'worklist.catalogs.v1.';

    /**
     * Servicios activos que se ofrecen en la unidad (todos si no tiene catálogo restringido).
     *
     * @return list<array{id: int, name: string}>
     */
    public static function studyTypes(?int $branchId): array
    {
        return Cache::remember(self::studyTypesKey($branchId), self::CACHE_SECONDS, fn () => StudyType::query()
            ->where('active', true)->offeredAt($branchId)->orderBy('study_types.id')
            ->get(['study_types.id', 'study_types.name'])->toArray());
    }

    /** @return list<array{id: int, name: string}> médicos que envían, activos */
    public static function doctors(): array
    {
        return Cache::remember(self::PREFIX.'doctors', self::CACHE_SECONDS, fn () => Doctor::active()
            ->orderBy('id')->get(['id', 'name'])->toArray());
    }

    /**
     * Precio de cada servicio por convenio: [study_type_id => [payer_id => precio]]. Solo para quien ve
     * dinero (lo decide el controlador).
     *
     * @return array<int, array<int, float>>
     */
    public static function pricingMatrix(): array
    {
        return Cache::remember(self::PREFIX.'pricing', self::CACHE_SECONDS, fn () => PriceList::query()
            ->orderBy('id')->get(['study_type_id', 'payer_id', 'price'])
            ->groupBy('study_type_id')
            ->map(fn ($group) => $group->keyBy('payer_id')->map(fn ($item) => (float) $item->price))
            ->toArray());
    }

    /** Olvida los catálogos memorizados al confirmar la transacción en curso (o en el acto, sin ella). */
    public static function flush(): void
    {
        DB::afterCommit(function () {
            Cache::forget(self::PREFIX.'doctors');
            Cache::forget(self::PREFIX.'pricing');
            Cache::forget(self::studyTypesKey(null));
            foreach (Branch::query()->pluck('id') as $branchId) {
                Cache::forget(self::studyTypesKey((int) $branchId));
            }
        });
    }

    private static function studyTypesKey(?int $branchId): string
    {
        return self::PREFIX.'study_types.'.($branchId ?? 'todas');
    }
}
