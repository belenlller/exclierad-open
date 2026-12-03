<?php

namespace App\Console\Commands;

use App\Domain\Colaboracion\CollabState;
use App\Models\CollabSession;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Depuración de la colaboración (segunda revisión de seguridad 2.0, S2):
 *
 *  - cierra las sesiones que pasaron de `colaboracion.session_hours` sin que el anfitrión las terminara y borra la
 *    foto del visor que guardaban en la caché (status `ended`, con `ended_at`; la bitácora y los mensajes quedan);
 *  - con la caché en base de datos (CACHE_STORE=database), borra de la tabla `cache` y de la de candados las filas
 *    vencidas: ese almacén no las borra solo, y una fila vencida sigue ocupando la MySQL.
 *
 * Se programa cada hora (routes/console.php; en el servidor, su LaunchDaemon) y corre también dentro de
 * `demo:restablecer`.
 */
class ColaboracionDepurar extends Command
{
    protected $signature = 'colaboracion:depurar';

    protected $description = 'Cierra las sesiones de colaboración vencidas, borra su foto del visor y las filas vencidas de la caché en base';

    public function handle(): int
    {
        $hours = max(1, (int) config('colaboracion.session_hours', 12));
        $closed = 0;
        CollabSession::query()->where('status', 'active')->where('started_at', '<=', now()->subHours($hours))
            ->chunkById(200, function ($sessions) use (&$closed) {
                foreach ($sessions as $session) {
                    CollabState::forget($session);
                    $session->forceFill(['status' => 'ended', 'ended_at' => now()])->save();
                    $closed++;
                }
            });

        [$rows, $locks] = self::pruneDatabaseCache();
        $this->info("Sesiones vencidas cerradas: {$closed}. Filas vencidas de la caché borradas: {$rows} (candados: {$locks}).");

        return self::SUCCESS;
    }

    /**
     * Borra las filas vencidas del almacén de caché en base de datos, si es el que se usa.
     *
     * @return array{0: int, 1: int} filas de caché y de candados borradas
     */
    public static function pruneDatabaseCache(): array
    {
        $store = (string) config('cache.default');
        $conf = (array) config("cache.stores.{$store}", []);
        if (($conf['driver'] ?? null) !== 'database') {
            return [0, 0];
        }
        $db = DB::connection($conf['connection'] ?? null);
        $now = time();
        $rows = $db->table($conf['table'] ?? 'cache')->where('expiration', '<=', $now)->delete();
        $lockDb = DB::connection($conf['lock_connection'] ?? $conf['connection'] ?? null);
        $locks = $lockDb->table($conf['lock_table'] ?? 'cache_locks')->where('expiration', '<=', $now)->delete();

        return [$rows, $locks];
    }
}
