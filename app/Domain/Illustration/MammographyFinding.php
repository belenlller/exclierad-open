<?php

namespace App\Domain\Illustration;

/**
 * Tipos de hallazgo que se pueden ilustrar en una mastografía.
 *
 * Cada combinación de hallazgo y etapa tiene dos textos:
 *  - `typicalDescription()`: en español, para el radiólogo y la paciente. Describe cómo SUELE verse
 *    ese tipo de hallazgo en esa etapa, en general (léxico BI-RADS), nunca el caso de la paciente.
 *  - `modelInstruction()`: en inglés, la parte de la instrucción al modelo que dice qué dibujar
 *    dentro de la zona. Se archiva literal junto con el resto del prompt.
 *
 * Los tamaños se expresan respecto al círculo marcado, no en milímetros: el modelo no conoce el
 * espaciado de píxel del recorte y un «8 mm» inventado sería engañoso.
 */
enum MammographyFinding: string
{
    case MICROCALCIFICACIONES = 'microcalcificaciones';
    case MASA = 'masa';
    case DISTORSION = 'distorsion';

    public function label(): string
    {
        return match ($this) {
            self::MICROCALCIFICACIONES => 'Microcalcificaciones agrupadas',
            self::MASA => 'Masa o nódulo',
            self::DISTORSION => 'Distorsión de la arquitectura',
        };
    }

    /** Nombre del hallazgo en la instrucción al modelo. */
    public function modelName(): string
    {
        return match ($this) {
            self::MICROCALCIFICACIONES => 'grouped microcalcifications',
            self::MASA => 'breast mass',
            self::DISTORSION => 'architectural distortion',
        };
    }

    public function typicalDescription(IllustrationStage $stage): string
    {
        return match ($this) {
            self::MICROCALCIFICACIONES => match ($stage) {
                IllustrationStage::INICIAL => 'Suele verse como un grupo pequeño de puntos blancos muy finos, redondos y de tamaño parecido.',
                IllustrationStage::INTERMEDIA => 'Suele verse como un grupo más visible y numeroso de puntos finos, algunos de forma y tamaño irregulares.',
                IllustrationStage::AVANZADA => 'Suele verse como muchas calcificaciones finas de formas variadas, algunas lineales o ramificadas, siguiendo un trayecto.',
            },
            self::MASA => match ($stage) {
                IllustrationStage::INICIAL => 'Suele verse como un nódulo pequeño, ovalado y de bordes lisos, con densidad parecida al tejido vecino.',
                IllustrationStage::INTERMEDIA => 'Suele verse como una masa más grande, de forma irregular y con bordes en parte poco definidos.',
                IllustrationStage::AVANZADA => 'Suele verse como una masa grande y densa, de forma irregular, con prolongaciones finas (espículas) hacia el tejido vecino.',
            },
            self::DISTORSION => match ($stage) {
                IllustrationStage::INICIAL => 'Suele verse como líneas finas que convergen hacia un punto, sin una masa visible en el centro.',
                IllustrationStage::INTERMEDIA => 'Suele verse como líneas que convergen más marcadas, que jalan el tejido de alrededor hacia el centro.',
                IllustrationStage::AVANZADA => 'Suele verse como una densidad central con espículas prominentes y retracción marcada del tejido de alrededor.',
            },
        };
    }

    /** Qué dibujar dentro del círculo (inglés, archivado literal). */
    public function modelInstruction(IllustrationStage $stage): string
    {
        return match ($this) {
            self::MICROCALCIFICACIONES => match ($stage) {
                IllustrationStage::INICIAL => 'add a small, faint cluster of five to eight tiny punctate bright microcalcifications, round and fairly uniform in size, grouped near the center of the circle.',
                IllustrationStage::INTERMEDIA => 'add a more conspicuous cluster of fifteen to twenty-five fine bright microcalcifications, some amorphous and heterogeneous in size and shape, spread over about half of the circle.',
                IllustrationStage::AVANZADA => 'add numerous fine pleomorphic and fine linear branching bright microcalcifications in a segmental distribution across most of the circle, with a subtle ill-defined increase of the surrounding density.',
            },
            self::MASA => match ($stage) {
                IllustrationStage::INICIAL => 'add a small oval, circumscribed mass with smooth margins and density similar to the surrounding tissue, about one quarter of the circle diameter.',
                IllustrationStage::INTERMEDIA => 'add an irregular mass with partially indistinct margins, slightly denser than the surrounding tissue, about half of the circle diameter.',
                IllustrationStage::AVANZADA => 'add a high-density irregular mass with spiculated margins, about two thirds of the circle diameter, with thin spicules radiating into the surrounding tissue but staying inside the circle.',
            },
            self::DISTORSION => match ($stage) {
                IllustrationStage::INICIAL => 'add a subtle architectural distortion: a few thin straight lines converging toward a central point, without a visible central mass.',
                IllustrationStage::INTERMEDIA => 'add an evident architectural distortion: thin radiating spicules converging toward a central point with retraction of the adjacent tissue lines and minimal central density.',
                IllustrationStage::AVANZADA => 'add a marked architectural distortion with a central spiculated density, prominent radiating spicules and retraction of the surrounding fibroglandular tissue, all inside the circle.',
            },
        };
    }

    /** Catálogo para la pantalla: claves, etiquetas y descripciones típicas por etapa. */
    public static function catalog(): array
    {
        return array_map(fn (self $f) => [
            'key' => $f->value,
            'label' => $f->label(),
            'stages' => array_map(fn (IllustrationStage $s) => [
                'key' => $s->value,
                'label' => $s->label(),
                'typical' => $f->typicalDescription($s),
            ], IllustrationStage::cases()),
        ], self::cases());
    }
}
