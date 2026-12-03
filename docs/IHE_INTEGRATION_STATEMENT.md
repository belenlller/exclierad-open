# IHE Integration Statement de ExclieRAD

| | |
|---|---|
| Producto | ExclieRAD 2.0 (RIS-PACS: RIS propio, archivo Orthanc 1.13.0, visor OHIF integrado) |
| Fecha | 2026-11-19 |
| Marco técnico de referencia | IHE Radiology Technical Framework, perfiles Scheduled Workflow (SWF) y Patient Information Reconciliation (PIR) |
| Prueba de Connectathon | Ninguna. Lo declarado se probó con DCMTK 3.7 (ver «Cómo se comprobó») |

Este documento dice qué actores y transacciones IHE cumple el sistema hoy y cuáles no. Un perfil se declara
completo solo si todas las transacciones obligatorias del actor están hechas; por eso los dos perfiles quedan
**parciales**. El detalle DICOM está en `DICOM_CONFORMANCE_STATEMENT.md`, la operación en `DICOM_MWL_MPPS.md` y
la interfaz HL7 v2.x en `HL7.md`. HL7 y los envíos al PACS vienen apagados por omisión.

## 1. Perfiles y actores

| Perfil | Actor | Estado | Opciones |
|---|---|---|---|
| Scheduled Workflow (SWF) | Department System Scheduler / Order Filler (RIS) | Parcial | Ninguna |
| Scheduled Workflow (SWF) | Performed Procedure Step Manager (RIS) | Parcial: recibe, no reenvía | Ninguna |
| Scheduled Workflow (SWF) | Image Manager / Image Archive (Orthanc) | Parcial | Ninguna |
| Scheduled Workflow (SWF) | Image Display (OHIF por DICOMweb) | Parcial | Ninguna |
| Patient Information Reconciliation (PIR) | Department System Scheduler / Order Filler (RIS) | Parcial | Ninguna |

## 2. Transacciones por actor

### Department System Scheduler / Order Filler (RIS)

| Transacción | Estado | Evidencia o motivo |
|---|---|---|
| RAD-5 Query Modality Worklist | Sí | `wlmscpfs` sirve la worklist que escribe `app/Domain/Pacs/Worklist/WorklistPublisher.php`; prueba con `findscu -W` en `tests/Feature/DicomWorklistTest.php` |
| RAD-6 Modality PPS In Progress | Sí (como receptor) | `app/Domain/Pacs/Mpps/MppsProcessor.php`, `nCreate`; pasa por `App\Domain\Workflow\ExamProgress::start` (source `mpps`): AGENDADO o EN_ESPERA quedan admitidos y EN_PROCESO, con hora de inicio |
| RAD-7 Modality PPS Completed / Discontinued | Sí (como receptor) | `MppsProcessor::nSet` con `ExamProgress::complete` o `discontinue`; COMPLETED retira la worklist, DISCONTINUED la deja para repetir y anota el motivo en el estudio |
| RAD-1 Patient Registration (ADT de entrada) | Sí | `ADT^A01`, `A04`, `A05`, `A28` por MLLP (`app/Domain/Hl7`, `php artisan hl7:escuchar`); alta o actualización del expediente; `docs/HL7.md` |
| RAD-2 Placer Order Management (órdenes de entrada) | Sí | `ORM^O01` y `OMI^O23`: cada ORC/OBR crea un estudio AGENDADO, con equivalencias de servicio por origen; cancelación por ORC-1 `CA` |
| RAD-3 Filler Order Management (órdenes que nacen en el RIS) | No | Las órdenes que nacen en agenda o recepción no se avisan al Order Placer como orden nueva; sí sus cambios de estado (siguiente renglón) |
| Estado de la orden hacia el Order Placer | Sí | `ORM^O01` de salida con ORC-1 `SC` al cambiar el estado y `OC` al cancelar, por la cola `hl7:enviar` con reintentos |
| Resultado al expediente (ORU) | Sí, fuera de SWF | `ORU^R01` de salida al aprobar el informe de cada servicio (estado `F`, corrección `C`) |
| RAD-4 Procedure Scheduled (al Image Manager) | No | Orthanc no recibe la programación; el ligado se hace después con `rad:pacs-ligar` |
| RAD-11 Image Availability Query | No | El RIS consulta Orthanc por REST y DICOMweb, no por C-FIND de esta transacción |
| RAD-42 Performed Work Status Update | No | Fuera del alcance de esta entrega |

