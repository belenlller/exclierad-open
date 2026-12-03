# Colaboración en tiempo real sobre un estudio

Dos o más usuarios del sistema trabajan sobre el mismo estudio, cada uno en su equipo y con su navegador: lo que uno
hace en el visor aparece en los demás. No es escritorio compartido ni video: cada estación baja sus propias imágenes
del PACS con calidad diagnóstica y por el canal viaja solo el estado del visor (unos cientos de bytes por cambio).
Trae mensajes de texto y notas de voz grabadas para todos los participantes.

Viene **apagada** (`COLLAB_ENABLED=false`): sin la variable sus rutas responden 404, los botones no aparecen y no
se abre ningún puerto. Se eligió Laravel Reverb (MIT), sin Google ni servicios externos.

## Qué numerales de la cédula cubre

| Numeral | Qué pide | Cómo se cumple |
|---|---|---|
| 55 | Manipulación de la imagen que los demás ven en tiempo real | `public/ohif/exclie/colaboracion.js` publica cada cambio del visor y aplica los de los demás |
| 56 | Usuario a usuario y uno a varios | El anfitrión invita a uno o a varios (`POST /colaboracion`, `POST /colaboracion/{uuid}/invitar`); tope `COLLAB_MAX_PARTICIPANTS` |
| 57 | Algoritmos propios de sincronización, sin escritorio remoto | Estado del visor en coordenadas del paciente; nada de compartir pantalla |
| 58 | Bidireccional | Cualquiera publica en modo «todos actúan» |
| 59 | Control del anfitrión: todos colaboran o solo él | Modo `all` o `host`, que se hace valer en el servidor (ver abajo) |
| 62 | Poco ancho de banda | Ver «Ancho de banda» |
| 63 | Mensajes de texto a todos | `POST /colaboracion/{uuid}/mensajes` |
| 64 | Mensajes de voz a todos | Notas grabadas en el navegador (`MediaRecorder`) y subidas por HTTP |
| 65 | Sin instalar software | Solo navegador; el micrófono pide HTTPS (o `localhost`) |
| 68 | Notas y estado de los estudios en línea | El cambio de estado del estudio y las notas de colaboración (`StudyCollabNote`, rama de informes) llegan al momento a las sesiones abiertas de ese estudio |

## Cómo se usa

1. En Interpretaciones (junto a «Ver imágenes» y a cada DICOM subido) o en el expediente radiológico, botón
   **Colaborar**. Lista solo a los usuarios que pueden ver las imágenes de ese estudio; se elige a uno o a varios y
   quién controla la imagen (todos o solo el anfitrión). Se abre el visor con la sesión.
2. El invitado ve el aviso **Sesiones de colaboración** arriba de Interpretaciones (se revisa cada 20 segundos) y
   entra con un clic. Quien entra tarde recibe la foto del estado: disposición, cámara y ventana de cada visor y las
   mediciones vigentes.
3. En el visor, un panel abajo a la derecha muestra quién está en línea, el estado del estudio, las notas, el chat
   y el botón de nota de voz. El anfitrión cambia el modo («Todos actúan» o «Solo yo») y termina la sesión para
   todos. Una sesión sin terminar se cierra sola a las `COLLAB_SESSION_HOURS` (12 por omisión).

## Qué se sincroniza y qué no

Se sincroniza:
- disposición: protocolo de OHIF y su etapa, filas y columnas y la serie de cada visor (incluye MPR de 3 planos y
  la vista 3D);
- por visor: corte (stack), cámara en milímetros del paciente (zoom, desplazamiento, giro, plano del MPR y cámara
  3D), ventana y nivel, inversión, grosor del corte grueso y tipo de proyección (MIP, MinIP, promedio) y el preset
  del 3D;
- mediciones y anotaciones de Cornerstone: alta, cambio y baja, con sus puntos en coordenadas del paciente, y el
  estilo que pone el panel «Anotaciones y ROI» de `visor-exclie.js`.

Los visores se emparejan por posición en la cuadrícula y serie, no por el id interno de OHIF, así que dos pantallas
de distinto tamaño ven la misma anatomía.

