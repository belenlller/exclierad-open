# DICOM Conformance Statement de ExclieRAD

Versión del documento: 1.1, 2026-11-19. Aplica a ExclieRAD 2.0 (rama `exclierad-2.0`): worklist y MPPS
(`docs/DICOM_MWL_MPPS.md`), medios (`docs/MEDIOS_DISCOS.md`, `docs/NO_DICOM_XDS.md`), envío de informes al PACS
(la nota de diseño interna) y visor (la nota de diseño interna).

ExclieRAD es un RIS-PACS: el RIS (Laravel) programa y da seguimiento a los estudios; el archivo de imágenes es
Orthanc 1.13.0 con el plugin DICOMweb 1.24; el visor es OHIF integrado como capa propia y consume DICOMweb.
Este documento declara las entidades de aplicación DICOM del sistema: las tres de servicio (worklist, MPPS y el
archivo) y los clientes con que el RIS escribe en el PACS, graba discos e imprime. La sección del PACS parte del
Conformance Statement que publica Orthanc para la versión 1.13.0
(`https://orthanc.uclouvain.be/hg/orthanc/raw-file/Orthanc-1.13.0/OrthancServer/Resources/DicomConformanceStatement.mustache`);
la del servidor de worklist, de la documentación de `wlmscpfs` de DCMTK 3.7.1 (`man wlmscpfs`, sección «DICOM
Conformance»); la del receptor MPPS describe el código propio (`app/Domain/Pacs/Dimse/`, `app/Domain/Pacs/Mpps/`).

## 1. Resumen

| Entidad de aplicación (AE por omisión, puerto) | Clase SOP | UID | Rol |
|---|---|---|---|
| Servidor de worklist (`RIS_MWL`, 11112) | Verification | 1.2.840.10008.1.1 | SCP |
| | Modality Worklist Information Model - FIND | 1.2.840.10008.5.1.4.31 | SCP |
| Receptor MPPS (`RIS_MPPS`, 11113) | Verification | 1.2.840.10008.1.1 | SCP |
| | Modality Performed Procedure Step | 1.2.840.10008.3.1.2.3.3 | SCP |
| Archivo PACS, Orthanc (`ORTHANC`, 4242) | Verification | 1.2.840.10008.1.1 | SCP y SCU |
| | Clases de almacenamiento (todas las del diccionario de Orthanc 1.13.0) | ver 4.2 | SCP y SCU |
| | Patient Root Q/R - FIND, MOVE, GET | 1.2.840.10008.5.1.4.1.2.1.1 / .2 / .3 | SCP y SCU |
| | Study Root Q/R - FIND, MOVE, GET | 1.2.840.10008.5.1.4.1.2.2.1 / .2 / .3 | SCP y SCU |
| Envío del RIS al PACS (`EXCLIERAD`, llamante) | Encapsulated PDF Storage | 1.2.840.10008.5.1.4.1.1.104.1 | SCU |
| | Secondary Capture Image Storage | 1.2.840.10008.5.1.4.1.1.7 | SCU |
| | Video Photographic Image Storage | 1.2.840.10008.5.1.4.1.1.77.1.4.1 | SCU |
| | Comprehensive SR Storage | 1.2.840.10008.5.1.4.1.1.88.33 | SCU |
| | Cualquier clase de almacenamiento leída de un disco importado | la del archivo | SCU |
| Medios (discos CD/DVD) | Media Storage Directory (DICOMDIR) | 1.2.840.10008.1.3.10 | FSC y FSR |
| Impresión (`EXCLIERAD`, llamante) | Basic Grayscale Print Management Meta | 1.2.840.10008.5.1.1.9 | SCU |

Servicios web: QIDO-RS, WADO-RS y STOW-RS del plugin DICOMweb de Orthanc. El visor y el RIS los usan a través del
proxy autenticado del RIS (`/api/dicomweb`, `routes/web.php`), nunca expuestos sin sesión. El visor guarda sus
Presentation States y Key Object Selection por la API REST de Orthanc (sección 6), no por DIMSE.

Todo lo que escribe en el PACS viene apagado por omisión y se enciende por variable de entorno (secciones 3 bis a 6).

Ninguna entidad soporta negociación extendida. Los AE Titles y puertos se configuran por instalación
(`config/dicom.php`, pantalla DICOM del RIS y configuración de Orthanc).

## 2. Servidor de worklist (MWL SCP)

