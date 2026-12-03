<?php

namespace Database\Seeders\Concerns;

use App\Support\DemoAccess;

/**
 * Seeders de DEMOSTRACIÓN: con la base en vivo (ajuste `clinic_live`) no siembran nada.
 * Así ningún arranque (SEED_CATALOGS / SEED_DEMO_FILL) mete datos ficticios en una base real.
 */
trait SkipsWhenClinicLive
{
    protected function skipWhenClinicLive(): bool
    {
        if (DemoAccess::seedingAllowed()) {
            return false;
        }

        $this->command?->warn(class_basename(static::class).': base en vivo (clinic_live); no se siembra nada.');

        return true;
    }

    /**
     * Candado entre instancias: en un deploy Cloud Run puede levantar dos contenedores y los dos
     * corren la cola de seeders del arranque. Sin esto, ambos pasan el chequeo de la marca de
     * "ya corrió" (se pone al final) y duplican la historia demo. El candado vive en la caché
     * (`database` en la nube → tabla cache_locks, atómico) y caduca solo, así un intento que muera
     * a medias se reintenta en un arranque posterior.
     */
    protected function claimSeedLock(string $name, int $seconds = 1800): bool
    {
        if (\Illuminate\Support\Facades\Cache::lock('seed:'.$name, $seconds)->get()) {
            return true;
        }

        $this->command?->warn(class_basename(static::class).': otra instancia lo está sembrando; se omite.');

        return false;
    }
}
