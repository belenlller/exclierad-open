# Medios: discos DICOM y carga de estudios previos

Cubre los numerales 47 a 53 (grabado de discos) y 6 (carga desde CD/DVD u otro medio) de la cédula PACS/RIS.
Todo corre con DCMTK nativo (Homebrew); nada de Docker. Los objetos no DICOM (numeral 5) y el informe al
PACS (52) están en `docs/NO_DICOM_XDS.md`.

- Código: `app/Domain/Media/` (`Disc/`, `Import/`, `NonDicom/`, `Dcmtk.php`, `PacsStoreClient.php`),
  controladores en `app/Http/Controllers/Media/`, comandos `rad:discos` y `rad:no-dicom`, visor del disco en
  `resources/disc-viewer/`, configuración en `config/medios.php`.
- Tablas: `disc_jobs`, `media_imports`, `dicom_encapsulations` (migración aditiva `2026_11_19_090300`).
- Pruebas: `tests/Feature/MediaDiscTest.php`, `MediaImportTest.php`, `MediaNonDicomTest.php`,
  `tests/Unit/MediaHelpersTest.php`. Usan DCMTK de verdad (dump2dcm, img2dcm, dcmmkdir, dcm2img, dcmsend) y un
  `storescp` en un puerto alto como PACS; solo la descarga del ZIP de Orthanc está simulada.

## 1. Escribir en el PACS: solo por C-STORE

El usuario REST de Orthanc de la app sigue siendo de solo lectura (`docs/PACS_LIGADO.md`). Lo único que la
app escribe en el PACS va por DICOM C-STORE con `dcmsend`, a un destino aparte:

| Variable | Por omisión | Qué es |
|---|---|---|
| `PACS_STORE_HOST` | vacío | Sin valor no se envía nada (las pantallas lo dicen) |
| `PACS_STORE_PORT` | `4242` | Puerto DICOM del PACS |
| `PACS_STORE_AET` | `ORTHANC` | AE Title del PACS (llamado) |
| `PACS_STORE_CALLING_AET` | `EXCLIERAD` | AE Title de la app (llamante) |
| `DCMTK_BIN` | `/opt/homebrew/bin` | Binarios de DCMTK |

En Orthanc: `DicomServerEnabled: true`, el AE de la app en `DicomModalities` (o `DicomAlwaysAllowStore`), y
`DicomCheckCalledAet` si se quiere exigir el AE. Encender el servidor DICOM
de Orthanc es configuración de quien despliega. Cualquier PACS que reciba
C-STORE sirve; no depende de Orthanc.

## 2. Grabado de discos (47 a 53)

**Quién y desde dónde (48).** Desde cualquier estación con navegador: expediente radiológico del paciente
(`/imagenes/expediente/{paciente}`), elegir de 1 a 10 estudios y «Grabar disco». Permiso `ver-imagenes` y
sede (`ImagingScope`), igual que el visor. Ruta `POST /medios/discos`. La cola está en «Discos DICOM»
(`/medios/discos`). Cada paso queda en `audit_log`: `DISC_JOB_REQUESTED`, `DISC_JOB_BUILT`,
`DISC_ISO_DOWNLOAD`, `DISC_JOB_BURNED`, `DISC_JOB_FAILED`.

**Cómo se arma.** `DiscBuilder`:

1. Baja cada estudio de Orthanc con `GET /studies/{id}/archive` (solo lectura).
2. Valida cada archivo con `dcmdump` y lo acomoda en `DICOM/STnnnnnn/SEnnnnnn/IMnnnnnn` (nombres ISO 9660
   nivel 1, sin extensión, como pide PS3.12).
3. Informes (49 y 52): los aprobados de los estudios de la app ligados, si quien pide puede consultarlos.
   Van en PDF (`IHE_PDI/INFORMES/INFnnnnn.PDF`) y además como PDF encapsulado en DICOM dentro del mismo estudio.
4. Vistas (50): cada imagen en baja resolución (JPEG de 256 px de ancho) y en resolución completa (PNG sin
   pérdida en la matriz original), con la ventana VOI del archivo (`dcm2img +Wi 1`, si no trae, min-max).
5. Visor (51, 53): `IHE_PDI/INDEX.HTM`, HTML y JavaScript sin dependencias ni red, que abre desde el disco en
   cualquier navegador. Serie por serie, miniaturas, baja o completa, ajustar y 1:1, acercar, mover, brillo,
   contraste, invertir, teclado y rueda, y los informes. `INDEX.HTM` en la raíz lo abre, y `AUTORUN.INF`
   (`shellexecute=INDEX.HTM`) hace que Windows lo ofrezca al insertar el disco.
6. `DICOMDIR` con `dcmmkdir`: perfil STD-GEN-CD si todo es sin compresión, STD-GEN-DVD-JPEG si hay JPEG,
   STD-GEN-DVD-J2K si hay JPEG 2000; con otra mezcla (video), perfil general sin rechazar la sintaxis.
   FileSetID `DISCO_nnnnnn`. dcmmkdir puede salir con 0 sin crear nada: se comprueba el archivo.