Implementación: `wlmscpfs` de DCMTK 3.7 (OFFIS), arrancado por `php artisan rad:mwl-scp` bajo launchd. Los
datos los escribe el RIS: un archivo por procedimiento programado en `<DICOM_MWL_DIR>/<AE llamado>/`.

- **Asociación.** Acepta cualquier AE que llama. El AE llamado elige la carpeta de la worklist (una por
  unidad del centro); `wlmscpfs` rechaza un AE llamado con caracteres que no sirven como nombre de carpeta.
  Un proceso hijo por asociación, hasta 50 asociaciones simultáneas (`--max-associations`). Tiempo ACSE: 30 s.
- **Sintaxis de transferencia aceptadas:** Implicit VR Little Endian (1.2.840.10008.1.2), Explicit VR Little
  Endian (1.2.840.10008.1.2.1) y Explicit VR Big Endian (1.2.840.10008.1.2.2); prefiere la explícita.
- **Claves de búsqueda** (matching) que atiende `wlmscpfs`: AccessionNumber, ReferringPhysicianName,
  PatientName, PatientID, PatientBirthDate, PatientSex, RequestingPhysician, AdmissionID, RequestedProcedureID,
  RequestedProcedurePriority y, dentro de ScheduledProcedureStepSequence, Modality, ScheduledStationAETitle,
  ScheduledProcedureStepStartDate, ScheduledProcedureStepStartTime y ScheduledPerformingPhysicianName.
- **Atributos que el RIS llena en cada procedimiento:**

| Atributo | Etiqueta | Origen en el RIS |
|---|---|---|
| Specific Character Set | (0008,0005) | `ISO_IR 100` por omisión (`DICOM_MWL_CHARSET`) |
| Accession Number | (0008,0050) | Prefijo + folio del estudio (8 dígitos) |
| Institution Name | (0008,0080) | Unidad del estudio |
| Referring / Requesting Physician | (0008,0090) / (0032,1032) | Médico que envía |
| Patient's Name | (0010,0010) | APELLIDOS^NOMBRE, en mayúsculas |
| Patient ID | (0010,0020) | Número de expediente vigente |
| Patient's Birth Date / Sex | (0010,0030) / (0010,0040) | Expediente (sexo M, F u O) |
| Study Instance UID | (0020,000D) | `2.25.<UUID>`, uno por procedimiento, fijo aunque se corrija el paciente |
| Requested Procedure Description | (0032,1060) | Servicios del catálogo |
| Admission ID | (0038,0010) | Folio del estudio |
| Scheduled Procedure Step Sequence | (0040,0100) | Un ítem: Modality, Scheduled Station AE Title (uno o varios), fecha y hora, técnico asignado, descripción, SPS ID, Station Name y Location (sala) |
| Requested Procedure ID / Priority | (0040,1001) / (0040,1003) | AccessionNumber + modalidad / `ROUTINE` |
| Referenced Study / Patient Sequence | (0008,1110) / (0008,1120) | Vacías (tipo 2) |

- **Estados de respuesta:** los de C-FIND que devuelve `wlmscpfs` (0xFF00 por cada procedimiento que coincide y
  0x0000 al final). `wlmscpfs` descarta los archivos a los que les falta un atributo de tipo 1 de la tabla
  K.6-1 de PS3.4 (rechazo de archivos activo por omisión).

## 3. Receptor MPPS (MPPS SCP)

Implementación propia del RIS (DCMTK 3.7 no incluye un SCP de MPPS): `rad:mpps-scp`, un proceso hijo por
asociación bajo launchd.

- **Asociación.** Contexto de aplicación 1.2.840.10008.3.1.1.1. Acepta cualquier AE que llama; con
  `DICOM_MPPS_STRICT_AET=true` rechaza (A-ASSOCIATE-RJ, motivo 7) un AE llamado distinto del suyo. PDU máximo
  que recibe: 16384 bytes; fragmenta sus respuestas al máximo del otro lado. Espera máxima sin datos: 30 s
  (`DICOM_MPPS_TIMEOUT`); al vencer, A-ABORT. Implementation Class UID
  `2.25.201026723082994062174952693722666111597`, versión `RIS_DIMSE_1`.
- **Sintaxis de transferencia:** Explicit VR Little Endian (preferida) e Implicit VR Little Endian. Las demás
  se rechazan con resultado 4; una clase SOP distinta de las dos declaradas, con resultado 3.
- **Operaciones:** C-ECHO, N-CREATE y N-SET de MPPS. N-GET, N-EVENT-REPORT y N-DELETE no se soportan
  (respuesta 0x0211).