No se sincroniza: la herramienta activa de cada quien (cada uno elige con qué mide), el puntero del ratón, los
paneles laterales de OHIF, segmentaciones (SEG/RTSTRUCT) y las capturas o GSPS que alguien guarde en el PACS
(eso pasa por su propio flujo). Las mediciones compartidas viven en la sesión; no se guardan en el PACS ni en el
estudio salvo que alguien las guarde con las herramientas normales del visor.

## Cómo está hecho

- **Publicar pasa por el servidor.** Cada cambio del visor es un `POST /colaboracion/{uuid}/estado` (agrupado: lo
  último de cada visor o anotación, a lo más cada 66 ms). El controlador
  (`app/Http/Controllers/Colaboracion/CollabSessionController.php`) comprueba que el usuario sea participante, que
  siga teniendo acceso al estudio y que el modo le permita actuar; valida el mensaje (tipo `layout`, `view` o `ann`,
  tope de 8,000 bytes) y lo reparte por Reverb con `ShouldBroadcastNow`, sin regresar al que lo mandó
  (`X-Socket-ID`).
- **Recibir es por WebSocket.** El script habla el protocolo de Pusher con Reverb directamente (sin Echo ni
  `pusher-js`) y se suscribe al canal de presencia `presence-collab.{uuid}`.
- **Los eventos de cliente están apagados** (`accept_client_events_from = none` en `config/reverb.php`): nadie
  puede mandar nada por el WebSocket sin pasar por el servidor. Por eso el modo «solo el anfitrión» no depende del
  navegador: un invitado que se salte el script recibe 403.
- **Foto del estado** para quien entra tarde: en caché mientras dura la sesión, una llave por pieza
  (`app/Domain/Colaboracion/CollabState.php`); se borra al terminar. No es dato clínico que deba guardarse.
  Lleva presupuesto (segunda revisión de seguridad 2.0, S2): hasta 100 anotaciones y 512 KB por sesión (413 al
  pasarse), 5 sesiones activas por anfitrión y 100 en la instalación (429) y 2,400 cambios por minuto por sesión
  además del límite por cuenta. `colaboracion:depurar` (cada hora; `docs/launchd/com.INSTANCIA.colaboracion-depurar.plist`)
  cierra las sesiones vencidas, borra su foto y, con `CACHE_STORE=database`, las filas vencidas de la tabla `cache`.
- **Entrar a una sesión sobre un ZIP** liga su UID por `LocalUidMap::claim` (S3): si el UID ya es de un estudio del
  PACS o de otro ZIP vigente, abrir o entrar da 409.
- **Notas de voz:** no viajan por el WebSocket (Reverb corta en 10,000 bytes). Se suben por HTTP a
  `storage/app/private/colaboracion/{uuid}/{id}.{webm|ogg|m4a}` y se sirven por
  `GET /colaboracion/{uuid}/voz/{id}` con la misma autorización (`app/Domain/Colaboracion/VoiceNote.php`).
- **Entrada al visor:** `GET /colaboracion/{uuid}/entrar` comprueba el acceso y redirige a
  `/ohif/viewer?StudyInstanceUIDs=...&collab={uuid}`. Sirve para estudios del PACS y para DICOM subido como ZIP.
- **Archivos propios:** `public/ohif/exclie/colaboracion.js` (cargado en `public/ohif/index.html` después de
  `visor-exclie.js`); de `visor-exclie.js` solo se tocó `setAnnotationStyle` para avisar el cambio de estilo.

## Quién entra y bitácora

`app/Domain/Colaboracion/CollabAccess.php`, mismo criterio que el visor y el proxy DICOMweb: personal activo con
`ver-imagenes`, dentro de su sede (`ImagingScope`) y, para estudios del PACS, con el UID permitido. El médico
referente y el enlace de paciente no entran. Además hay que ser anfitrión o invitado y la sesión debe estar activa.
Se comprueba al invitar, al autorizar el canal (`routes/channels.php`) y en cada petición, así que quien pierde el
permiso a media sesión deja de poder publicar, leer mensajes o bajar audio.

Tablas (migración aditiva `2026_11_19_500000_create_collab_sessions_tables.php`): `collab_sessions`,
`collab_participants` (invitado por, cuándo, primera y última entrada, salida, número de entradas) y
`collab_messages`. En `audit_log`: `COLLAB_SESSION_CREATED`, `COLLAB_INVITED`, `COLLAB_JOINED` (al autorizar el
canal), `COLLAB_LEFT`, `COLLAB_MODE_CHANGED`, `COLLAB_MESSAGE`, `COLLAB_VOICE_NOTE`, `COLLAB_VOICE_PLAYED` y
`COLLAB_ENDED`, con paciente, estudio, IP y navegador.

