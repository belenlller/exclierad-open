# Médico referente: imágenes e informes de lo que envió (cédula 14 y 66)

Describe lo implementado en ExclieRAD 2.0. Toca control de acceso
sobre datos clínicos: lleva revisión de seguridad independiente antes de producción.

## Qué hace

- Permiso propio `ver-imagenes-referente` (`app/Support/ReferrerImaging.php`), separado de `ver-imagenes` y del
  esquema maestro y residente. Solo la cuenta Médico referente (rol `DOCTOR`), activa y ligada a su ficha
  (`users.doctor_id`).
- **Apagado por omisión.** Lo enciende el Administrador para el centro (ajuste `referrer_imaging_enabled`,
  Configuración › Sistema) y lo retira a un médico en particular (`users.referrer_imaging_revoked_at`). Rutas
  `PUT /configuracion/referente-imagenes` y `PUT /configuracion/usuarios/{user}/referente-imagenes`, con
  `can:es-admin`.
- **Alcance:** los estudios que él envió (`studies.doctor_id`), de cualquier sede, como `AccountScope`.
- **Rutas propias** `/referente/imagenes/*` (información del estudio, visor, expediente radiológico, comparativo y
  miniatura), aparte de las del personal. `CuentaExternaSoloConsulta` solo deja pasar ahí al rol `DOCTOR`.
- **DICOMweb** (`app/Http/Controllers/Api/DicomWebController.php`): el referente tiene su propia regla en QIDO,
  WADO, metadata, bulk y DICOM subido (`assertReferrerAccess` y `guardLocal`); `launch` le da 403; listar el PACS,
  403. `/pacs/authcheck` aplica la misma regla.
- **Pantallas:** botones «Ver imágenes» y «Expediente radiológico» en Procedimientos
  (`resources/js/Components/Referente/ReferrerImagingActions.vue`) y tarjeta de ajustes
  (`ReferrerImagingSettings.vue`). En el expediente radiológico el referente compara por su ruta, ve el enlace
  al informe aprobado y no ve grabado de discos ni envíos al PACS.
- **Bitácora** (`audit_log`, nombres estables): `REFERRER_IMAGES_VIEW`, `REFERRER_EXPEDIENTE_VIEW`,
  `REFERRER_DICOMWEB_ACCESS` (una vez por estudio cada 30 minutos), `REFERRER_IMAGES_DENIED`,
  `REFERRER_REPORTS_VIEW`, `REFERRER_IMAGING_SETTING` y `REFERRER_IMAGING_USER`.

## Numeral 66 (acceso remoto)

Es la misma aplicación web, sin cliente instalado. Si el hospital quiere limitarlo a su red, se hace en nginx
(`allow` y `deny` por rango), no en el código.

## Pruebas

`tests/Feature/ReferrerImagingTest.php`: apagado queda igual que antes; encendido ve lo suyo por cada vía y queda
en la bitácora; 403 en lo ajeno por cada vía, incluida la petición directa a DICOMweb; retiro por médico; sin
ficha no ve nada; cada consulta de informe queda anotada; los demás puestos no cambian.
`tests/Feature/AccesoImagenesYSesionTest.php` cubre el cierre de ExclieRAD 2.0 para el resto del personal (DICOM
subido y `/pacs/authcheck` piden `ver-imagenes`).