- **N-CREATE** exige Performed Procedure Step Status (0040,0252) = `IN PROGRESS`. Si la modalidad no manda el
  Affected SOP Instance UID, el receptor lo asigna (`2.25.<UUID>`) y lo devuelve en la respuesta.
- **N-SET** acepta `IN PROGRESS`, `COMPLETED` o `DISCONTINUED`. Un paso ya `COMPLETED` o `DISCONTINUED` no se
  modifica.
- **Atributos que usa** (el resto se acepta y no se guarda): Modality (0008,0060), Performed Station AE Title
  (0040,0241), fecha y hora de inicio y fin (0040,0244/0245/0250/0251), estado (0040,0252), descripción
  (0040,0254), Scheduled Step Attributes Sequence (0040,0270) con Accession Number, Study Instance UID, SPS ID y
  Requested Procedure ID, Performed Series Sequence (0040,0340) con sus Referenced Image y Non-Image Sequences
  (para contar series e imágenes) y el motivo de suspensión (0040,0281). No guarda el nombre del paciente.
- **Respuestas:** 0x0000 éxito; 0x0106 valor de atributo inválido; 0x0110 falla de proceso (incluye N-SET
  de un paso terminado); 0x0111 SOP Instance duplicado; 0x0112 SOP Instance inexistente; 0x0211 operación no
  reconocida.
- **Efecto en el RIS:** ver `DICOM_MWL_MPPS.md`, sección 3 (estados del estudio y bitácora).

## 3 bis. Envío del RIS al PACS (Storage SCU)

El RIS no recibe imágenes: solo manda objetos al PACS por C-STORE, con las herramientas de DCMTK 3.7. El usuario
REST de lectura de Orthanc no cambia (`docs/PACS_LIGADO.md`). Hay dos clientes, con destino propio cada uno:

| Cliente | Herramienta | Qué manda | Variables (apagado si falta el destino) |
|---|---|---|---|
| Medios (`app/Domain/Media/PacsStoreClient.php`) | `dcmsend` | Objetos no DICOM convertidos (PDF, imagen y video del estudio), informe aprobado en PDF encapsulado y estudios importados desde CD/DVD | `PACS_STORE_HOST`, `PACS_STORE_PORT` (4242), `PACS_STORE_AET` (`ORTHANC`), `PACS_STORE_CALLING_AET` (`EXCLIERAD`) |
| Informes (`app/Domain/Informes/PacsReportSender.php`) | `dcmencap`, `xml2dsr`, `storescu` | Informe firmado en PDF encapsulado y, si el servicio tiene plantilla estructurada contestada, Comprehensive SR | `INFORMES_PACS_SEND`, `INFORMES_PACS_HOST`, `INFORMES_PACS_AET`, `INFORMES_RIS_AET` |

- **Asociación.** Una por envío; el RIS es el que llama. No acepta asociaciones entrantes en estos clientes.
- **Sintaxis de transferencia.** Se propone la del archivo, sin recomprimir: Explicit VR Little Endian para PDF,
  SR y Secondary Capture sin compresión; JPEG Baseline (1.2.840.10008.1.2.4.50) para imágenes JPEG; MPEG-4
  AVC/H.264 High Profile Level 4.1 (1.2.840.10008.1.2.4.102) para video. Lo importado de un disco va con la
  sintaxis con que venía.
- **Atributos que pone el RIS** en lo que genera: PatientID = expediente vigente, nombre, nacimiento y sexo del
  expediente; StudyInstanceUID del estudio en el PACS si ya está ligado (el objeto cae junto a las imágenes);
  AccessionNumber = folio; serie propia 9001 «No DICOM: …» para los objetos convertidos. Detalle en
  `docs/NO_DICOM_XDS.md`, secciones 1 y 2.
- **Respuesta.** Un estado distinto de 0x0000 (o una advertencia 0xB000-0xBFFF) se guarda como fallo del envío y
  se reintenta desde la pantalla; no deshace la aprobación del informe.

## 3 ter. Creador y lector de medios (FSC y FSR)

