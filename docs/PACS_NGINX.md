# nginx del visor OHIF (sistema. y resultados.)

Qué hay que agregar al nginx del servidor para que el visor de imágenes (OHIF de la app, `public/ohif`)
funcione completo en `https://sistema.<dominio>` (personal) y `https://resultados.<dominio>`
(pacientes). **Este documento no se aplicó en el servidor**: lo aplica quien despliega.

## Por qué hace falta

- **Aislamiento de origen (COOP/COEP).** OHIF usa `SharedArrayBuffer` para la reconstrucción
  multiplanar (MPR), el volumen 3D y los códecs WASM en hilos. El navegador solo lo da si el documento y
  sus *workers* llegan con `Cross-Origin-Opener-Policy: same-origin` y
  `Cross-Origin-Embedder-Policy: require-corp`. Sin ellas OHIF cae a CPU o desactiva MPR.
- **`.wasm` con su tipo.** Los decodificadores (JPEG 2000, JPEG-LS, HTJ2K) se compilan con
  `WebAssembly.instantiateStreaming`, que exige `Content-Type: application/wasm`. El `mime.types` de
  Homebrew ya lo trae; el bloque lo fija de todos modos para no depender de él.
- **Quién pone cada cabecera.** Hoy nginx sirve los estáticos de `/ohif/*` directamente desde
  `public/ohif`. Las rutas del SPA (`/ohif/viewer?...`) no son archivos: caen a Laravel, que exige
  sesión (personal con `ver-imagenes`, cuenta del paciente o cookie `pacs_gw` de esa sesión) y pone
  COOP/COEP en el documento si `PACS_VIEWER_ISOLATION=true` (`routes/web.php`, `$ohifSpa`). Por eso
  **nginx pone las cabeceras solo a los estáticos**. Si las pusiera también en la respuesta de PHP, la
  cabecera saldría dos veces (`same-origin, same-origin`) y el navegador la ignoraría.
- **El orden importa.** Un documento aislado no puede cargar *workers* que lleguen sin COEP. Por eso
  `PACS_VIEWER_ISOLATION` viene apagado: primero nginx (paso 2) y después la bandera (paso 4). Con la
  bandera apagada el visor funciona como hoy, sin MPR.

## `auth_request`: no aplica

Todo DICOMweb pasa por Laravel (`/api/dicomweb/*`, `DicomWebController`), que ya valida cada petición y
pone la contraseña de Orthanc del lado del servidor. Orthanc sigue solo en `127.0.0.1:8042` y nginx
**no** lo publica. Los estáticos de `/ohif` son el código del visor (sin datos de pacientes), así que no
necesitan `auth_request`.

`/pacs/authcheck` sigue disponible para un escenario futuro: publicar el DICOMweb de Orthanc
directamente por nginx, sin PHP, para ganar velocidad. Desde la revisión de seguridad 2.0 (I8) responde 404 si
el `.env` no trae `PACS_AUTHCHECK_SECRET` y nginx no lo manda en `X-Authcheck-Secret`. Ver `docs/portal-resultados.md` §«Gateway nginx».
No se recomienda ahora: habría que reescribir los `BulkDataURI` en Orthanc (`DicomWeb.PublicRoot`) y
agregar un `location` por cada ruta de Orthanc.

## Cambios

### 1. Archivo nuevo `/opt/homebrew/etc/nginx/<instancia>/ohif-headers.conf`

En nginx, un `add_header` dentro de un `location` anula todos los del `server`. Por eso este archivo
repite los tres de seguridad del server y agrega los del visor:

```nginx
# Cabeceras de los estáticos del visor OHIF (se incluye en cada location de /ohif).
add_header Strict-Transport-Security "max-age=31536000" always;
add_header X-Content-Type-Options nosniff always;
add_header X-Frame-Options SAMEORIGIN always;
add_header Cross-Origin-Opener-Policy same-origin always;
add_header Cross-Origin-Embedder-Policy require-corp always;
add_header Cross-Origin-Resource-Policy same-origin always;
```