7. `README.TXT` y la imagen ISO 9660 + Joliet (`hdiutil makehybrid`; en Linux, `xorriso` o `mkisofs`).
   Se rechaza si rebasa `MEDIOS_DISC_CAPACITY_MB` (4480, DVD de una capa; 700 para CD).

Estructura del disco (perfil IHE PDI):

```
DICOMDIR  README.TXT  INDEX.HTM  AUTORUN.INF
DICOM/ST000001/SE000001/IM000001 ...
IHE_PDI/INDEX.HTM  VIEWER.JS  VIEWER.CSS  DATA.JS  IMG/S01E001/T0001.JPG F0001.PNG  INFORMES/INF00001.PDF
```

**Salidas.** `MEDIOS_DISC_PUBLISHER`:

- `descarga` (sin robot, numeral 53): la ISO queda para descargar en la estación y grabarla con el sistema
  operativo (Windows: clic derecho, «Grabar imagen de disco»).
- `carpeta` (robot, numeral 47): adaptador genérico de carpeta vigilada (sección 3).

**Cola.** El disco se arma al terminar la petición (`dispatch(...)->afterResponse()`), y `rad:discos` recoge
lo pendiente, revisa el robot y limpia. LaunchDaemon: `docs/launchd/com.INSTANCIA.discos.plist` (cada 60 s,
`rad:discos --limpiar`). Las ISO se borran a los `MEDIOS_DISC_KEEP_DAYS` (7; 6 horas para las cuentas del demo
público).

**Topes (revisión de seguridad 2.0, B2).** Armar un disco ocupa un proceso por minutos y hasta el doble de la
capacidad del medio en disco, así que:

- Se arman como máximo `MEDIOS_DISC_A_LA_VEZ` (1) a la vez en toda la instalación (candado de caché). Si el lugar
  está ocupado, el disco espera en cola; quien termina el suyo sigue con lo que quedó (hasta 5) o lo toma
  `rad:discos`.
- `MEDIOS_DISC_ARMAR_EN_PETICION=false` saca el armado de PHP-FPM: solo lo arma `rad:discos`. Exige el
  LaunchDaemon de arriba; sin él los discos se quedan en cola.
- Cuotas (`medios.quota`): discos en cola o armándose por persona (`MEDIOS_CUOTA_DISCOS_PERSONA`, 3) y en la
  instalación (`MEDIOS_CUOTA_DISCOS_TOTAL`, 10); MB de ISO listas por persona (`MEDIOS_CUOTA_ISO_PERSONA_MB`,
  20480) y en la instalación (`MEDIOS_CUOTA_ISO_TOTAL_MB`, 102400). Pasado un tope, la petición responde 429.
- Antes de pedirlo y antes de bajar cada estudio se exige espacio para el doble de la capacidad sin tocar la
  reserva `MEDIOS_MIN_FREE_MB` (5120). Lo que baja del PACS se descomprime contando los bytes reales.
- Un disco con error borra toda su carpeta de trabajo (reintentar lo rehace desde cero).

## 3. Robot de quemado y etiquetado: carpeta vigilada

Los robots comunes (con su estación de control dentro del gabinete o aparte) traen un software que vigila
una carpeta compartida. `HotFolderPublisher` deja en `MEDIOS_DISC_HOT_FOLDER`:

| Archivo | Quién | Qué |
|---|---|---|
| `DISCOnnnnnn/<ETIQUETA>.ISO` o `DISCOnnnnnn/DISCO/...` | app | La imagen o el árbol (`MEDIOS_DISC_HOT_FOLDER_PAYLOAD` = `iso` o `carpeta`) |
| `DISCOnnnnnn.JOB` | app | Texto `CLAVE=VALOR` (CRLF), escrito al final y de forma atómica (`.TMP` y renombrar) |
| `DISCOnnnnnn.DON` | robot | Grabado y etiquetado: el trabajo pasa a «Grabada» |
| `DISCOnnnnnn.ERR` | robot | Falló; su contenido es el motivo que ve el usuario |

Claves del `.JOB`: `JOB_ID`, `COPIES`, `MEDIA` (CD o DVD), `VOLUME_LABEL`, `IMAGE` o `DATA` (ruta),
`LABEL_INSTITUTION`, `LABEL_PATIENT`, `LABEL_PATIENT_ID`, `LABEL_DATE`, `LABEL_STUDIES`.

Cada fabricante tiene su formato de trabajo (archivos JDF, JRQ o XML según la marca). Para un robot concreto
se agrega un traductor del `.JOB` a su formato o un adaptador nuevo que implemente
`App\Domain\Media\Disc\DiscPublisher`. La compatibilidad con un modelo de robot en particular está NO
VERIFICADA: no hubo robot para probar.

## 4. Carga de estudios previos desde CD/DVD (6)