- **FSC.** El grabado de discos (`app/Domain/Media/Disc/DiscBuilder.php`) arma el conjunto de archivos con
  `dcmmkdir`: perfil STD-GEN-CD si todo está sin compresión, STD-GEN-DVD-JPEG si hay JPEG y STD-GEN-DVD-J2K si hay
  JPEG 2000; con otra mezcla (video) usa el perfil general sin rechazar la sintaxis. Nombres ISO 9660 nivel 1
  (`DICOM/STnnnnnn/SEnnnnnn/IMnnnnnn`), FileSetID `DISCO_nnnnnn`, y además la carpeta IHE PDI con visor HTML,
  informes y vistas. Imagen ISO 9660 + Joliet. `docs/MEDIOS_DISCOS.md`, sección 2.
- **FSR.** La carga desde CD/DVD (`app/Domain/Media/Import/`) lee el DICOMDIR si existe (o recorre los archivos),
  valida cada uno con `dcmdump` y manda lo elegido al PACS por el Storage SCU de 3 bis. `docs/MEDIOS_DISCOS.md`,
  sección 4.

## 3 quáter. Impresión DICOM (Print SCU)

El visor compone la película y la manda con `dcmpsprt` y `dcmprscu` de DCMTK (`app/Domain/Pacs/Viewer/FilmPrinter.php`)
a la impresora configurada: Basic Grayscale Print Management Meta SOP Class, con Basic Film Session, Basic Film Box y
Basic Grayscale Image Box. Formato STANDARD\columnas,filas, de 1 a 5 copias y medio configurable
(`DICOM_PRINTER_AE`, `DICOM_PRINTER_HOST`, `DICOM_PRINTER_PORT`, `DICOM_PRINT_CALLING_AE`, `DICOM_PRINTER_MEDIUM`).
Sin impresora configurada, la película se descarga como PNG. Probado contra el `dcmprscp` de DCMTK, no contra una
impresora real.

## 4. Archivo PACS (Orthanc 1.13.0)

Esta sección reproduce lo que declara Orthanc 1.13.0 para sí mismo; el RIS no cambia su comportamiento DICOM.

### 4.1 Servicios
- **SCP:** C-ECHO (Verification); C-STORE (clases de 4.2); C-FIND con Patient Root y Study Root
  Query/Retrieve (Orthanc también anuncia Modality Worklist FIND, que en ExclieRAD no se usa: la worklist la
  sirve `wlmscpfs`); C-MOVE y C-GET con Patient Root y Study Root.
- **SCU:** C-ECHO; C-STORE de todas las clases que acepta como SCP; C-FIND, C-MOVE y C-GET con Patient Root y
  Study Root.

### 4.2 Clases de almacenamiento
Todas las clases de almacenamiento del diccionario de Orthanc 1.13.0, incluidas las retiradas y las de borrador
(CT, MR, CR, DX, MG, US, NM, PET, XA, RF, SC, SR, PR, KO, PDF encapsulado, entre otras). La lista exacta la
genera Orthanc en su Conformance Statement; en una instalación se puede leer con su API REST
(`/tools/dicom-conformance`, no verificado desde este documento).

### 4.3 Sintaxis de transferencia
Orthanc acepta, para todas las clases anteriores, todas las sintaxis de su lista (sin compresión, JPEG,
JPEG-LS, JPEG 2000, RLE y otras), y prefiere Explicit VR Little Endian. Un subconjunto se puede apagar con
`AcceptedTransferSyntaxes` y las opciones `*TransferSyntaxAccepted` de su configuración. Sin negociación
extendida.

### 4.4 Conexión de modalidades
No hay tope de modalidades: el catálogo de equipos del RIS no tiene límite y Orthanc recibe por C-STORE de
cualquier AE autorizado en su configuración (`DicomModalities`, o aceptar cualquiera). En la red de demostración
el servidor DICOM de Orthanc está apagado (`DicomServerEnabled: false`); en una instalación clínica se enciende
con su AE Title y puerto y se da de alta cada equipo.

## 5. Juegos de caracteres

- Worklist: los archivos se escriben en ISO_IR 100 (Latin-1), que cubre el español. Con
  `DICOM_MWL_CHARSET=ISO_IR 192` se escriben en UTF-8 para modalidades que lo soporten.