### 2. En `/opt/homebrew/etc/nginx/<instancia>/nginx.conf`

Va dentro del `server { ... server_name sistema.<dominio> resultados.<dominio>; ... }`, **antes** de
`location / { ... }`. Es un solo server para los dos hosts: Laravel (`RestrictPortalHost`) decide qué
rutas responde cada uno.

```nginx
    # ── Visor OHIF (public/ohif) ─────────────────────────────────────────────
    # Estáticos con COOP/COEP; las rutas del SPA (/ohif/viewer…) caen a Laravel, que pone las mismas
    # cabeceras en el documento y exige sesión. Ver docs/PACS_NGINX.md.
    location = /ohif/ {
      rewrite ^ /index.php last;
    }
    location ^~ /ohif/ {
      include /opt/homebrew/etc/nginx/<instancia>/ohif-headers.conf;
      try_files $uri /index.php?$query_string;

      # Decodificadores WebAssembly (sin add_header propio: hereda las cabeceras de arriba).
      location ~* \.wasm$ {
        types { application/wasm wasm; }
        default_type application/wasm;
        try_files $uri =404;
      }
      # Configuración del visor: sin caché, para que un despliegue se vea de inmediato.
      location = /ohif/app-config.js {
        include /opt/homebrew/etc/nginx/<instancia>/ohif-headers.conf;
        add_header Cache-Control "no-cache" always;
        try_files $uri =404;
      }
    }
```

Notas:
- `location = /ohif/` evita un 403: `try_files $uri` encontraría la carpeta `public/ohif/` y nginx
  buscaría un `index.php` dentro. Así cae a Laravel (`/ohif` → visor) con la URI original.
- `/api/dicomweb/*`, `/pacs/*`, `/imagenes/*` y `/resultados/*` no cambian: siguen por
  `location /` → `index.php`.
- `client_max_body_size`: el visor ya no solo lee. Desde la extensión propia (la nota de diseño interna) manda POST a
  `/api/viewer/*` (GSPS, KO, película y capturas secundarias con imágenes JPEG o PNG en base64). En el `server`
  del sistema, `client_max_body_size 32m;` y en PHP-FPM `post_max_size` de al menos 32M; sin eso, una película
  o una serie reformateada grande responde 413.

### 3. Probar y recargar

```sh
sudo /opt/homebrew/bin/nginx -t -c /opt/homebrew/etc/nginx/<instancia>/nginx.conf
sudo launchctl kickstart -k system/com.<instancia>.nginx
```

### 4. Encender el aislamiento en la app

En `/opt/<instancia>/shared/.env`: `PACS_VIEWER_ISOLATION=true`. Después, como `_www`,
`php artisan config:cache` y reiniciar `com.<instancia>.phpfpm`.

### 5. Verificar

```sh
# Estático: COOP/COEP y una sola vez cada una
curl -sI https://sistema.<dominio>/ohif/app-config.js | grep -iE "cross-origin|cache-control"
# WASM con su tipo
curl -sI https://sistema.<dominio>/ohif/031089e563a18ada8441.wasm | grep -i content-type   # application/wasm
# Documento del visor sin sesión: al login (sistema.) o a /resultados (resultados.), nunca el visor
curl -sI "https://sistema.<dominio>/ohif/viewer?StudyInstanceUIDs=1.2.3" | grep -i location
curl -sI "https://resultados.<dominio>/ohif/viewer?StudyInstanceUIDs=1.2.3" | grep -i location
# Proxy sin permiso: 401
curl -s -o /dev/null -w "%{http_code}\n" https://resultados.<dominio>/api/dicomweb/studies   # 401
```

En el navegador, con sesión del personal: abrir un estudio y, en la consola, `crossOriginIsolated` debe
dar `true`. En el visor, el botón de MPR debe estar activo.

## Para deshacer

Primero `PACS_VIEWER_ISOLATION=false` (y `config:cache`); después quitar los `location` de `/ohif`
del server y borrar `ohif-headers.conf`, `nginx -t` y `kickstart`. El visor sigue abriendo, sin MPR.
