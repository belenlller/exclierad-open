# Modality Worklist, MPPS y reconciliación de pacientes

Cómo el RIS entrega el paciente y el examen a la modalidad (Modality Worklist), cómo recibe el aviso de la
adquisición (MPPS) y cómo se reflejan las correcciones de paciente (IHE PIR). Documentos hermanos:
`DICOM_CONFORMANCE_STATEMENT.md` e `IHE_INTEGRATION_STATEMENT.md`.

- Código: `app/Domain/Pacs/Worklist/` (publicación), `app/Domain/Pacs/Mpps/MppsProcessor.php` (estados),
  `app/Domain/Pacs/Dimse/` (protocolo DICOM del receptor MPPS) y `app/Console/Commands/Dicom/`.
- Tablas (migración aditiva `2026_11_19_090000`): `dicom_worklist_entries` y `dicom_mpps_steps`.
- Pruebas: `tests/Feature/DicomWorklistTest.php` (con `dump2dcm`, `dcmdump`, `wlmscpfs` y `findscu` reales),
  `tests/Feature/DicomMppsTest.php`, `tests/Unit/DicomCodecTest.php` y el ensayo de punta a punta
  `tools/dicom/prueba-swf.sh`.

## 1. Encender

Todo está apagado por omisión. En el `.env` de la instancia:

| Variable | Por omisión | Qué hace |
|---|---|---|
| `DICOM_MWL_ENABLED` | `false` | Enciende la escritura de la worklist |
| `DICOM_MWL_DIR` | `storage/app/dicom/worklist` | Raíz que lee `wlmscpfs`: una subcarpeta por AE Title del servidor MWL |
| `DICOM_MWL_AET` / `DICOM_MWL_PORT` | `RIS_MWL` / `11112` | AE y puerto del servidor MWL si la unidad no tiene el suyo (`branches.dicom_aet`, pantalla DICOM) |
| `DICOM_MWL_PUBLISH_SCHEDULED` | `false` | Publica también las citas AGENDADAS, no solo la admisión |
| `DICOM_MWL_RETENTION_DAYS` | `3` | Días que un procedimiento sin adquirir sigue en la worklist |
| `DICOM_MWL_CHARSET` | `ISO_IR 100` | Latin-1, lo leen todas las modalidades; `ISO_IR 192` (UTF-8) solo las recientes |
| `DICOM_ACCESSION_PREFIX` | `A` | Prefijo del AccessionNumber |
| `DICOM_MPPS_AET` / `DICOM_MPPS_PORT` | `RIS_MPPS` / `11113` | AE y puerto del receptor MPPS |
| `DICOM_MPPS_STRICT_AET` | `false` | Con `true` rechaza asociaciones dirigidas a otro AE |
| `DICOM_MPPS_HOST` | `127.0.0.1` | Interfaz donde escucha el receptor MPPS: en un hospital, la IP de la interfaz de la red de modalidades. Nunca `0.0.0.0` en un servidor con IP pública |
| `DICOM_MPPS_SOLO_EQUIPOS` | `true` | El AE que llama tiene que ser el AE Title de un equipo activo; si no, A-ASSOCIATE-RJ (motivo 3) |
| `DICOM_MPPS_EXIGIR_IP` | `true` | Además, la conexión tiene que venir de la IP de ese equipo (el AE lo escribe quien se conecta) |
| `DICOM_MPPS_MAX_PROCESOS` | `10` | Asociaciones MPPS a la vez (un proceso cada una); las de más se cierran al aceptarse |
| `DICOM_MPPS_MAX_MENSAJE_KB` | `1024` | Comando más dataset de un mensaje, sumando todos sus fragmentos; más grande, A-ABORT |
| `DICOM_MPPS_PLAZO_ASOCIACION` | `120` | Segundos de una asociación completa (`DICOM_MPPS_TIMEOUT` es por lectura) |
| `DICOM_MWL_MAX_ASOCIACIONES` | `10` | `--max-associations` de `wlmscpfs` (DCMTK trae 50) |
| `DCMTK_BIN` | `/opt/homebrew/bin` | Carpeta de `dump2dcm` y `wlmscpfs` (DCMTK 3.7, ya instalado en las Mac) |

Servicios (como el usuario que corre PHP-FPM, para que los dos escriban y lean la misma carpeta):

```sh
php artisan migrate --force
php artisan rad:mwl-scp --plist  > /Library/LaunchDaemons/com.<instancia>.mwl-scp.plist   # wlmscpfs
php artisan rad:mpps-scp --plist > /Library/LaunchDaemons/com.<instancia>.mpps-scp.plist  # receptor MPPS
sudo launchctl bootstrap system /Library/LaunchDaemons/com.<instancia>.mwl-scp.plist
sudo launchctl bootstrap system /Library/LaunchDaemons/com.<instancia>.mpps-scp.plist
php artisan rad:mwl-sync    # publica lo que falte; conviene cada 5 min con un LaunchDaemon como el de rad:pacs-ligar
```

