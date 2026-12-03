<?php

namespace Database\Seeders;

use App\Support\DemoAccess;
use Illuminate\Database\Seeder;

/**
 * Base de DEMOSTRACIÓN completa (`php artisan migrate --seed` / rama SEED_DEMO del entrypoint).
 * Todo es ficticio: ningún dato viene de un cliente.
 *
 *  1. Banderas del sistema y catálogos neutros (CIE, plantillas, IA, facturación, logros):
 *     idempotentes, nunca pisan un valor existente. Corren siempre.
 *  2. Datos de demostración (catálogo de estudios, equipos, cuentas demo, emisor de pruebas,
 *     honorarios de ejemplo, pacientes/estudios/cobros): NO corren con la base en vivo
 *     (`clinic_live`); cada seeder además se protege solo.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Banderas por defecto + catálogos neutros.
        $this->call(FeatureFlagsSeeder::class);
        $this->call(AiModelsSeeder::class);
        $this->call(AiRechargePackagesSeeder::class);
        $this->call(BillingCatalogSeeder::class);
        $this->call(DiscountReasonSeeder::class);
        $this->call(AchievementsSeeder::class);
        $this->call(MedicalCatalogsSeeder::class);
        $this->call(ReportTemplatesSeeder::class);

        if (! DemoAccess::seedingAllowed()) {
            $this->command?->warn('Base en vivo (clinic_live): no se siembran datos de demostración.');

            return;
        }

        // 2. Demostración: catálogo y operación ficticios.
        $this->call(DemoCatalogSeeder::class);    // unidades, modalidades, convenios, estudios y precios
        $this->call(EquipmentSeeder::class);      // equipos/salas (agenda + worklist DICOM)
        $this->call(DemoUsersSeeder::class);      // una cuenta demo por rol (is_demo)
        $this->call(DemoEmisorSeeder::class);     // emisor CFDI ficticio en modo prueba
        $this->call(FeeRulesSeeder::class);       // honorarios de ejemplo (datos, no código)
        $this->call(AiWalletDemoSeeder::class);   // saldo de IA de demostración
        $this->call(WarehouseSeeder::class);      // almacenes por unidad
        $this->call(WardSeeder::class);           // camas/carro rojo (ocultos: módulo hospitalario apagado) + CIE inicial
        $this->call(DemoDataSeeder::class);       // ~60 días de historia: pacientes, estudios, cobros
        $this->call(DemoEctopicPatientSeeder::class); // caso clínico para el Residente IA
        $this->call(DemoFillSeeder::class);       // semana pasada → próxima: lista de trabajo y agenda
        $this->call(DemoDuplicatePatientsSeeder::class); // expedientes duplicados por unificar + uno ya unificado
        // Biopsias: catálogo intervencionista + 8 casos en distintas etapas. DESPUÉS de la historia
        // al azar, para que esos estudios no tomen tipos de biopsia.
        $this->call(BiopsyDemoSeeder::class);
        $this->call(DemoCajaSeeder::class);       // caja de hoy y 6 días: mixtos, cortesías, convenio, Revisar
        // Hemodiálisis: solo en la instancia con FEATURE_HEMODIALISIS (sillones, esquemas y notas ficticias).
        $this->call(HemodialisisDemoSeeder::class);
        // Ilustración para paciente: paciente ficticia con mastografía ligada al estudio público CMMD del
        // PACS demo (las imágenes las carga datos-demo-dicom/cargar-demo.sh, fuera del repo).
        $this->call(DemoMammographySeeder::class);
        // Red de demostración: las mismas personas ficticias (mismas CURP) en cada centro y sus estudios en el
        // centro asignado, ligados a los DICOM públicos del Orthanc de demo. AL FINAL, para que ningún seeder al
        // azar les cuelgue estudios. Sin DEMO_CIUDAD_JSON no hace nada.
        $this->call(CiudadConectadaSeeder::class);
    }
}
