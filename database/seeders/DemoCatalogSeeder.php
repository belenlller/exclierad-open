<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Modality;
use App\Models\Payer;
use App\Models\PriceList;
use App\Models\StudyType;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;

/**
 * Catálogo de DEMOSTRACIÓN, 100 % ficticio: unidades, modalidades, convenios y un catálogo de
 * estudios estándar por modalidad (RX, US, TC, RM, MG, DO) con precios redondos inventados.
 * No proviene de ningún cliente.
 *
 * Precios: `price_list.price` es SIN IVA (el cobro hace × 1.16 en el servidor). Cada convenio
 * tiene su tarifa como DATO (factor sobre la tarifa de Público en General, redondeado a $10);
 * ninguna regla por nombre de convenio vive en código.
 *
 * Idempotente (firstOrCreate) y no destructivo: no toca precios ya capturados.
 */
class DemoCatalogSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    /** Unidades ficticias. */
    public const BRANCHES = [
        ['name' => 'Sucursal Centro', 'address' => 'Av. Demostración 100, Col. Centro'],
        ['name' => 'Sucursal Norte', 'address' => 'Calle Ejemplo 250, Col. Norte'],
        ['name' => 'Unidad Móvil', 'address' => 'Unidad móvil de estudios a domicilio'],
    ];

    /** Modalidades estándar: código → nombre. */
    public const MODALITIES = [
        'RX' => 'Radiografía',
        'US' => 'Ultrasonido',
        'TC' => 'Tomografía computada',
        'RM' => 'Resonancia magnética',
        'MG' => 'Mastografía',
        'DO' => 'Densitometría ósea',
    ];

    /** Convenios genéricos → factor sobre la tarifa de Público en General. */
    public const PAYERS = [
        'Público en General' => 1.00,
        'Aseguradora Demo' => 1.10,
        'Empresa Demo' => 0.90,
        'IMSS subrogación' => 0.80,
    ];

    /** Catálogo estándar: modalidad → [estudio => precio s/IVA de Público en General]. */
    public const STUDIES = [
        'RX' => [
            'Radiografía de tórax PA' => 400,
            'Radiografía de tórax PA y lateral' => 550,
            'Radiografía de abdomen de pie' => 450,
            'Radiografía de columna lumbar AP y lateral' => 650,
            'Radiografía de rodilla AP y lateral' => 450,
            'Radiografía de mano comparativa' => 400,
            'Radiografía de senos paranasales' => 450,
        ],
        'US' => [
            'Ultrasonido abdominal completo' => 900,
            'Ultrasonido pélvico' => 800,
            'Ultrasonido pélvico endovaginal' => 900,
            'Ultrasonido obstétrico' => 800,
            'Ultrasonido de tiroides' => 800,
            'Ultrasonido mamario bilateral' => 900,
            'Ultrasonido Doppler venoso de miembro inferior' => 1500,
        ],
        'TC' => [
            'Tomografía de cráneo simple' => 2500,
            'Tomografía de tórax simple' => 2800,
            'Tomografía de abdomen y pelvis contrastada' => 4500,
            'Tomografía de columna lumbar' => 3000,
            'Tomografía de senos paranasales' => 2200,
        ],
        'RM' => [
            'Resonancia magnética de cerebro simple' => 5500,
            'Resonancia magnética de columna lumbar' => 5800,
            'Resonancia magnética de rodilla' => 5000,
            'Resonancia magnética de pelvis' => 6000,
            'Resonancia magnética de abdomen superior' => 6500,
        ],
        'MG' => [
            'Mastografía bilateral de tamizaje' => 900,
            'Mastografía diagnóstica' => 1200,
        ],
        'DO' => [
            'Densitometría de columna y cadera' => 900,
            'Densitometría de cuerpo completo' => 1200,
        ],
    ];

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        foreach (self::BRANCHES as $b) {
            Branch::firstOrCreate(['name' => $b['name']], ['address' => $b['address']]);
        }

        $modalities = [];
        foreach (self::MODALITIES as $code => $name) {
            $modalities[$code] = Modality::firstOrCreate(['code' => $code], ['name' => $name]);
        }

        $payers = [];
        foreach (array_keys(self::PAYERS) as $name) {
            $payers[$name] = Payer::firstOrCreate(['name' => $name], ['active' => true]);
        }

        foreach (self::STUDIES as $code => $studies) {
            foreach ($studies as $name => $basePrice) {
                $type = StudyType::firstOrCreate(
                    ['name' => $name, 'modality_id' => $modalities[$code]->id],
                    ['is_interpretable' => true, 'active' => true],
                );

                foreach (self::PAYERS as $payerName => $factor) {
                    PriceList::firstOrCreate(
                        ['study_type_id' => $type->id, 'payer_id' => $payers[$payerName]->id],
                        ['price' => round($basePrice * $factor / 10) * 10],
                    );
                }
            }
        }
    }
}