Flujo del perfil IHE IRWF (Import Reconciliation Workflow), pantalla «Importar CD/DVD» (`/medios/importar`),
permisos `revisar-pacs` y `ver-pacientes`:

1. Se elige la carpeta del disco (o la unidad) o un ZIP. El navegador sube cada archivo por partes de 8 MB,
   en orden y sin reescribir (`POST /medios/importar/{id}/parte`). Tope `MEDIOS_IMPORT_MAX_MB` (2048) por
   importación; además, cuotas en bytes reales de las importaciones abiertas (subiendo o analizadas) por persona
   (`MEDIOS_CUOTA_IMPORT_PERSONA_MB`, 8192) y en la instalación (`MEDIOS_CUOTA_IMPORT_TOTAL_MB`, 40960), un máximo
   de importaciones abiertas por persona (`MEDIOS_CUOTA_IMPORT_ABIERTAS`, 5) y la reserva de disco
   (`MEDIOS_MIN_FREE_MB`). Las que no se envían ni se descartan se limpian a las `MEDIOS_IMPORT_HORAS` (24) con
   `rad:medios-limpiar` (`docs/launchd/com.INSTANCIA.medios-limpiar.plist`, cada 15 minutos).
2. `analizar`: abre los ZIP (con nombres propios, sin zip-slip, y con tope de lo descomprimido contado en bytes
   reales para todos los ZIP de la importación: el tamaño que declara un ZIP se puede forjar; si se pasa, la
   importación se descarta entera), valida con
   `dcmdump`, detecta el DICOMDIR y resume por estudio (paciente del disco, fecha, modalidades, imágenes).
   Los archivos que no son DICOM se cuentan y se ignoran. Sugiere expedientes con el mismo nombre y fecha
   de nacimiento (`NameMatcher`).
3. El personal elige el expediente y los estudios. Al enviar, sobre una copia y con `dcmodify`: PatientID,
   nombre, nacimiento y sexo pasan a los de la app, y el ID del disco queda en Other Patient IDs Sequence
   (0010,1002) con su emisor (`MEDIO EXTERNO` si el disco no trae).
4. C-STORE al PACS con `dcmsend`. `rad:pacs-ligar` los liga como cualquier estudio; si la fecha no coincide
   con un folio, quedan en la bandeja de ligado. Se borran los archivos subidos; queda el resumen.
   Bitácora `PACS_MEDIA_IMPORT`.

Si el mismo estudio ya está en el PACS (mismos SOP Instance UID), lo que pase depende del PACS (Orthanc:
`OverwriteInstances`).

## 5. Visor del disco: proyectos abiertos evaluados

Consulta en GitHub el 2026-11-19 (`gh api repos/<repo>` y su último release):

| Proyecto | Licencia | Versión | Para el disco |
|---|---|---|---|
| OHIF/Viewers | MIT | v3.13.14 | Es el visor del PACS, pero necesita servidor web; no abre desde `file://` |
| nroduit/Weasis | EPL-2.0 o Apache-2.0 | v4.8.0 | Desde la versión 4 solo hay instaladores nativos (weasis.org); ya no hay versión portátil que corra del disco sin instalar |
| ivmartel/dwv | GPL-3.0 | v0.37.0 | Copyleft: grabarlo en cada disco obliga a ofrecer su código; no encaja con la licencia comercial |
| rii-mango/Papaya | BSD con cláusulas propias | build-1455 | Su licencia dice «THIS PRODUCT IS NOT FOR CLINICAL USE» |
| cornerstonejs/dicomParser | MIT | v1.8.21 | Solo lee DICOM; no es visor |

Ninguno abre solo desde el disco, sin instalar y con licencia comercial limpia. Por eso el visor es propio
(`resources/disc-viewer/`, sin dependencias) y las imágenes van ya renderizadas por DCMTK (licencia BSD).
Si se quiere un visor de terceros además del propio, Weasis se puede copiar al disco como instalador
(EPL-2.0 o Apache-2.0), pero ya no sería «autoejecutable».

## 6. Límites conocidos

- El visor del disco trabaja sobre imágenes de 8 bits ya renderizadas con la ventana del archivo: brillo y
  contraste sí, ventana y nivel sobre los 16 bits no. Para eso está el DICOM del disco en cualquier visor DICOM.
- Multicuadro: el visor muestra el primer cuadro. El video va en el DICOM del disco, no en el visor.
- La ISO se arma con `hdiutil` (macOS) o `xorriso`/`mkisofs`; si ninguno está, el disco falla con el motivo.
- Probado con DCMTK 3.7.1. Con 3.7.0: NO VERIFICADO; si no trae `dcmencap`, se usa `pdf2dcm`.
- Declaración de conformidad DICOM: la app actúa como Storage SCU (dcmsend) y como FSC de medios
  (STD-GEN-CD, STD-GEN-DVD-JPEG, STD-GEN-DVD-J2K). Ya está en `DICOM_CONFORMANCE_STATEMENT.md`, secciones 3 bis
  y 3 ter.