`--user` cambia el usuario del LaunchDaemon (por omisión `_www`). El vigía `com.exclie.guardia` deja vivir los
prefijos `com.<instancia>.` (ver `PACS_LIGADO.md`).

**Requisito de instalación: pf.** `wlmscpfs` (DCMTK 3.7) no sabe escuchar en una sola interfaz ni filtrar por
AE que llama: abre el puerto 11112 en todas las interfaces y contesta nombre, ID, fecha de nacimiento y
procedimiento a cualquier AE que conozca el AE del servidor. En un servidor con IP pública, sin filtro la worklist
queda en internet. Antes de cargar el LaunchDaemon de `rad:mwl-scp`:

```sh
php artisan rad:mwl-scp --pf > /etc/pf.anchors/com.<instancia>.dicom   # solo las IP de los equipos activos
# en /etc/pf.conf:  anchor "com.<instancia>.dicom"  y  load anchor "com.<instancia>.dicom" from "/etc/pf.anchors/com.<instancia>.dicom"
sudo pfctl -nf /etc/pf.conf && sudo pfctl -f /etc/pf.conf && sudo pfctl -e
```

Las reglas bloquean 11112 y 11113 para toda IP que no sea de un equipo activo con AE Title (sin IP capturadas no
pasa nadie) y se regeneran al dar de alta un equipo. El receptor MPPS además escucha solo en `DICOM_MPPS_HOST` y
rechaza al AE que no es de un equipo o no llega desde su IP. Las reglas de pf no se han probado en el servidor
(revisión de seguridad 2.0: no se tocaron servidores).

En cada equipo de la pantalla DICOM: AE Title, IP (obligatoria para el MPPS y para pf), «MWL» marcado. En la modalidad: servidor de worklist =
IP del servidor, AE del servidor MWL de su unidad, puerto 11112; servidor MPPS = misma IP, `RIS_MPPS`, 11113.

## 2. Qué pasa en cada momento

| Momento del RIS | Worklist | Bitácora |
|---|---|---|
| Recepción registra la admisión (estudio EN_PROCESO) | Se escribe un `.wl` por modalidad del estudio | `MWL_PUBLISHED` |
| Cita agendada (AGENDADO) | Solo con `DICOM_MWL_PUBLISH_SCHEDULED=true` | `MWL_PUBLISHED` |
| Cambia sala, servicios, fecha, médico o datos del paciente | Se reescribe (mismo AccessionNumber y StudyInstanceUID) | `MWL_UPDATED` |
| Se cancela el estudio | Se retira | `MWL_REMOVED` (Estudio cancelado) |
| El estudio pasa a revisión o aprobado | Se retira | `MWL_REMOVED` |
| Pasan los días de retención sin adquirir | Se retira (`rad:mwl-sync`) | `MWL_REMOVED` |

Contenido del archivo: nombre (APELLIDOS^NOMBRE), PatientID = número de expediente vigente, fecha de
nacimiento, sexo, AccessionNumber (prefijo + folio de 8 dígitos, `AccessionNumber::for`), StudyInstanceUID
`2.25.<UUID>`, Requested Procedure ID y SPS ID (AccessionNumber + modalidad del catálogo), descripción (los
servicios), modalidad DICOM (`config/dicom.php` → `modality_map`), fecha y hora programadas, médico que envía,
técnico asignado, AE Title de la estación, nombre de la estación y sala (el equipo), unidad y folio como
Admission ID.

Estación: si el estudio tiene equipo asignado con MWL, solo ese AE; si no, todos los equipos activos de esa
modalidad en la unidad con MWL y AE Title (valor múltiple `RM_A\RM_B`). Sin ninguno, va sin estación y lo
encuentra la modalidad que consulte por tipo y fecha.

## 3. MPPS y los estados del estudio

El RIS no inventa estados: el MPPS pasa por `App\Domain\Workflow\ExamProgress`, la misma puerta que usan
recepción y la lista de trabajo, con source `mpps` (desde la modalidad no se bloquea por consentimiento o pasos
del protocolo, porque la adquisición ya ocurrió; queda anotado).

| MPPS de la modalidad | Estudio (ExamProgress) | Worklist | Bitácora |
|---|---|---|---|
| N-CREATE IN PROGRESS | `start`: AGENDADO o EN_ESPERA quedan admitidos y EN_PROCESO; se marca la hora de inicio | `in_progress`, sigue publicada | `MPPS_IN_PROGRESS`, `STUDY_ADMITTED`, `STUDY_EXAM_STARTED` |
| N-SET COMPLETED | `complete`: sigue EN_PROCESO («pendiente de interpretar») con hora de fin | Se retira (`completed`) para que no se repita | `MPPS_COMPLETED` con series e imágenes, `STUDY_EXAM_COMPLETED` |
| N-SET DISCONTINUED | `discontinue`: vuelve a «admitido» con una nota del motivo; cancelar sigue siendo del personal | Se queda para repetir (`discontinued`) | `MPPS_DISCONTINUED` con el motivo, `STUDY_EXAM_DISCONTINUED` |

