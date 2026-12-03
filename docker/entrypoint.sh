#!/bin/sh
set -e

# --- Staging/demo opcional: SQLite con datos demo (sin PHI) ---
# Si SEED_DEMO=true, prepara el archivo SQLite y siembra el DatabaseSeeder (demo).
if [ "$SEED_DEMO" = "true" ]; then
    DB_FILE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "$DB_FILE")"
    touch "$DB_FILE"
    chown -R www-data:www-data "$(dirname "$DB_FILE")"
fi

# Cachear configuración y vistas (NO route:cache: hay rutas closure gateadas a local).
php artisan config:cache
php artisan view:cache

# Nunca se recrea la base en el arranque (antes existía una rama SEED_DEMO que la borraba entera):
# un flag olvidado en Cloud Run persiste entre revisiones y la borraría en cada deploy.
if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "Ejecutando migraciones de base de datos..."
    php artisan migrate --force
fi

# --- M-009 (2026-10-11): NADA de seeders/scout en primer plano ---
# Antes corrían 12 db:seed en serie ANTES de abrir el 8080 (~14 s) y, con `set -e`, un seeder fallido o
# una BD lenta tumbaba el contenedor (startup probe fallida 06-oct y 09-oct). Ahora todo va en UN subshell
# en segundo plano que respeta el orden serial de antes (catálogos → backfill → scout → demo fill), cada
# paso con su guarda. Apache levanta en cuanto terminan config/view cache + migrate.
# Ventana MEDIDA (M-011, arranque en Cloud Run con 1 vCPU): la cola completa tarda ~7 min, y cada
# `php artisan db:seed` gasta ~30-36 s solo en arrancar (CPU limitada fuera de peticiones). En una base
# NUEVA: los usuarios demo aparecen a los ~2 min y los catálogos completos a los ~7 min. En una base que
# ya los tiene no hay ventana de usuarios: DemoUsersSeeder solo hashea al crear. Todos son idempotentes
# (firstOrCreate/flag).
#
# BASE EN VIVO: con el ajuste `clinic_live` encendido (Configuración, solo Admin) los seeders DEMO
# (usuarios, emisor, honorarios, pacientes y estudios de ejemplo) no siembran nada. Los catálogos
# neutros (CIE, plantillas, banderas por defecto) sí corren: nunca pisan un valor existente.
(
    # Catálogos idempotentes (equipos de la agenda, usuarios de prueba...). Seguro de re-correr: firstOrCreate.
    if [ "$SEED_CATALOGS" = "true" ]; then
        echo "Sembrando catálogos idempotentes en segundo plano (equipos + usuarios de prueba)..."
        # Banderas del sistema: solo pone el valor por defecto si falta (nunca enciende una existente).
        php artisan db:seed --class=FeatureFlagsSeeder --force || echo "FeatureFlagsSeeder falló (continúo)"
        # Catálogo ficticio de demostración (unidades, modalidades, convenios, estudios y precios).
        php artisan db:seed --class=DemoCatalogSeeder --force || echo "DemoCatalogSeeder falló (continúo)"
        php artisan db:seed --class=EquipmentSeeder --force || echo "EquipmentSeeder falló (continúo)"
        php artisan db:seed --class=DemoUsersSeeder --force || echo "DemoUsersSeeder falló (continúo)"
        php artisan db:seed --class=WarehouseSeeder --force || echo "WarehouseSeeder falló (continúo)"
        # M-012 (02-sep-2026): existía y no lo alcanzaba ninguna rama del arranque.
        php artisan db:seed --class=DiscountReasonSeeder --force || echo "DiscountReasonSeeder falló (continúo)"
        php artisan db:seed --class=WardSeeder --force || echo "WardSeeder falló (continúo)"
        php artisan db:seed --class=AiModelsSeeder --force || echo "AiModelsSeeder falló (continúo)"
        php artisan db:seed --class=AiWalletDemoSeeder --force || echo "AiWalletDemoSeeder falló (continúo)"
        php artisan db:seed --class=BillingCatalogSeeder --force || echo "BillingCatalogSeeder falló (continúo)"
        # Emisor FICTICIO de demostración (RFC genérico de pruebas del SAT; sin organización ni llave).
        php artisan db:seed --class=DemoEmisorSeeder --force || echo "DemoEmisorSeeder falló (continúo)"
        # Reglas de honorarios genéricas de ejemplo (datos, no código). Idempotente.
        php artisan db:seed --class=FeeRulesSeeder --force || echo "FeeRulesSeeder falló (continúo)"
        # Hospital Escuela: catálogo de logros/anti-logros (idempotente por key).
        php artisan db:seed --class=AchievementsSeeder --force || echo "AchievementsSeeder falló (continúo)"
        # Paciente DEMO (embarazo ectópico, 8 estudios) para probar el Residente IA. Idempotente por flag.
        php artisan db:seed --class=DemoEctopicPatientSeeder --force || echo "DemoEctopicPatientSeeder falló (continúo)"
        # CIE-10/11 (~49k) + plantillas: en paralelo al resto de la cola (como antes). Idempotentes.
        (php artisan db:seed --class=MedicalCatalogsSeeder --force || echo "MedicalCatalogsSeeder falló (continúo)"
         php artisan db:seed --class=ReportTemplatesSeeder --force || echo "ReportTemplatesSeeder falló (continúo)") &
    fi

    # Reindexar el buscador (Meilisearch). Idempotente: scout:import re-sube los docs.
    # Se activa puntualmente al provisionar/reindexar; puede quitarse después.
    if [ "$SCOUT_IMPORT" = "true" ]; then
        echo "Reindexando pacientes y estudios en el buscador..."
        php artisan scout:import "App\\Models\\Patient" || echo "scout:import Patient falló (continúo)"
        php artisan scout:import "App\\Models\\StudyType" || echo "scout:import StudyType falló (continúo)"
    fi

    # Datos demo aditivos (sin PHI, ficticios) alrededor de HOY: lista de trabajo y agenda de la semana
    # pasada → la próxima, más ~60 días de historia para tablero, reportes y corte. Idempotentes
    # (flags demo_data_done / demo_fill_done); no siembran nada con clinic_live.
    if [ "$SEED_DEMO_FILL" = "true" ]; then
        echo "Sembrando datos demo aditivos (sin PHI)..."
        php artisan db:seed --class=DemoDataSeeder --force || echo "DemoDataSeeder falló (continúo)"
        php artisan db:seed --class=DemoFillSeeder --force || echo "DemoFillSeeder falló (continúo)"
        # Expedientes duplicados de ejemplo (unificación) + uno ya unificado. Idempotente por paciente.
        php artisan db:seed --class=DemoDuplicatePatientsSeeder --force || echo "DemoDuplicatePatientsSeeder falló (continúo)"
        # Biopsias: tipos intervencionistas, laboratorios de patología e insumos + 8 casos demo.
        # Después de la historia al azar (no debe tomar tipos de biopsia). Idempotente por caso.
        php artisan db:seed --class=BiopsyDemoSeeder --force || echo "BiopsyDemoSeeder falló (continúo)"
        # Caja (feat/caja): corte de hoy y 6 días con mixtos, cortesías, convenio y casos en Revisar.
        # Idempotente por línea (clave en payments.reference); los días pasados quedan cerrados.
        php artisan db:seed --class=DemoCajaSeeder --force || echo "DemoCajaSeeder falló (continúo)"
        # Hemodiálisis: no hace nada salvo con FEATURE_HEMODIALISIS=true (sillones, esquemas y notas ficticias).
        php artisan db:seed --class=HemodialisisDemoSeeder --force || echo "HemodialisisDemoSeeder falló (continúo)"
        # Ilustración para paciente: paciente ficticia con mastografía ligada al estudio público CMMD del PACS
        # demo (las imágenes las sube datos-demo-dicom/cargar-demo.sh). Idempotente por paciente.
        php artisan db:seed --class=DemoMammographySeeder --force || echo "DemoMammographySeeder falló (continúo)"
    fi
) &

exec "$@"
