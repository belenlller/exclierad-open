# Objetos no DICOM al estándar y su correspondencia con IHE XDS-I

Numeral 5 de la cédula: «incorporación de objetos NO DICOM (imágenes, textos, fragmentos de video) a través
de un mecanismo recomendado por el perfil XDS de IHE, en forma manual y/o a través de una integración con
sistemas externos». Y numeral 52: enviar el reporte al PACS al terminar el diagnóstico.

## 1. Qué hace la app

Cada objeto se convierte en un objeto DICOM estándar dentro del estudio del paciente y se envía al PACS por
C-STORE (`docs/MEDIOS_DISCOS.md` §1). Código: `app/Domain/Media/NonDicom/`.

| Entrada | Objeto DICOM | Clase SOP | Herramienta |
|---|---|---|---|
| PDF (orden, informe, consentimiento, resultado externo) | Encapsulated PDF | 1.2.840.10008.5.1.4.1.1.104.1 | `dcmencap` (o `pdf2dcm`) |
| JPEG | Secondary Capture, JPEG Baseline sin recomprimir | 1.2.840.10008.5.1.4.1.1.7 | `img2dcm` |
| PNG, WebP, GIF | Igual, pasando antes a JPEG con GD | 1.2.840.10008.5.1.4.1.1.7 | `img2dcm` |
| Video (MP4, MOV, AVI, WebM, MPEG) | Video Photographic, MPEG-4 AVC/H.264 High Profile Level 4.1 (1.2.840.10008.1.2.4.102) | 1.2.840.10008.5.1.4.1.1.77.1.4.1 | `ffmpeg` (flujo H.264) y `dump2dcm` |

El original no se toca: se convierte una copia en una carpeta temporal que se borra al terminar. El PDF dentro
del DICOM es el original byte por byte (la prueba lo saca con `dcm2pdf` y compara el SHA-256).

**Ligado al paciente y al estudio** (`ObjectContext`):

- PatientID = número de expediente (lo que `rad:pacs-ligar` usa para emparejar); nombre, nacimiento y sexo de
  la app.
- StudyInstanceUID = el del estudio en el PACS si el folio ya está ligado, así el objeto cae en el mismo
  estudio que las imágenes. Si no, el que ya se generó para ese folio o uno nuevo (`2.25.<UUID>` o
  `MEDIOS_UID_ROOT`).
- AccessionNumber = folio; StudyDescription = servicios; serie propia 9001 con descripción «No DICOM: …».

**Formas de entrada:**

- Manual: «Al PACS» en cada adjunto PDF o imagen del expediente (`POST /medios/adjuntos/{id}/pacs`); en el
  expediente radiológico, por folio, «enviar informe aprobado» (52, `POST /medios/estudios/{id}/informe-pacs`)
  y «agregar documento, imagen o video» (`POST /medios/estudios/{id}/objeto`).
- Integración: `php artisan rad:no-dicom --entrada=<carpeta>`. Un sistema externo deja `<nombre>.<ext>` y,
  al final, `<nombre>.json` con `{"study_id": 123, "title": "..."}` o `{"patient_id": 45, ...}`. Lo procesado
  pasa a `procesados/` y lo fallido a `errores/` con un `.err`. Con `--adjuntos`, también los adjuntos de la
  app ligados a un estudio que aún no están en el PACS. Para un LaunchDaemon cada minuto.
- Permisos: rutas con `ver-imagenes`; además, quien envía un adjunto debe poder verlo donde vive
  (`ver-expediente` o, si es orden, `ver-worklist`) y la sede (`ImagingScope`); el informe pide
  `consultar-interpretaciones` y solo sale lo aprobado.

## 2. Metadatos que se registran

Cada envío deja una fila en `dicom_encapsulations` (solo altas) y `PACS_NON_DICOM_STORE` en `audit_log`:

| Campo | Qué es | DocumentEntry de XDS (ITI TF-3) |
|---|---|---|
| `dicom_patient_id` | PatientID del objeto | `patientId` y `sourcePatientId` (con la autoridad de la instalación) |
| `sop_instance_uid` | UID del objeto | `uniqueId` |
| `study_instance_uid`, `accession_number` | Estudio y folio | `referenceIdList` (StudyInstanceUID y Accession, como en XDS-I.b) |
| `title` | Título del documento | `title` |
| `mime` | Tipo del original | `mimeType` |
| `sop_class_uid`, `modality`, `kind` | Clase DICOM y tipo | `formatCode` y `typeCode` (códigos a acordar con el registro del hospital) |
| `source` | expediente, solicitud, informe, integracion, manual | `classCode` (a acordar) |
| `sha256`, `size_bytes` | Huella y tamaño del original | `hash` y `size` (XDS usa SHA-1: se calcula al publicar) |
| `created_at`, `created_by` | Cuándo y quién | `creationTime`, `author` |
| `target`, `status`, `sent_at` | A qué PACS y con qué resultado | (operación, no metadato XDS) |

## 3. Correspondencia con IHE XDS-I.b

En XDS-I.b, la fuente de imágenes (Imaging Document Source) guarda los objetos DICOM del estudio y publica en el
registro un manifiesto KOS que los referencia (ITI-41); el consumidor encuentra el manifiesto (ITI-18) y trae
los objetos (RAD-69 o WADO). Lo que ese mecanismo mueve son instancias DICOM del estudio. Al llevar el objeto
no DICOM a una clase DICOM estándar dentro del estudio, el PDF, la foto o el video quedan como instancias con el
paciente y el estudio en sus etiquetas, y entran en cualquier manifiesto KOS del estudio, en la consulta
DICOMweb del PACS y en el disco del paciente (`docs/MEDIOS_DISCOS.md`). Que IHE lo recomiende con esas palabras
está NO VERIFICADO contra el texto del marco técnico.

Lo que NO hay en el código: actores XDS de registro y repositorio, ni las transacciones ITI-41, ITI-18, RAD-68
o RAD-69, ni la generación del manifiesto KOS. Si el hospital tiene infraestructura XDS, falta un adaptador que
publique el manifiesto con los metadatos de la tabla anterior. Si el evaluador lee «XDS» como esos actores, el
numeral queda parcial; si acepta «objetos no DICOM al estándar DICOM, ligados, manual y por integración», queda
cubierto. Esa lectura la decide quien arma la propuesta.

## 4. Límites

- Video: necesita `ffmpeg` y `ffprobe` (`MEDIOS_FFMPEG`, `MEDIOS_FFPROBE`); en el equipo de desarrollo están; en el
  servidor, NO VERIFICADO. Se guarda el flujo H.264 en un solo fragmento; que un visor externo lo reproduzca
  está NO VERIFICADO (ffprobe sí lo decodifica: High, nivel 4.1, todos los cuadros).
- El expediente acepta hoy PDF e imágenes (`ExpedienteController`); el video entra por el expediente
  radiológico o por la carpeta de entrada.
- Tope por objeto: 512 MB (`medios.nondicom.max_mb`).
