# Dictado local de interpretaciones (whisper.cpp, sin nube)

Con `DICTATION_PROVIDER=local` el botón **Dictar** de Interpretaciones graba en el **navegador** (por
`https://`, nunca desde el servidor) y transcribe con **whisper.cpp**, que corre en el mismo servidor y solo
escucha en `127.0.0.1`. **La voz no sale del equipo**: no se usa Google, Vertex ni Anthropic, y **no se cobran
créditos de IA**. El texto **aparece mientras se dicta** y al detener se separa en Técnica / Hallazgos /
Impresión con **comandos de voz**, no con un modelo.

Con `DICTATION_PROVIDER=cloud` (valor por defecto) todo sigue como antes: una sola subida, Gemini transcribe y
Opus/Gemini estructura, con cobro de créditos.

## Variables del `.env`

| Variable | Valor de referencia | Notas |
|---|---|---|
| `DICTATION_PROVIDER` | `local` | `cloud` vuelve al flujo con Gemini + Opus |
| `DICTATION_LOCAL_URL` | `http://127.0.0.1:8178` | Solo se aceptan `127.0.0.1`, `::1` o `localhost`; otra URL responde 503 sin enviar nada |
| `DICTATION_LOCAL_TIMEOUT` | `50` | Segundos por petición a whisper. Menor que el `fastcgi_read_timeout` de nginx (60 s por defecto) |
| `DICTATION_FFMPEG` | `/opt/homebrew/bin/ffmpeg` | ffmpeg nativo (Homebrew en macOS) |
| `DICTATION_LOCAL_PROMPT` | (vacío) | Opcional. Vacío usa `LocalDictationService::DEFAULT_PROMPT` (vocabulario radiológico) |

Después de cambiar el `.env` en producción hay que regenerar la caché de configuración (lo hace el
despliegue) y recargar php-fpm.

## Cómo fluye un dictado

1. **Captura (navegador).** `getUserMedia` (solo funciona en `https://`) con cancelación de eco, supresión de
   ruido y ganancia automática. `MediaRecorder` graba **webm/opus en Chrome** y **mp4/aac en Safari**
   (Firefox: webm u ogg).
2. **Fragmentos.** Un medidor de voz (Web Audio) corta el audio en las **pausas**: un fragmento de más de 4 s
   se cierra en una pausa de 1.5 s; uno de más de 15 s, en cualquier pausa de 0.6 s; **tope de 30 s**. Cada
   fragmento usa un `MediaRecorder` nuevo, así que es un archivo completo; el siguiente arranca antes de cerrar
   el anterior, sin hueco. Un fragmento sin señal (silencio real) no se sube.
3. **Subida en orden.** Los fragmentos van **uno a la vez y en orden** a `POST /interpretations/dictate/segment`
   y el texto se va mostrando en «Transcripción en vivo».
4. **Conversión (servidor).** `LocalAudioConverter` corre el **ffmpeg nativo** sin shell sobre el temporal de
   la subida y saca **PCM 16 kHz mono por stdout**; PHP le pone el encabezado WAV en memoria. Sin archivos
   intermedios.
5. **Transcripción.** El WAV va en el cuerpo de la petición a whisper-server (`127.0.0.1:8178`), que lo lee en
   memoria. ~0.9–1.1 s por fragmento de 6–12 s.
6. **Al detener.** Se espera a que terminen los pendientes, el texto completo va a
   `POST /interpretations/dictate/structure` (solo texto, sin audio) y se abre la **misma vista previa** de
   siempre para revisar y aplicar.

**¿Por qué ffmpeg en el app y no `--convert` de whisper-server?** Con `--convert`, whisper-server guarda la
subida en su carpeta temporal y, **si ffmpeg falla, el audio se queda en disco** (medido el 2026-10-23 con un
archivo corrupto). Con la tubería, el único archivo es el temporal de la subida, que PHP borra al terminar la
petición pase lo que pase, y whisper-server ya no ejecuta nada sobre lo que sube el navegador.

**ffmpeg y audio no confiable:** solo acepta los contenedores de audio esperados
(`-format_whitelist matroska,webm,mov,mp4,m4a,ogg,wav,mp3`) y el protocolo de archivo
(`-protocol_whitelist file,pipe`). Probado: un «audio» que en realidad es un `concat` o una lista HLS no lee
otros archivos ni sale a la red.

## Estados en pantalla