- MPPS: el receptor no interpreta nombres; los valores que guarda son identificadores y fechas.
- Orthanc: según su configuración (`DefaultEncoding`).
- Visor, estado de presentación (GSPS): ISO_IR 100 cuando la identidad que copia de las imágenes (paciente,
  médico, folios) cabe en Latin-1, que es todo el español; ISO_IR 192 solo si no cabe. Lo decide
  `app/Domain/Pacs/Viewer/DicomCharset.php` (meta M-001, 2026-11-23). Razones:
  - `dcmpschk` (DCMTK 3.7) valida el VR de los textos como ASCII o Latin-1 aunque el objeto declare ISO_IR 192.
    Lee los bytes UTF-8 como Latin-1, y los de Á, É, Í, Ó, Ú, Ñ y Ü en mayúsculas caen en 0x80 a 0x9F, que no
    son caracteres en Latin-1. Por eso el GSPS de un paciente «NÚÑEZ» se rechazaba con 422. En Latin-1 esos
    nombres pasan y la validación no se quita.
  - La worklist del RIS publica el nombre en mayúsculas y en ISO_IR 100. Un equipo que la usa suele copiarlo así
    a sus imágenes, y entonces el GSPS lleva los mismos bytes que ellas.
  - El texto lo sigue armando el XML en UTF-8, y `xml2dcm` lo convierte al juego declarado. Lo que no cabe en
    Latin-1 lo escribiría como «&#8805;» sin avisar, así que el texto que pone el visor (anotaciones, etiqueta,
    autor) se translitera antes: «≥» → «>=», «→» → «->», «μ» → «µ», y «?» si no hay equivalente.
  - Riesgo que queda: un estudio de fuera con un nombre que no cabe en Latin-1 (por ejemplo «Ł» o «Ś») se escribe
    en ISO_IR 192 sin alterar el nombre, y ahí `dcmpschk` puede rechazarlo por la misma limitación. El visor
    lo avisa y no guarda; no se translitera el nombre del paciente.
- Visor, imágenes clave (KO) y capturas secundarias: ISO_IR 192. `dsrdump` no aplica su verificador de VR a
  UTF-8 (lo dice: «The VR checker does not support this Specific Character Set») y la captura no pasa por
  `dcmpschk`, así que no tienen ese rechazo y la nota del KO se guarda sin transliterar.

## 6. Seguridad

- Ninguna de las tres entidades usa TLS en la configuración por omisión. Los puertos DICOM se abren solo a la
  red de las modalidades. `wlmscpfs` admite TLS (`+tls`) si el sitio lo pide; el receptor MPPS no.
- El RIS lee Orthanc con un usuario de solo lectura (`docs/PACS_LIGADO.md`). Escribe solo si se enciende:
  por C-STORE (sección 3 bis) o, desde el visor, Presentation State (1.2.840.10008.5.1.4.1.1.11.1), Key Object
  Selection (1.2.840.10008.5.1.4.1.1.88.59) y Secondary Capture por `POST /instances` de la API REST con un usuario
  aparte (`PACS_ORTHANC_WRITE_USER`). Esa escritura cambia la política «Orthanc nunca se escribe» y pide la autorización
  del responsable de la instalación antes de encenderse en un servidor.
- Los clientes Storage SCU y Print SCU no usan TLS; van dentro de la red del hospital.
- Cambios de worklist y cada paso MPPS quedan en `audit_log` (acciones `MWL_*` y `MPPS_*`).

## 7. Cómo se comprobó

- Worklist: `tests/Feature/DicomWorklistTest.php` arranca `wlmscpfs` y consulta con `findscu -W` (DCMTK 3.7.1);
  el procedimiento aparece para la estación programada y no para otra.
- MPPS: `tools/dicom/prueba-swf.sh` manda C-ECHO con `echoscu`, N-CREATE en Explicit VR y N-SET en Implicit VR
  con un cliente sobre `DcmSCU` de DCMTK, y comprueba estados, bitácora y que la worklist queda vacía.
- Storage SCU de medios y FSC/FSR: `tests/Feature/MediaDiscTest.php`, `MediaImportTest.php` y
  `MediaNonDicomTest.php` usan DCMTK de verdad (`dump2dcm`, `img2dcm`, `dcmmkdir`, `dcm2img`, `dcmsend`) contra un
  `storescp` en un puerto alto.
- Envío de informes: `tests/Feature/Informes/DicomReportExportTest.php` manda PDF encapsulado y SR con
  `storescu` a un `storescp` local y los revisa con `dcmdump` y `dsrdump`.
- Visor: `tests/Feature/ViewerObjectsTest.php` (GSPS, KO, captura secundaria e impresión contra `dcmprscp`) y la
  ida y vuelta contra un Orthanc 1.13.0 local (la nota de diseño interna, «Cómo probarlo en local»).
- Pendiente: prueba con modalidades reales del sitio, con una impresora DICOM real y de Orthanc con el servidor
  DICOM encendido en el servidor del sitio.
