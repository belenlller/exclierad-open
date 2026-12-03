# Portal de resultados de pacientes

Se sirve en `https://resultados.<dominio>` (`PORTAL_URL`). Sigue la norma
compartida de identidad y portal de la familia Exclie. Decisión de producto D-11: **el QR lleva al paciente a su estudio
(imágenes) y a su interpretación.**

## Semántica de uso del enlace y del QR

Un **enlace** es un token de **un estudio**. Sale de cinco lugares: el QR del PDF, el correo, WhatsApp, la ficha de
recepción y el autoservicio por correo.

| Regla | Cómo queda |
|---|---|
| Valor | Opaco y aleatorio (`Str::random(40)`). En la base solo vive su **SHA-256** (`result_tokens.token_hash`). El valor en claro existe en memoria al emitirlo y en la URL que se entrega. Nunca se guarda en la base ni en la sesión |
| Vigencia | **72 h** si lo emite el personal (QR, correo, WhatsApp, ficha). **7 días** en el autoservicio por correo. Al vencer, se pide otro |
| Apertura | El token **nunca da acceso solo**: la apertura pide la **fecha de nacimiento**. La fecha es defensa en profundidad, no una contraseña. El factor principal es el token |
| Intentos | Los fallos se cuentan **en el token** (`failed_attempts`), no en la sesión, así que reabrir el enlace no los reinicia. **5 fallos bloquean el token** (`locked_at`). Un acierto pone los fallos en cero. El bloqueo lleva a `/resultados/bloqueado`, la reemisión: pedir un enlace por correo o acudir a recepción con INE |
| Un solo uso (norma §4.1; hallazgo 2026-11-02) | **Por omisión el enlace es de UN SOLO USO** (`PORTAL_TOKEN_SINGLE_USE=true`): el primer 2.º factor correcto lo **sella de forma atómica** (`used_at`, `UPDATE … WHERE used_at IS NULL`) y abre **una** sesión (id regenerado, ≤ 60 min). Esa misma sesión puede reabrir el enlace; cualquier otra (otro navegador, reenvío, captura del QR) recibe «ya se usó» y pide uno nuevo por correo, entra con su cuenta o acude a recepción. Antes `used_at` se escribía pero no se respetaba: el enlace servía todas sus 72 h. **Decisión de cada instalación:** `PORTAL_TOKEN_SINGLE_USE=false` regresa al modo anterior (cada apertura vuelve a pedir el 2.º factor y el papel sirve 72 h). `last_used_at` y `use_count` siguen contando |
| Alcance | La sesión del enlace ve **solo ese estudio**: interpretación, PDF e imágenes. El historial completo es **solo con cuenta** (norma §2.1). Mientras el token esté vigente se ofrece «Crear mi cuenta» |
| Duración de la sesión | Como máximo `PORTAL_TOKEN_SESSION_MINUTES` (60). Muere antes si el token vence, se revoca o se bloquea: se revisa en cada petición |
| Revocación | La hace el personal (uno o todos los vigentes, con motivo). Es inmediata: corta el enlace, las sesiones abiertas y el visor de imágenes |
| PDF bajado en el portal | Su QR es un token nuevo que **vence con el enlace que abrió la sesión**, así que no alarga el acceso |

Queda por decidir la **opción A** de la nota de diseño del portal §2: un código impreso de larga vida y
revocable. Hoy se aplica la opción B: 72 h, y el papel caduca. Para un resultado viejo, el paciente pide un enlace
nuevo por correo o en recepción.

## Pantalla del resultado (D-11)

Se llega por `/resultados/dashboard` (sesión del enlace) o por `/resultados/estudio/{id}` (cuenta, o el estudio del
enlace). Muestra:
- la **interpretación aprobada vigente**, en HTML saneado en el servidor (`App\Support\ClinicalHtmlSanitizer`: lista
  blanca, sin atributos, descarta `script`, `style`, `iframe`, `svg`, `img` y formularios);
- **«Ver PDF»** (en línea) y **«Descargar PDF»** (`?descargar=1`);
- **«Ver imágenes»**:
  - `/resultados/estudio/{id}/imagenes` firma un **enlace HMAC-SHA256** (`App\Support\PacsViewerGrant`);
  - el enlace va atado a los `StudyInstanceUID` de ese estudio (uno o varios, si la modalidad partió la sesión;
    ver `docs/PACS_LIGADO.md`), al id del estudio, a la **sesión** que lo pidió y al token. Vida:
    `PACS_VIEWER_TTL`, con **tope duro de 1800 s**. Quitar una liga en la bandeja corta el visor al instante;
  - el validador `/pacs/ver` deja la cookie `pacs_gw` (HttpOnly, SameSite=Lax, sin cifrar porque la protege la
    firma) y abre el visor en `PACS_VIEWER_PATH`.