| Estado | Qué se ve |
|---|---|
| Pidiendo el micrófono | Botón «Micrófono…» |
| **Grabando** | Panel rojo con el tiempo, el nivel de voz, los comandos y «Transcribiendo N fragmentos…» si hay pendientes |
| Transcripción en vivo | El texto acumulado, que crece mientras se dicta |
| **Transcribiendo** (tras Detener) | Panel azul «Terminando la transcripción (N pendientes)…» |
| **Error** | Panel ámbar con el motivo; si ya había texto, botón **«Usar lo transcrito»** |

## Límites

| Límite | Valor | Respuesta |
|---|---|---|
| Tamaño por fragmento | 5 MB (30 s de opus pesan ~200 KB) | 422 de validación |
| Duración por fragmento | 60 s (el navegador corta a 30 s) | 422 «La grabación dura más de 60 segundos» |
| Throttle por usuario | 40 peticiones por minuto en `segment` y `structure` (un dictado normal usa 2 a 6) | 429; el navegador espera 3 s y reintenta |
| Timeout servidor → whisper | 50 s | 503 |
| Timeout navegador → servidor | 60 s | «La transcripción tardó demasiado» |
| Texto para estructurar | 30,000 caracteres (~30 min de dictado) | 422; el navegador pone todo en Hallazgos |
| Dictado de una sola subida | 25 MB y 600 s | Solo para clientes que suban la grabación completa |

- **Servicio caído** (whisper o ffmpeg no responden): **503** «El dictado local no está disponible en este
  momento… El audio no se envió a ningún servicio externo». El navegador deja de grabar, conserva lo
  transcrito y **no cae a la nube**.
- **Audio ilegible** (ffmpeg no lo lee): 422 por fragmento; el navegador lo omite, avisa y sigue.
- **Fallo de red:** un reintento a los 1.5 s; si vuelve a fallar, error con lo ya transcrito disponible.
- **Sesión vencida** (401/419): «Tu sesión expiró. Recarga la página».
- nginx ya acepta hasta 256 MB y el pool de php-fpm `upload_max_filesize = 256M`.

## Permisos del micrófono

Si el navegador no da el micrófono, el panel lo explica según el error:

- **Permiso negado:** Chrome: clic en el ícono a la izquierda de la dirección → Micrófono → Permitir.
  Safari: menú Safari → Configuración… → Sitios web → Micrófono → «Permitir» para este sitio. En Mac,
  además: Configuración del Sistema → Privacidad y seguridad → Micrófono → activar el navegador.
- **Sin micrófono:** conectar uno o revisar que esté encendido.
- **Micrófono ocupado:** cerrar la aplicación que lo usa (Zoom, Teams, otra pestaña).
- **Sin https:** abrir el sistema con `https://` y el dominio (no con la IP ni con `http`).

## Comandos de voz

| Dice el radiólogo | Resultado |
|---|---|
| «técnica…» | Lo que sigue va a **Técnica** |
| «hallazgos…» / «descripción…» | Lo que sigue va a **Hallazgos** |
| «impresión diagnóstica…» / «impresión…» / «conclusión…» / «diagnóstico…» | Lo que sigue va a **Impresión** |
| «punto y aparte» / «nuevo párrafo» | Punto y salto de línea |
| «nueva línea» / «nuevo renglón» | Salto de línea |
| «punto y seguido» | Punto y la oración siguiente con mayúscula |

- Un comando de sección cuenta solo **al inicio o después de una pausa** (Whisper la puntúa con punto o coma)
  y **seguido de una pausa**. «Con técnica de supresión grasa» no parte el texto.
- **Sin comandos, todo va a Hallazgos** y el radiólogo lo acomoda en la vista previa antes de aplicar.
- Con el proveedor local no se proponen diagnósticos CIE: el radiólogo los agrega como siempre.

## Bitácora (`audit_log`)

- `DICTATION_LOCAL` por fragmento (`mode: segment`, `dictation` (uuid del dictado), `segment`, `seconds`,
  `response_ms`, `chars`, `audio_bytes`) o por subida completa (`mode: single`, más `sections`).
- `DICTATION_LOCAL_FAILED` con `reason: unavailable | audio`.
- **Nunca audio ni texto.** No se crean `ai_usage_logs` ni movimientos del monedero.

## Servicio en el servidor

