<?php

namespace Tests\Feature\Seguridad;

use App\Enums\UserRole;
use App\Models\Doctor;
use App\Models\Setting;
use App\Models\User;
use App\Support\ReferrerImaging;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsPortalFixtures;
use Tests\Feature\Concerns\FakesOrthanc;
use Tests\TestCase;

/**
 * Revisión de seguridad 2.0, I8 (la versión de la revisión, en la rama seguridad/revision-2-0, pasaba
 * mientras el defecto existía; esta afirma el comportamiento seguro). Datos ficticios.
 */
class AuthcheckSeguroTest extends TestCase
{
    use BuildsPortalFixtures;
    use FakesOrthanc;
    use RefreshDatabase;

    private const SECRET = 'secreto-authcheck-de-prueba';

    private function referrerWithTwoStudies(): User
    {
        $this->withoutVite();
        Setting::flushCache();
        $this->setUpPortalFixtures();
        $this->setUpOrthanc();
        $rm = $this->studyTypeFor('RM', 'Resonancia de prueba');
        $mio = Doctor::create(['name' => 'Dr. Referente Ficticio', 'active' => true]);
        $otro = Doctor::create(['name' => 'Dra. Otra Ficticia', 'active' => true]);
        $a = $this->portalPatient('Ana', 'Prueba', '1980-03-15');
        $b = $this->portalPatient('Beto', 'Ficticio', '1975-07-01');
        $this->appStudy($a, '2023-05-10', [$rm], ['doctor_id' => $mio->id]);
        $this->appStudy($b, '2024-09-02', [$rm], ['doctor_id' => $otro->id]);
        $this->orthancStudy(['uid' => '1.2.9.1', 'patient_id' => (string) $a->id, 'name' => 'PRUEBA^ANA', 'dob' => '19800315', 'date' => '20230510']);
        $this->orthancStudy(['uid' => '1.2.9.2', 'patient_id' => (string) $b->id, 'name' => 'FICTICIO^BETO', 'dob' => '19750701', 'date' => '20240902']);
        $this->artisan('rad:pacs-ligar')->assertSuccessful();
        Setting::set(ReferrerImaging::SETTING, true);

        return User::create(['name' => 'Dr. Referente Ficticio', 'email' => 'referente.x@test.local', 'password' => bcrypt('secret'),
            'role' => UserRole::DOCTOR->value, 'branch_id' => $this->branch->id, 'doctor_id' => $mio->id]);
    }

    private function portalPatient(string $first, string $last, string $dob)
    {
        return \App\Models\Patient::create(['first_name' => $first, 'paternal_last_name' => $last, 'birth_date' => $dob,
            'municipality' => 'X', 'phone_primary' => '5500000000']);
    }

    private function check(User $user, string $uri, ?string $secret = self::SECRET)
    {
        $headers = ['X-Original-URI' => $uri] + ($secret !== null ? ['X-Authcheck-Secret' => $secret] : []);

        return $this->actingAs($user)->get('/pacs/authcheck', $headers);
    }

    public function test_i8_authcheck_no_se_engana_con_un_uid_en_la_consulta(): void
    {
        $ref = $this->referrerWithTwoStudies();
        config(['services.pacs.authcheck_secret' => self::SECRET]);

        // El escenario de la revisión: QIDO ajeno con «/studies/<propio>» en la consulta, y el listado del PACS.
        $this->check($ref, '/dicom-web/studies?StudyInstanceUID=1.2.9.2&x=/studies/1.2.9.1')->assertForbidden();
        $this->check($ref, '/dicom-web/studies?PatientName=*&x=/studies/1.2.9.1')->assertForbidden();
        // Variantes cercanas.
        foreach ([
            '/dicom-web/studies/1.2.9.1/series?StudyInstanceUID=1.2.9.2',      // propio en la ruta, ajeno en la consulta
            '/dicom-web/studies?0020000D=1.2.9.2&x=/studies/1.2.9.1',          // por etiqueta
            '/dicom-web/studies?studyinstanceuid=1.2.9.2&x=/studies/1.2.9.1',  // en minúsculas
            '/dicom-web/studies?StudyInstanceUID=1.2.9.1%5C1.2.9.2',           // multivalor DICOM
            '/dicom-web/studies?StudyInstanceUID[]=1.2.9.1&StudyInstanceUID[]=1.2.9.2',
            '/dicom-web/studies/1.2.9.1/../../studies?PatientName=*',          // recorrido de ruta
            '/dicom-web/studies/1.2.9.1%2F..%2F..%2Fstudies?PatientName=*',
        ] as $uri) {
            $this->check($ref, $uri)->assertForbidden();
        }
        // Lo legítimo sigue pasando.
        $this->check($ref, '/dicom-web/studies/1.2.9.1/metadata')->assertOk();
        $this->check($ref, '/dicom-web/studies?StudyInstanceUID=1.2.9.1')->assertOk();
        $this->check($ref, '/dicom-web/studies/1.2.9.2/metadata')->assertForbidden();

        // Quien ve todas las sedes tampoco lista el PACS con un recorrido de ruta.
        $admin = User::create(['name' => 'Admin', 'email' => 'admin.x@test.local', 'password' => bcrypt('x'), 'role' => UserRole::ADMIN->value, 'branch_id' => $this->branch->id]);
        $this->check($admin, '/dicom-web/studies/1.2.9.1/../../studies?PatientName=*')->assertForbidden();
        $this->check($admin, '/dicom-web/studies/1.2.9.2/metadata')->assertOk();
    }

    public function test_i8_authcheck_solo_responde_a_nginx_con_el_secreto(): void
    {
        $ref = $this->referrerWithTwoStudies();
        $own = '/dicom-web/studies/1.2.9.1/metadata';

        // Sin secreto configurado la ruta no existe; con él, hay que mandarlo igual.
        config(['services.pacs.authcheck_secret' => null]);
        $this->check($ref, $own)->assertNotFound();
        config(['services.pacs.authcheck_secret' => self::SECRET]);
        $this->check($ref, $own, null)->assertNotFound();
        $this->check($ref, $own, 'otro')->assertNotFound();
        $this->check($ref, $own)->assertOk();
    }
}