### Visor y proxy DICOMweb

- `/ohif*` y `/api/dicomweb/*` pasan por `AuthorizeImagingAccess`. Entran el personal, la cuenta del paciente o una
  cookie `pacs_gw` válida de **esta** sesión.
  - Cookie alterada, vencida o de otra sesión: **401**.
  - Otro estudio, un listado del PACS sin UID o una lista de UIDs: **403**, en `DicomWebController::assertPacsAccess`.
- Las credenciales de Orthanc solo existen en el servidor (`PACS_ORTHANC_*` en `.env`); el proxy las inyecta. Sin
  `PACS_ORTHANC_PASSWORD` el proxy queda apagado. Orthanc corre en el servidor (`127.0.0.1:8042`, usuario de
  solo lectura); las pruebas lo simulan con `Http::fake`.
- Los `BulkDataURI` que arma Orthanc (`http://127.0.0.1:8042/dicom-web/…`) se reescriben al mismo proxy y host
  (`/api/dicomweb/…/bulk/…`), donde vuelven a pasar por el control de acceso (PDF encapsulados, video).
- Cabeceras COOP/COEP y `.wasm` del visor: `docs/PACS_NGINX.md`.
- **Gateway nginx** (opcional; guía del visor §2): `/pacs/authcheck` responde a `auth_request`. Hay que pasarle la URI
  original:

```nginx
location = /pacs/authcheck {
    internal;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME <ruta>/<app>/public/index.php;
    fastcgi_param REQUEST_URI /pacs/authcheck;
    fastcgi_param HTTP_X_ORIGINAL_URI $request_uri;   # la URI que pidió el visor
    fastcgi_param HTTP_X_AUTHCHECK_SECRET <PACS_AUTHCHECK_SECRET>;   # el mismo valor del .env
    fastcgi_param CONTENT_LENGTH "";
    fastcgi_pass 127.0.0.1:<php-fpm>;
}
```

  Sin `PACS_AUTHCHECK_SECRET` en el `.env`, o sin esa cabecera, la ruta responde 404: solo sirve a nginx y no
  queda de oráculo para el navegador (revisión de seguridad 2.0, I8). El estudio sale de la **ruta**
  (`/studies/<uid>`) y de lo que pida la consulta (`StudyInstanceUID`, `StudyInstanceUIDs`, `0020000D`, también
  multivalor): todos tienen que ser de la cookie o de la persona; una URI con «..» se niega.
  Responde 200 solo si la URI pide **el mismo** estudio de la cookie. Es el arreglo al hallazgo de la nota
  la nota de diseño del portal: la cookie de la guía servía para todo el PACS.

## Bitácora (`audit_log`, solo se agregan registros)

| Momento | Acción |
|---|---|
| Emisión de un enlace (con canal y vencimiento) | `RESULT_TOKEN_ISSUED` |
| Reemisión en recepción | `RESULT_TOKEN_REISSUED` |
| Ficha impresa | `RESULT_FICHA_PRINTED` |
| Revocación (quién y motivo) | `RESULT_TOKEN_REVOKED` |
| Abrir el enlace | `PATIENT_PORTAL_TOKEN_OPENED` |
| Enlace rechazado (desconocido, vencido, revocado o bloqueado) | `PATIENT_PORTAL_TOKEN_REJECTED` |
| 2.º factor fallido (con el conteo) | `PATIENT_PORTAL_2FA_FAILED` |
| Token bloqueado | `PATIENT_PORTAL_TOKEN_LOCKED` |
| 2.º factor correcto (primer uso y número de usos) | `PATIENT_PORTAL_TOKEN_ACCESS` |
| Ver la interpretación | `RESULT_REPORT_VIEW` |
| Ver el PDF | `RESULT_PDF_VIEW` |
| Descargar el PDF | `RESULT_PDF_DOWNLOAD` |
| Abrir el visor | `RESULT_IMAGES_VIEW` |
| Llegada con un enlace que el portal no reconoce (solo el nombre del parámetro, nunca su valor) | `PORTAL_UNRECOGNIZED_LINK_SEEN` |

Cada registro de acceso lleva `via` (`token`, `account` o `staff`), IP y agente. El paciente con cuenta ve su parte en
`/portal`, en la sección «Accesos a tu expediente».

## Enlaces no válidos y nuevos enlaces

