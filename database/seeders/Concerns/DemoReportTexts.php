<?php

namespace Database\Seeders\Concerns;

use Illuminate\Support\Str;

/**
 * Textos ficticios de interpretación que CORRESPONDEN al estudio (modalidad y región), con técnica, hallazgos
 * e impresión separados. Antes los demos sembraban frases al azar («silueta cardiomediastinal» en una TC de
 * cráneo) y un radiólogo lo nota en segundos (hallazgo del betatester, 2026-11-02). Todo es inventado.
 */
final class DemoReportTexts
{
    /** [modalidades, palabras del nombre del estudio, técnica, hallazgos, impresión] — el primero que coincide gana. */
    private const TEXTOS = [
        [['RX', 'CR', 'DX'], ['tórax', 'torax'], 'Proyección posteroanterior de tórax en bipedestación.', 'Campos pulmonares bien ventilados, sin consolidaciones ni nódulos. Silueta cardiomediastinal de tamaño normal. Senos costodiafragmáticos libres. Estructuras óseas sin alteraciones.', 'Radiografía de tórax sin alteraciones.'],
        // Abdomen antes que lo osteoarticular: «abdomen de pie» no es un estudio del pie.
        [['RX', 'CR', 'DX'], ['abdomen'], 'Radiografía de abdomen en bipedestación y decúbito.', 'Patrón de gas intestinal de distribución habitual, sin dilatación de asas ni niveles hidroaéreos. Sin aire libre subdiafragmático. Sin calcificaciones patológicas.', 'Abdomen sin datos radiológicos de oclusión ni perforación.'],
        [['RX', 'CR', 'DX'], ['senos'], 'Proyecciones de Waters y Caldwell.', 'Senos paranasales neumatizados, sin engrosamiento mucoso ni niveles hidroaéreos. Septum nasal central.', 'Senos paranasales sin alteraciones.'],
        [['RX', 'CR', 'DX'], ['rodilla'], 'Proyecciones anteroposterior y lateral de rodilla.', 'Alineación conservada. Espacios articulares femorotibiales simétricos. Sin trazos de fractura ni lesiones líticas o blásticas. Tejidos blandos sin aumento de volumen.', 'Rodilla sin alteraciones óseas agudas.'],
        [['RX', 'CR', 'DX'], ['columna', 'lumbar', 'cervical'], 'Proyecciones anteroposterior y lateral de columna.', 'Alineación vertebral conservada. Cuerpos vertebrales de altura normal. Discreta disminución del espacio intervertebral L5-S1. Sin listesis.', 'Cambios degenerativos discretos. Sin fracturas.'],
        [['RX', 'CR', 'DX'], ['mano', 'pelvis', 'cadera', 'hombro', 'tobillo', 'pie', 'ósea', 'osea'], 'Proyecciones convencionales de la región solicitada.', 'Mineralización ósea conservada. Superficies articulares congruentes. Sin trazos de fractura ni luxación.', 'Estudio radiográfico sin alteraciones agudas.'],
        [['US'], ['obst'], 'Ultrasonido obstétrico transabdominal.', 'Producto único vivo, frecuencia cardiaca fetal de 145 lpm. Biometría acorde a la edad gestacional por fecha de última menstruación. Placenta posterior, grado I. Líquido amniótico normal.', 'Embarazo único vivo de evolución normal.'],
        [['US'], ['tiroid'], 'Ultrasonido de tiroides con transductor lineal de alta frecuencia y Doppler color.', 'Glándula tiroides de forma y tamaño normales, ecotextura homogénea. Sin nódulos. Vascularidad conservada. Sin adenopatías cervicales.', 'Ultrasonido de tiroides sin alteraciones.'],
        [['US'], ['mama', 'mamario'], 'Ultrasonido mamario bilateral con transductor lineal.', 'Tejido fibroglandular de distribución habitual. Sin masas sólidas ni quistes complejos. Axilas sin adenopatías.', 'BI-RADS 1: estudio negativo.'],
        [['US'], ['pélv', 'pelv', 'endovaginal'], 'Ultrasonido pélvico.', 'Útero en anteversión de tamaño normal, endometrio de 7 mm acorde a la fase del ciclo. Ovarios de tamaño y morfología normales. Sin líquido libre.', 'Ultrasonido pélvico sin alteraciones.'],
        [['US'], ['renal', 'vesical', 'próst', 'prost'], 'Ultrasonido renal y vesical.', 'Riñones de tamaño y ecogenicidad normales, sin litiasis ni dilatación de sistemas colectores. Vejiga de paredes delgadas. Próstata de volumen normal.', 'Estudio sin alteraciones.'],
        [['US'], ['doppler', 'carot'], 'Ultrasonido Doppler dúplex color.', 'Flujo fásico y simétrico, sin trombos intraluminales. Velocidades dentro de límites normales. Sin placas significativas.', 'Doppler sin evidencia de trombosis ni estenosis significativa.'],
        [['US'], [], 'Ultrasonido abdominal con transductor convexo.', 'Hígado de tamaño y ecogenicidad normales. Vesícula de paredes delgadas sin litos. Vía biliar no dilatada. Páncreas, bazo y riñones sin alteraciones.', 'Ultrasonido sin alteraciones.'],
        [['TC', 'CT'], ['cráneo', 'craneo', 'cerebro', 'cabeza'], 'Tomografía de cráneo simple, cortes axiales de 5 mm con reconstrucciones multiplanares.', 'Parénquima cerebral de densidad normal. Sin colecciones intra ni extraaxiales. Sistema ventricular de tamaño normal. Línea media centrada. Calota íntegra.', 'Tomografía de cráneo sin hallazgos agudos.'],
        [['TC', 'CT'], ['tórax', 'torax'], 'Tomografía de tórax simple con ventana pulmonar y mediastinal.', 'Parénquima pulmonar sin nódulos ni consolidaciones. Vía aérea permeable. Mediastino sin adenopatías. Sin derrame pleural.', 'Tomografía de tórax sin alteraciones.'],
        [['TC', 'CT'], ['coronari', 'angio'], 'Angiotomografía coronaria con sincronización cardiaca y medio de contraste.', 'Calcio coronario de 0 unidades Agatston. Arterias coronarias de origen y trayecto normales, sin placas ni estenosis.', 'Angiotomografía coronaria sin enfermedad aterosclerótica.'],
        [['TC', 'CT'], [], 'Tomografía con cortes axiales y reconstrucciones multiplanares de la región solicitada.', 'Órganos de la región estudiada de forma, tamaño y densidad normales. Sin colecciones ni masas. Estructuras óseas sin lesiones.', 'Estudio tomográfico sin alteraciones.'],
        [['RM', 'MR'], ['rodilla'], 'Resonancia magnética de rodilla en secuencias T1, DP con supresión grasa y T2.', 'Meniscos de morfología y señal normales. Ligamentos cruzados y colaterales íntegros. Cartílago articular conservado. Derrame articular mínimo.', 'Resonancia de rodilla sin lesiones meniscoligamentarias.'],
        [['RM', 'MR'], ['cerebro', 'cráneo', 'craneo'], 'Resonancia magnética de cerebro en secuencias T1, T2, FLAIR y difusión.', 'Sustancia blanca y gris de señal normal. Sin restricción a la difusión. Sistema ventricular simétrico. Sin efecto de masa.', 'Resonancia de cerebro sin alteraciones.'],
        [['RM', 'MR'], ['columna', 'lumbar', 'cervical'], 'Resonancia magnética de columna en secuencias sagitales y axiales T1 y T2.', 'Deshidratación discal L4-L5 y L5-S1 con protrusión central leve sin compromiso radicular. Conducto raquídeo de amplitud normal.', 'Discopatía degenerativa leve L4-S1.'],
        [['RM', 'MR'], [], 'Resonancia magnética en secuencias potenciadas en T1 y T2 de la región solicitada.', 'Estructuras de la región estudiada de morfología y señal normales. Sin lesiones focales ni colecciones.', 'Resonancia sin alteraciones.'],
        [['MG'], [], 'Mastografía digital bilateral en proyecciones craneocaudal y oblicua mediolateral.', 'Mamas de patrón fibroglandular disperso (ACR B). Sin masas, distorsiones ni microcalcificaciones sospechosas. Axilas sin adenopatías.', 'BI-RADS 1: estudio negativo. Control anual.'],
        [['DO'], [], 'Densitometría ósea por DXA de columna lumbar y cadera.', 'Columna lumbar L1-L4 con T-score de -1.2. Cuello femoral con T-score de -1.0.', 'Osteopenia leve según criterios de la OMS.'],
        [['MN'], [], 'Gammagrama con radiofármaco y adquisición planar y SPECT.', 'Distribución homogénea del radiofármaco, sin zonas de hipercaptación ni defectos focales.', 'Gammagrama sin alteraciones.'],
    ];

    /** @return array{tecnica: string, text: string, impresion: string} */
    public static function for(?string $modalityCode, ?string $studyName): array
    {
        $codigo = strtoupper((string) $modalityCode);
        $nombre = Str::lower((string) $studyName);
        foreach (self::TEXTOS as [$modalidades, $palabras, $tecnica, $hallazgos, $impresion]) {
            if (! in_array($codigo, $modalidades, true)) {
                continue;
            }
            if ($palabras === [] || collect($palabras)->contains(fn ($p) => str_contains($nombre, $p))) {
                return ['tecnica' => $tecnica, 'text' => $hallazgos, 'impresion' => $impresion];
            }
        }

        return [
            'tecnica' => 'Estudio realizado con la técnica habitual de la región solicitada.',
            'text' => 'Estructuras evaluadas de morfología y características normales. Sin hallazgos agudos.',
            'impresion' => 'Estudio sin alteraciones.',
        ];
    }
}