Límites (`config/colaboracion.php`): 20 participantes, texto de 2,000 caracteres, nota de voz de hasta 1 MB y 120
segundos. La nota se valida por sus primeros bytes (WebM, Ogg con Opus o MP4), no por el tipo que manda el
navegador, y su tamaño debe ser coherente con la duración declarada (a lo más 128 kbps). Cada ruta lleva su propio
límite de peticiones (`routes/colaboracion.php`).

## Cómo se enciende

Variables (`.env.example`):

```dotenv
COLLAB_ENABLED=true
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=<número>
REVERB_APP_KEY=<20 caracteres hex>
REVERB_APP_SECRET=<40 caracteres hex>
# Laravel llega a Reverb en el mismo equipo, sin TLS:
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
# El navegador abre el WebSocket en el dominio público, por nginx:
REVERB_ALLOWED_ORIGINS=sistema.<dominio>
COLLAB_WS_HOST=sistema.<dominio>
COLLAB_WS_PORT=443
COLLAB_WS_SCHEME=wss
```

Llaves propias de cada instalación, por ejemplo `php -r 'echo random_int(100000, 999999), " ", bin2hex(random_bytes(10)), " ", bin2hex(random_bytes(20)), PHP_EOL;'`.
No uses `php artisan reverb:install`: reescribe archivos del repo e instala paquetes de JavaScript que no hacen
falta. La llave (`REVERB_APP_KEY`) es pública, llega al navegador; el secreto no sale del servidor.

Con `COLLAB_WS_HOST` vacío el navegador usa el mismo dominio y puerto de la página y la CSP del visor confía en
`'self'`. Se recomienda escribirlo de todos modos: así `app/Support/ContentSecurityPolicy.php` agrega el origen
`wss://` explícito a `connect-src`, y no dependemos de que cada navegador trate `'self'` como válido para `wss:`.

Después: `php artisan migrate` (aditiva), `php artisan config:cache` y reiniciar Reverb.

## Servicio de Reverb

Comando: `php artisan reverb:start --host=127.0.0.1 --port=8080`. Escucha solo en el equipo; nginx le pasa el
WebSocket. Un solo proceso atiende miles de conexiones; con varios servidores de aplicación se escala con Redis
(`REVERB_SCALING_ENABLED`), que hoy no hace falta.

Plantilla launchd: `docs/launchd/com.INSTANCIA.reverb.plist` (cambiar `INSTANCIA`, rutas y el usuario de servicio
de la instalación). Sube el límite de archivos abiertos a 10,240 (cada conexión es un
descriptor). En cada despliegue hay que reiniciarlo para que tome el código nuevo:
`sudo launchctl kickstart -k system/com.INSTANCIA.reverb`.

## Regla de nginx (solo documentada, no aplicada)

En el `server` del dominio del personal, antes del `location /` que pasa a PHP. Solo `/app/`: es la ruta del
WebSocket. `/apps/` (la API con la que Laravel publica) no se publica, porque Laravel habla con Reverb en
`127.0.0.1`. Ninguna ruta de la app empieza con `app/` (`php artisan route:list`, 2026-11-19).

```nginx
# Colaboración en tiempo real: WebSocket de Laravel Reverb (docs/COLABORACION.md).
location ^~ /app/ {
    proxy_pass http://127.0.0.1:8080;
    proxy_http_version 1.1;
    proxy_set_header Host $http_host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 120s;   # Reverb manda ping cada 60 s
    proxy_send_timeout 120s;
}
```

La configuración de nginx se valida con el usuario con que corre nginx, nunca como root (como root cambia el dueño de
los directorios temporales). Reverb rechaza la
conexión si el `Origin` no está en `REVERB_ALLOWED_ORIGINS`.

## Ancho de banda (cédula 62)

Medido el 2026-11-19 con `tools/colaboracion/prueba-punta-a-punta.mjs` (tres Chrome sin ventana, estudio del PACS):