Lo que sí hace el RIS que el perfil espera del DSS/OF: AccessionNumber propio y estable por solicitud, un
Requested Procedure ID y un SPS ID por modalidad, StudyInstanceUID asignado antes de la adquisición, programación
por AE Title de la estación (o por modalidad cuando no hay sala asignada) y cancelación que retira el
procedimiento.

### Performed Procedure Step Manager (RIS)

| Transacción | Estado | Evidencia o motivo |
|---|---|---|
| RAD-6 / RAD-7 recibidas de la modalidad | Sí | `rad:mpps-scp`; prueba `tests/Feature/DicomMppsTest.php` y `tools/dicom/prueba-swf.sh` |
| RAD-6 / RAD-7 reenviadas al Image Manager | No | Orthanc 1.13 no declara MPPS SCP; no hay a quién reenviar |

### Image Manager / Image Archive (Orthanc 1.13.0)

| Transacción | Estado | Evidencia o motivo |
|---|---|---|
| RAD-8 Modality Images Stored | Sí | C-STORE SCP de Orthanc (su Conformance Statement) |
| RAD-14 Query Images | Sí | C-FIND SCP Patient Root y Study Root |
| RAD-16 Retrieve Images | Sí | C-MOVE y C-GET SCP |
| RAD-10 Storage Commitment | No declarado | El Conformance Statement de Orthanc 1.13.0 no lo lista; no se probó |
| RAD-4, RAD-6, RAD-7, RAD-13 de entrada | No | Orthanc no recibe programación, MPPS ni actualizaciones de procedimiento |

### Image Display (visor OHIF)

| Transacción | Estado | Evidencia o motivo |
|---|---|---|
| Consulta y lectura de imágenes | Sí, por DICOMweb (QIDO-RS y WADO-RS) a través del proxy del RIS | `routes/web.php` (`/api/dicomweb`), `docs/PACS_LIGADO.md` |
| RAD-14 / RAD-16 por DIMSE | No | El visor no habla DIMSE; usa los servicios web equivalentes |

### Patient Information Reconciliation (DSS/OF, RIS)

| Función | Estado | Evidencia o motivo |
|---|---|---|
| Corregir datos del paciente y reflejarlos en lo pendiente | Sí | La worklist pendiente se reescribe al guardar el expediente (`WorklistObserver`); prueba `test_corregir_al_paciente_reescribe_su_worklist_pendiente` |
| Unificar expedientes (y revertir) | Sí, interno | `PatientMergeService` con alias y reversa; `WorklistMergeParticipant` lleva lo pendiente al expediente vigente; prueba `test_unificar_expedientes_lleva_la_worklist_al_expediente_vigente` |
| Ligas de imágenes tras unificar | Sí, en el RIS | Las ligas viajan con el estudio y el PatientID viejo resuelve al vigente (`docs/PACS_LIGADO.md`) |
| RAD-12 Patient Update (ADT A08/A31/A40 de entrada) | Sí | A08/A31 actualizan el expediente (`PatientSync` guarda con Eloquent, así que `WorklistObserver` reescribe la worklist pendiente; esa combinación no tiene prueba propia); A40 usa `PatientMergeService` (alias, reversible). Pruebas: `tests/Feature/Hl7InboundTest.php`. Pendiente la revisión de `ejecutor-fino` de la unificación por A40 antes de producción |
| RAD-13 Procedure Update al Image Manager | No automático | Queda la cola `pacs_relocations` y el procedimiento manual en `DICOM_MWL_MPPS.md`, sección 4 |

## 3. Cómo se comprobó

```sh
php -d opcache.enable_cli=0 vendor/bin/phpunit --no-progress --filter 'DicomWorklist|DicomMpps|DicomCodec|Hl7'
zsh tools/dicom/prueba-swf.sh
```

El ensayo de punta a punta admite un paciente ficticio, consulta la worklist con `findscu -W` como la estación
programada, manda C-ECHO con `echoscu` y el MPPS (N-CREATE IN PROGRESS y N-SET COMPLETED) con un cliente sobre
`DcmSCU` de DCMTK, y comprueba que el estudio, la bitácora y la worklist quedan como dice la tabla.

## 4. Para cerrar los perfiles

1. RAD-3: avisar al Order Placer las órdenes que nacen en el RIS (ORM^O01 con ORC-1 `SN`).
2. Mandar a Orthanc la corrección de paciente (RAD-13) en lugar de la cola manual.
3. Pruebas con las modalidades y el sistema HL7 del sitio y, si la licitación lo pide, Connectathon o una prueba
   equivalente. La interfaz HL7 no tiene TLS propio: va detrás de VPN o túnel TLS (`docs/HL7.md`).