Si el estudio no admite el paso (por ejemplo, está cancelado), el MPPS se acepta igual y `MPPS_*` dice por qué
el estudio no cambió.

El paso se liga al procedimiento de la worklist por su StudyInstanceUID, que el RIS genera al azar
(`2.25.<UUID>`) al publicar y la modalidad copia de la worklist (en el N-CREATE es obligatorio, PS3.4 F.7.2.1);
SPS ID y AccessionNumber solo desempatan entre procedimientos con el mismo UID. El AccessionNumber ya no basta
para ligar: es prefijo + folio y se puede recorrer toda la base (revisión de seguridad 2.0, I4). Un MPPS sin
procedimiento de la worklist que coincida se guarda sin estudio (caso no programado) y el estudio se liga
después con las imágenes (`rad:pacs-ligar`). Respuestas de error: 0x0106 (N-CREATE que no abre en IN PROGRESS), 0x0111
(SOP Instance repetido), 0x0112 (N-SET de un paso que no existe), 0x0110 (N-SET de un paso ya terminado).

Receptor: DCMTK 3.7 no trae un SCP de MPPS (no hay `ppsscpfs` en la distribución de Homebrew, comprobado con
`ls /opt/homebrew/bin`), y Orthanc 1.13 no declara MPPS en su Conformance Statement. Lo más simple sin instalar nada fue
atender el protocolo en el mismo RIS: `DicomScpAssociation` negocia Verification y MPPS en Explicit o Implicit
VR Little Endian, un proceso hijo por asociación. Se probó contra DCMTK real (`echoscu` y un cliente sobre
`DcmSCU`, `tools/dicom/mppsscu.cc`).

## 4. Reconciliación de pacientes (IHE PIR) y el PACS

- **Corregir datos del paciente** (nombre, fecha de nacimiento, sexo): la worklist pendiente se reescribe al
  confirmarse el cambio. La modalidad que vuelva a consultar recibe los datos corregidos con el mismo
  AccessionNumber y StudyInstanceUID.
- **Unificar expedientes**: `WorklistMergeParticipant` (en `config/patient_merge.php`) reescribe la worklist
  de los dos expedientes al confirmarse; lo pendiente del alias sale con el PatientID del expediente final.
  Revertir la unificación lo regresa.
- **Lo que ya llegó al PACS**: la app no escribe en Orthanc (usuario de solo lectura, `PACS_LIGADO.md`). Así se
  concilia hoy:
  1. Las ligas estudio ↔ imágenes viajan con el estudio y el PatientID viejo resuelve al expediente vigente
     (`Patient::currentIdFor`), así que el visor y el portal muestran las imágenes correctas sin tocar el DICOM.
  2. Cada unificación deja en `pacs_relocations` (estado `pendiente`) qué StudyInstanceUID debe quedar bajo qué
     expediente. Quien administra el PACS aplica el cambio en Orthanc con
     `POST /studies/{id}/modify` (`{"Replace": {"PatientID": "<expediente final>", "PatientName": "..."}, "Keep":
     ["StudyInstanceUID", "SeriesInstanceUID", "SOPInstanceUID"], "Force": true}`) y la marca como `hecha`.
     Una reversa deja otra fila en sentido contrario. (Sintaxis de la API REST de Orthanc: confirmarla en su
     manual antes del primer uso; no se probó contra un Orthanc desde este trabajo.)
  3. Falta (fuera de este trabajo): mandar esa corrección sola al PACS (Procedure Update, RAD-13) y recibir las
     correcciones del ADT del hospital por HL7 (RAD-12); depende de la interfaz HL7 v2.

## 5. Cómo se comprueba

```sh
php -d opcache.enable_cli=0 vendor/bin/phpunit --no-progress --filter 'DicomWorklist|DicomMpps|DicomCodec'
tools/dicom/prueba-swf.sh      # base SQLite temporal, puertos 31112 y 31113, DCMTK real
findscu -W -aet <AE equipo> -aec <AE servidor MWL> <host> 11112 consulta.dcm   # en sitio
```

## 6. Límites conocidos

- Probado contra DCMTK, no contra una modalidad de fabricante. En sitio hay que repetir la consulta y el MPPS
  con cada equipo.
- Biopsias (BX) y servicios sin modalidad de imagen en `modality_map` no entran a la worklist.
- `wlmscpfs` atiende hasta `DICOM_MWL_MAX_ASOCIACIONES` (10) asociaciones a la vez; no filtra por AE ni por
  IP (de eso se encarga pf, sección 1).
- El AccessionNumber no lleva el código de sede de `PacsSite`; la sede se deduce del equipo.