| Dato | Valor |
|---|---|
| LaunchDaemon | `com.<instancia>.whisper` (`/Library/LaunchDaemons/com.<instancia>.whisper.plist`; copia en `infra/whisper/` del proyecto). Permitido por el prefijo `com.<instancia>.` del vigía |
| Binario | `/opt/homebrew/opt/whisper.cpp/bin/whisper-server` (Homebrew `whisper-cpp` 1.9.5, Metal), **sin `--convert`** |
| Escucha | `127.0.0.1:8178` (`GET /health`, `POST /inference`) |
| Usuario | `_whisper` (UID/GID 310, sin shell ni home). Solo tiene paso (ACL `search`) por `/opt/<instancia>` |
| Modelo | `/opt/<instancia>/whisper/models/ggml-large-v3-turbo.bin` (SHA256 en `SHA256SUMS.txt` junto al modelo) |
| VAD | `ggml-silero-v6.2.0.bin`: corta silencios y evita que Whisper invente frases en las pausas |
| Bitácora | Al log unificado de macOS (sin texto dictado): `sudo log show --last 1h --predicate 'process == "logger" AND eventMessage CONTAINS "whisper"'` |

## Cómo probarlo

1. **El servicio** (en el servidor). Whisper ya no convierte: hay que darle WAV.
   ```sh
   curl -s http://127.0.0.1:8178/health          # {"status":"ok"}
   say -v Paulina --data-format=LEI16@16000 -o /tmp/prueba.wav \
     "Técnica. Ultrasonido de abdomen. Hallazgos. Hígado normal. Impresión diagnóstica. Estudio normal."
   curl -s http://127.0.0.1:8178/inference -F file=@/tmp/prueba.wav -F language=es -F response_format=json
   rm /tmp/prueba.wav
   ```
   **Nunca con audio real de pacientes.**
2. **Las pruebas del app** (ffmpeg y whisper simulados, sin red):
   ```sh
   php -d opcache.enable_cli=0 vendor/bin/phpunit --filter 'LocalDictation|DictationVoiceCommands|LocalAudioConverter'
   node --test tests/js/useLocalDictation.test.mjs   # el composable con MediaRecorder/fetch simulados
   ```
3. **En el navegador**, en `https://<dominio>` con `DICTATION_PROVIDER=local`: Interpretaciones → **Dictar**.
   Probar en **Chrome y en Safari**:
   - el texto aparece mientras se dicta;
   - al detener se abre la vista previa con las secciones;
   - negando el permiso del micrófono sale la ayuda de cada navegador.
4. **Que no cae a la nube:** `sudo launchctl bootout system/com.<instancia>.whisper`, dictar (debe salir «Dictado
   local no disponible» con «Usar lo transcrito» si ya había texto) y volver a levantarlo con
   `sudo launchctl bootstrap system /Library/LaunchDaemons/com.<instancia>.whisper.plist`.

## Otros límites

- whisper-server atiende **una transcripción a la vez**; los fragmentos de varios radiólogos se turnan. A ~25×
  tiempo real (un fragmento de 30 s ≈ 1.5 s), alcanza para varios a la vez.
- Mantiene ~1.9 GB de memoria unificada ocupados mientras corre.
- Errores típicos de cualquier ASR: homófonos («vaso» por «bazo»), epónimos raros y siglas. El prompt de
  vocabulario ayuda («Fleischner» sale bien). «Su presión grasa» se corrige a «supresión grasa»; los
  homófonos reales no se tocan. El radiólogo siempre revisa antes de aplicar.
- Una palabra de sección dicha entre dos pausas se toma como comando.

## Más adelante

- **LLM local para estructurar:** `DictationVoiceCommands::structure()` devuelve el mismo arreglo que el flujo
  con Opus. Se puede sustituir por un modelo local (Homebrew ya instaló `llama.cpp`, dependencia de
  whisper-cpp, con `llama-server`) escuchando en `127.0.0.1`, sin cambiar el front.
- **CIE sin nube:** buscar los términos de la impresión en `medical_catalogs` (ya local), como hace
  `RadiologyDictationService::matchDiagnoses()`.

## Instalación del servicio en un servidor macOS

1. `brew install whisper-cpp ffmpeg` (como el usuario administrador).
2. Usuario `_whisper` (UID/GID 310, `UserShell /usr/bin/false`, `NFSHomeDirectory /var/empty`, `IsHidden 1`).
3. `/opt/<instancia>/whisper/{models,public}` en `root:wheel 755`; `tmp` en `_whisper 700` (directorio de
   trabajo); `sudo chmod +a "user:_whisper allow search" /opt/<instancia>`.
4. Bajar los modelos **solo** de los repositorios oficiales y verificar el SHA256 contra `SHA256SUMS.txt`:
   - `https://huggingface.co/ggerganov/whisper.cpp/resolve/main/ggml-large-v3-turbo.bin`
   - `https://huggingface.co/ggml-org/whisper-vad/resolve/main/ggml-silero-v6.2.0.bin`
5. Instalar un plist propio (con el mismo esquema que los de `docs/launchd/`) en `/Library/LaunchDaemons` (`root:wheel 644`) y hacer
   `launchctl bootstrap system …`.
