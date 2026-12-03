#!/bin/bash
# Ida y vuelta real del numeral 176 (GSPS y KO) contra un Orthanc de PRUEBAS local. Nunca contra un PACS con pacientes.
# Las credenciales salen del entorno; este script no trae ninguna:
#   ORTHANC_PRUEBAS_URL        (por omisión http://127.0.0.1:18042)
#   ORTHANC_PRUEBAS_LECTURA    usuario:contraseña de solo lectura
#   ORTHANC_PRUEBAS_ESCRITURA  usuario:contraseña con escritura
# Opcional: ORTHANC_PRUEBAS_INICIAR y ORTHANC_PRUEBAS_DETENER, scripts propios para levantar y apagar ese Orthanc.
set -euo pipefail
cd "$(dirname "$0")/../../.."
: "${ORTHANC_PRUEBAS_URL:=http://127.0.0.1:18042}"
: "${ORTHANC_PRUEBAS_LECTURA:?Falta ORTHANC_PRUEBAS_LECTURA (usuario:contraseña de solo lectura)}"
: "${ORTHANC_PRUEBAS_ESCRITURA:?Falta ORTHANC_PRUEBAS_ESCRITURA (usuario:contraseña con escritura)}"
export ORTHANC_PRUEBAS_URL ORTHANC_PRUEBAS_LECTURA ORTHANC_PRUEBAS_ESCRITURA

ARRANCADO=0
if ! curl -sf -o /dev/null -u "$ORTHANC_PRUEBAS_LECTURA" "$ORTHANC_PRUEBAS_URL/system"; then
  if [ -n "${ORTHANC_PRUEBAS_INICIAR:-}" ]; then
    "$ORTHANC_PRUEBAS_INICIAR" > /dev/null
    ARRANCADO=1
  else
    echo "Orthanc de pruebas no responde en $ORTHANC_PRUEBAS_URL" >&2
    exit 1
  fi
fi
php -d opcache.enable_cli=0 vendor/bin/phpunit --no-progress tests/Feature/ViewerOrthancRoundTripTest.php | tail -1
if [ "$ARRANCADO" = 1 ] && [ -n "${ORTHANC_PRUEBAS_DETENER:-}" ]; then
  "$ORTHANC_PRUEBAS_DETENER" > /dev/null || true
fi