- **No existe ni existirá** una entrada de paciente con su identificador y su fecha de nacimiento; hay una prueba
  que lo verifica. La fecha de nacimiento solo sirve como 2.º factor de un token.
- La portada `/resultados` tiene el apartado **«¿Su enlace o código QR no funciona?»**, con dos caminos:
  - correo registrado: respuesta neutra y throttle de 3 por minuto;
  - **recepción con INE**: el personal reemite.
  Un enlace con parámetros que el portal no emite (`?c=`, `?token=`…) llega a ese aviso, que dice que ya no es
  válido.
- Del lado del personal, en Lista de trabajo → Registrar entrega → **«Reemitir enlace / imprimir ficha con QR»**
  (`/studies/{id}/enlaces`):
  - muestra el estado de cada enlace;
  - reemite, con la opción de revocar los anteriores. El enlace en claro se ve una sola vez;
  - imprime la ficha: QR + URL + vencimiento + instrucciones, **sin credenciales ni fecha de nacimiento**;
  - revoca.
  Permisos: `entregar-resultados` y la `StudyPolicy` por sucursal. Revocar exige además `editar`, así que el
  capturista no puede.

## Host y cabeceras

- `RestrictPortalHost`: en el host de `PORTAL_URL` solo responden `/resultados*`, `/portal*`, `/ohif*`,
  `/api/dicomweb/*`, `/pacs/*` y los estáticos. Lo demás da 404: el login del personal, la lista de trabajo, etc.
- Todo lo que sale por ese host, y todas las rutas del portal (`portal.secure`), lleva:
  - `X-Robots-Tag: noindex…`;
  - `Cache-Control: no-store`;
  - `Referrer-Policy: no-referrer`.
  Las páginas Vue del portal declaran `<meta name="robots" content="noindex">`.
- Los enlaces que se generan desde `sistema.<dominio>` apuntan a `PORTAL_URL` (`App\Support\PortalUrl`).
- Hay que dejar `SESSION_DOMAIN` vacío: así la cookie del portal y la del sistema interno no se comparten.

## Aviso de privacidad (LFPDPPP, DOF 20-mar-2025)

- Los datos del portal se obtienen por medio electrónico, así que cada pantalla lleva el **aviso simplificado**
  (art. 16, fracción II) y el enlace al **integral** del sitio público: componente `PortalPrivacyNotice.vue`, con el
  texto que arma `App\Support\PrivacyNotice::summary()` y llega en la prop `brand` (`privacy_summary`,
  `privacy_short_url`, `privacy_url`, `privacy_transfer_url`).
- `BRAND_PRIVACY_URL` es el aviso integral; `BRAND_PRIVACY_SHORT_URL` el simplificado (vacío = el integral).
- El consentimiento para la Bóveda del Paciente en Exclie (D-18) todavía **no tiene función**: solo existe su texto
  versionado (`PrivacyNotice::exclieConsentText()`, tipo `ConsentForm` `enlace_exclie`) y el enlace a la sección
  `#exclie` del aviso integral. Cuando se construya, se guarda la versión y el SHA-256 del texto aceptado.
- Pruebas: `tests/Feature/PrivacyNoticeTest.php`.

## Pruebas

| Archivo | Qué cubre |
|---|---|
| `tests/Feature/ResultPortalAccessTest.php` | Hash, contador y bloqueo, alcance, intento cruzado, semántica de uso, 72 h, revocación, saneado, PDF, bitácora y transición |
| `tests/Feature/ResultPortalImagesTest.php` | HMAC (alterado, vencido y de otra sesión dan 401), tope de 30 min, proxy con credenciales del servidor, `authcheck`, revocación del visor, JPEG propio y ajeno (403) |
| `tests/Feature/StudyResultLinksTest.php` | Reemisión, ficha, revocación y roles |
| `tests/Feature/ResultPortalHostTest.php` | Cabeceras en todas las rutas, host exclusivo y enlaces al host del portal |
| `tests/Feature/PacsViewerTest.php` | Enlace HMAC con varios UID del estudio (y nada más), liga quitada = 401, cuenta con UID ligados, BulkDataURI |

## Pendiente

- ~~Ligar `studies.pacs_study_uid` sin captura manual~~: `rad:pacs-ligar` (`docs/PACS_LIGADO.md`).
- Lista de trabajo DICOM (plugin Worklists) para que la modalidad tome el número de expediente de la app.
- OTP y enlaces por SMS o WhatsApp para pacientes sin correo.
- Decidir si el QR impreso pasa a larga vida y revocable (opción A).
