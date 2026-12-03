<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\User;
use App\Support\DemoAccess;
use Database\Seeders\Concerns\SkipsWhenClinicLive;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Cuentas de DEMOSTRACIÓN, una por rol (marca `is_demo`). Son las que ofrece el acceso rápido del
 * login (App\Support\DemoAccess::PROFILES, resuelto en el servidor: el JS nunca ve correos ni
 * contraseñas). Con la base en vivo (`clinic_live`) no se siembra nada y estas cuentas quedan
 * bloqueadas sin borrarse.
 *
 * **Idempotente**: una cuenta existente no se toca (ni su contraseña ni sus demás campos); bcrypt
 * solo al CREAR (M-011: re-hashear en cada arranque costaba 84 s en Cloud Run). Sin PHI.
 */
class DemoUsersSeeder extends Seeder
{
    use SkipsWhenClinicLive;

    /** Contraseña de las cuentas demo (solo vive en el servidor; el login usa /demo-login). */
    private const PASSWORD = 'password';

    /** Cuentas demo: un usuario por rol, con su PIN de cobrador. */
    public const ACCOUNTS = [
        ['email' => 'admin@exclierad.test', 'name' => 'Admin del Sistema', 'role' => UserRole::ADMIN, 'pin' => '1111'],
        ['email' => 'recep@exclierad.test', 'name' => 'Ana Administrativo', 'role' => UserRole::ADMINISTRATIVO, 'pin' => '2222'],
        ['email' => 'recepcion@exclierad.test', 'name' => 'Laura Recepción', 'role' => UserRole::RECEPCION, 'pin' => '5555'],
        ['email' => 'radiologo@exclierad.test', 'name' => 'Dr. Radiólogo', 'role' => UserRole::MEDICO, 'pin' => '3333'],
        ['email' => 'tecnico@exclierad.test', 'name' => 'Tec. Carlos Técnico', 'role' => UserRole::TECNICO, 'pin' => '6666'],
        ['email' => 'captura@exclierad.test', 'name' => 'Capturista de Datos', 'role' => UserRole::CAPTURISTA, 'pin' => '7777'],
        // Hospital Escuela (docencia): maestro firma/califica; residentes practican.
        ['email' => 'maestro@exclierad.test', 'name' => 'Dra. Radióloga Maestra', 'role' => UserRole::RADIOLOGO_MAESTRO, 'pin' => '3030'],
        ['email' => 'residente@exclierad.test', 'name' => 'Dr. Residente R1', 'role' => UserRole::RADIOLOGO_RESIDENTE, 'pin' => '3131'],
        ['email' => 'residente2@exclierad.test', 'name' => 'Dra. Residente R2', 'role' => UserRole::RADIOLOGO_RESIDENTE, 'pin' => '3232'],
    ];

    /** Residentes demo inscritos al programa "Residentes Aplicados". */
    public const RESIDENTS = [
        'residente@exclierad.test' => ['grade' => 'R1', 'rotation' => 'Tórax'],
        'residente2@exclierad.test' => ['grade' => 'R2', 'rotation' => 'Neuro'],
    ];

    public const MENTOR_EMAIL = 'maestro@exclierad.test';

    public function run(): void
    {
        if ($this->skipWhenClinicLive()) {
            return;
        }

        $branch = Branch::where('name', 'Sucursal Centro')->first() ?? Branch::orderBy('id')->first();
        if (! $branch) {
            return; // sin catálogo base no se siembra nada
        }

        foreach (self::ACCOUNTS as $u) {
            $user = User::firstOrNew(
                ['email' => DemoAccess::email($u['email'])],
                [
                    'name' => $u['name'],
                    'role' => $u['role'],
                    'branch_id' => $branch->id,
                    'pin' => $u['pin'],
                    'show_kpis' => $u['role'] === UserRole::ADMIN,
                    'active' => true,
                ],
            );
            if (! $user->exists) {
                // Demo público: DEMO_USERS_PASSWORD (archivo de variables del centro, 600) en vez de la de siempre.
                $user->password = Hash::make((string) (env('DEMO_USERS_PASSWORD') ?: self::PASSWORD));
                $user->is_demo = true;
                $user->save();
            }
        }

        // Reinicio ÚNICO de la gamificación demo (guardado por flag): borra logros y stats de los
        // residentes de prueba para que, en el siguiente guardado de práctica, los logros se vuelvan a
        // desbloquear y se vea la animación de confeti. NO borra sus prácticas. Corre una sola vez.
        if (\App\Models\Setting::get('resident_demo_reset_v1') !== '1') {
            $demoResidentIds = User::whereIn('email', array_map(DemoAccess::email(...), array_keys(self::RESIDENTS)))->where('is_demo', true)->pluck('id');
            \App\Models\UserAchievement::whereIn('user_id', $demoResidentIds)->delete();
            \App\Models\ResidentStat::whereIn('user_id', $demoResidentIds)->delete();
            \App\Models\Setting::set('resident_demo_reset_v1', '1');
        }

        // Inscripción demo de los residentes al programa "Residentes Aplicados" (idempotente).
        $maestro = User::where('email', DemoAccess::email(self::MENTOR_EMAIL))->first();
        foreach (self::RESIDENTS as $email => $data) {
            $res = User::where('email', DemoAccess::email($email))->where('is_demo', true)->first();
            if ($res) {
                \App\Models\ResidentProfile::updateOrCreate(
                    ['user_id' => $res->id],
                    [
                        'grade' => $data['grade'],
                        'program' => 'Radiología e Imagen',
                        'rotation' => $data['rotation'],
                        'mentor_id' => $maestro?->id,
                        'enrolled_at' => now()->subDays(20),
                        'active' => true,
                    ],
                );
            }
        }
    }
}
