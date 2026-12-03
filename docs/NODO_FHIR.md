# Nodo FHIR R4 de la red de salud Exclie

Este centro es un **nodo** de solo lectura:
Exclie EMR (Exclie ID + Bóveda) lo consulta de servidor a servidor, por CURP verificada y con el
consentimiento que el paciente dio en Exclie. El original se queda aquí; Exclie lee por referencia.

## Encender

| Variable | Por omisión | Qué hace |
|---|---|---|
| `FHIR_ENABLED` | `false` | Sin `true`, `/fhir/r4/*` y `/visor/firmado` responden 404 |
| `FHIR_CONSENT_MODE` | `strict` | `strict`: solo `fhir_consents` vigentes. `demo`: además cualquier `X-Exclie-Consent: demo-*` (**simulado**) |
| `FHIR_RATE_LIMIT` | `60` | Peticiones por minuto por cliente (429 con `Retry-After`) |

Cliente (lo crea quien opera el servidor; el secreto se ve una sola vez):

```
php artisan fhir:cliente "Exclie EMR" --secreto-a=/ruta/segura/fhir-exclie-emr   # 0600: client_id= / client_secret=
php artisan fhir:cliente "Exclie EMR" --ips=203.0.113.10,10.0.0.0/8              # rota el secreto y fija IPs
php artisan fhir:cliente "Exclie EMR" --deshabilitar                             # corta tokens y nuevos accesos
php artisan fhir:cliente "Exclie EMR" --habilitar --secreto-a=…                  # reactiva (con secreto nuevo)
```

Rotar revoca los tokens vigentes. Cada base (cada centro) tiene sus propios clientes.

## Rutas

| Ruta | Auth | Notas |
|---|---|---|
| `GET /fhir/r4/metadata` | — | CapabilityStatement |
| `POST /fhir/r4/oauth/token` | Basic o cuerpo | `client_credentials`; token opaco (solo hash en la base), 900 s, `system/*.read`; errores OAuth (`invalid_client`, `unsupported_grant_type`) |
| `GET /fhir/r4/Patient?identifier=http://www.renapo.gob.mx/curp\|<CURP>` | Bearer + consentimiento | 0 o 1, id opaco estable (`fhir_patient_refs`). Nunca por nombre (400) |
| `GET /fhir/r4/{DiagnosticReport,ImagingStudy,ServiceRequest,Observation,AllergyIntolerance,Condition,MedicationStatement}?patient=<id>` | Bearer + consentimiento | Bundle searchset. Observation y MedicationStatement: vacíos en un centro de imagen |
| `GET /fhir/r4/dicomweb/...` | Bearer + consentimiento | `endpoint` de ImagingStudy. StudyInstanceUID explícito; QIDO sin UID = 403 |
| `GET /fhir/r4/informes/{estudio}/pdf?…` | firma relativa 15 min | `DiagnosticReport.presentedForm.url` |
| `GET /visor/firmado?…` | firma relativa 15 min, un solo uso | extensión `visor-firmado` de ImagingStudy → OHIF del nodo con permiso atado a la sesión del navegador |

Cabeceras de toda respuesta: `Cache-Control: no-store`, `X-Robots-Tag: noindex`. Errores en `OperationOutcome`
sin datos del paciente. **404 idéntico** para «no existe», «sin consentimiento» y «CURP no verificada».

## Consentimiento y puerta de emergencia

- `X-Exclie-Consent: <id>` en toda lectura de paciente. En modo estricto debe existir en `fhir_consents`
  (paciente, cliente o todos, vigente). Se guarda en la bitácora.
- `X-Exclie-Break-Glass: <motivo>` (y opcional `X-Exclie-Actor: <quién>`) en lugar del consentimiento:
  solo Patient, AllergyIntolerance, MedicationStatement, Condition activos (antecedentes patológicos),
  Observation tipo de sangre (si existiera) y DiagnosticReport de los últimos 30 días. Lo demás = 403.
  Queda en `fhir_audit_log` (`break_glass`, motivo, actor) y además en `audit_log` (`FHIR_BREAK_GLASS`) para
  avisar después al paciente. La CURP sin verificar tampoco se abre por emergencia.

## Bitácora

`fhir_audit_log` (append-only): cliente, operación (`token`, `auth`, `search`, `dicomweb`, `pdf`, `viewer`),
recurso, paciente, consentimiento o emergencia, actor, estado HTTP, IP y hora. En DICOMweb se registran QIDO y
metadata, no cada cuadro (frames) de un estudio ya autorizado.

## Pendientes

- Registro de consentimientos desde la recepción del centro (hoy `fhir_consents` se llena por consola o por la
  integración con Exclie).
- Si hay dos expedientes vigentes con la misma CURP verificada, se devuelve el más antiguo y la bitácora lo marca
  (`duplicados`): unificarlos en Pacientes.