| Qué | Cuerpo que sale (POST) | Cuadro que llega por WebSocket |
|---|---|---|
| Cambio de un visor (cámara, corte, ventana) | 187 bytes en promedio, 492 como máximo | 328 en promedio, 664 como máximo |
| Cambio de disposición (por ejemplo, a MPR) | 330 en promedio, 357 como máximo | 500 en promedio, 533 como máximo |
| Medición nueva | 875 | 1,083 |
| Nota de voz de 2.5 s (Opus en WebM) | 8,348 (unos 27 kbps) | 347 (el aviso; el audio se baja al reproducirlo) |

Cada POST suma unos 1,900 bytes de cabeceras HTTP (sobre todo las cookies de sesión). Arrastrando sin parar, a 15
envíos por segundo, salen unos 31 KB/s de quien mueve y llegan unos 5 KB/s a cada participante; quieto, nada. Un
video de pantalla compartida pide del orden de cientos de kbps a varios Mbps de forma continua.

## Cómo se prueba

- `php -d opcache.enable_cli=0 vendor/bin/phpunit --no-progress tests/Feature/ColaboracionTest.php`: apagada por
  omisión, quién puede ser invitado, autorización del canal (participante con acceso; sin acceso, sin sesión o
  sesión terminada no entra) con su bitácora, modo «solo el anfitrión» en el servidor, validación y tope del
  estado, foto para quien entra tarde, nota de voz (tipo real, tamaño, duración, alcance de la sesión, quién la
  baja), texto y estado del estudio, y CSP.
- `node tools/colaboracion/sonda-sincronizacion.mjs`: dos Chrome sin Reverb, pasando los mensajes a mano
  (`collabtest=1`, solo en `127.0.0.1`).
- `node tools/colaboracion/prueba-punta-a-punta.mjs http://127.0.0.1:8765 <studyId> <studyImageId | pacs:UID>
  <carpeta>`: app local (`php -S 127.0.0.1:8765 -t public tools/colaboracion/router.php`) con Reverb corriendo y
  usuarios del sembrado demo. Tres Chrome de distinto tamaño y usuario (uno a varios) y un cuarto que entra tarde:
  2D en los dos sentidos, MPR, medición, modo del anfitrión (también el 403 del servidor), chat, nota de voz,
  entrada tarde, estado del estudio (68) y 3D. Guarda capturas y `bytes.json` en la carpeta indicada (dejarla en
  `storage/app/private/evidencia-colaboracion/`, fuera de git).

## Para después: mensajero interno y avisos masivos

No están construidos. El canal se dejó para que sirvan sin rehacerlo:
- `App\Events\Colaboracion\CollabBroadcast` reparte cualquier evento con nombre y datos a un canal; para un
  mensajero entre usuarios basta un canal privado por usuario (`user.{id}`) autorizado en `routes/channels.php` con
  la misma ruta `/broadcasting/auth`, y para avisos masivos un canal por sede o por rol.
- `collab_messages` ya guarda texto y voz con autor y fecha; un mensajero usaría la misma forma con su propio
  alcance (conversación en lugar de sesión), y la validación de voz (`VoiceNote`) se reutiliza tal cual.
- El cliente del WebSocket del visor (`connect`, `subscribe` en `colaboracion.js`) es protocolo de Pusher simple;
  en las pantallas de Vue se puede usar el mismo o `laravel-echo`.
- Se mantiene la regla: lo que se manda pasa por HTTP y el servidor lo valida y lo reparte; los eventos de cliente
  siguen apagados.

## Límites conocidos

- Depende de objetos internos del OHIF compilado (3.9.2: `window.cornerstone`, servicios de OHIF). Al subir de
  versión hay que repetir la prueba de punta a punta.
- Probado en Chrome sin ventana en macOS. Sin probar: Safari (graba en MP4), Firefox (Ogg), Edge, equipos con red
  lenta real y dos equipos físicos distintos.
- El micrófono solo funciona en HTTPS o en `localhost`.
- Con la caché `file` la foto del estado vive en el disco del servidor; con varios servidores de aplicación debe
  ser una caché compartida (Redis o base de datos).
- `/broadcasting/auth` acepta GET además de POST (así lo registra Laravel). Una página ajena no puede leer la
  respuesta, pero sí podría hacer que se anote una entrada en la bitácora de quien tenga la sesión abierta.
