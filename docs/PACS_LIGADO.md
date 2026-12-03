# Ligado de estudios con el PACS (`rad:pacs-ligar`)

Liga cada estudio de Orthanc (el PACS del servidor, `127.0.0.1:8042`) con los estudios de la app, para
que «Ver imágenes» funcione sin capturar el StudyInstanceUID a mano. Lo dudoso no se liga: va a la
**bandeja de ligado** (`/imagenes/revision`, menú «Ligado PACS»), donde el personal decide.

- Código: `app/Domain/Pacs/` (`StudyMatcher`, `PacsLinker`, `OrthancClient`, `NameMatcher`,
  `DicomModalities`) y `app/Console/Commands/PacsLigar.php`.
- Tablas: `pacs_studies` (una fila por estudio de Orthanc con la foto de sus etiquetas DICOM y el estado)
  y `pacs_study_links` (muchos a muchos). `studies.pacs_study_uid` queda como UID principal.
- Pruebas: `tests/Feature/PacsLinkingTest.php`, `PacsReviewTest.php`, `PacsViewerTest.php` y
  `tests/Unit/PacsNameMatcherTest.php`, con Orthanc simulado (`tests/Feature/Concerns/FakesOrthanc.php`).
- Orthanc **nunca** se escribe: el usuario `app` es de solo lectura y el cliente solo hace GET.

## 1. Cómo empareja

Del lado DICOM solo hay lo que tecleó la modalidad: no hay lista de trabajo y el AccessionNumber viene
vacío. El puente es el **PatientID**, que debe ser el número de expediente de la app.

| Paso | Regla | Resultado |
|---|---|---|
| 1 | PatientID = número de expediente (siguiendo unificaciones) **y** el nombre coincide, o la fecha de nacimiento más alguna palabra del nombre. Estudio de la app ese día | Ligado, `patient_id` |
| 1b | Paciente confirmado, pero su estudio es de otra fecha (±3 días) | Revisión con esos estudios |
| 1c | Paciente confirmado, sin estudios cerca | Sin coincidencia (con el paciente sugerido) |
| 2 | Nombre normalizado + fecha de nacimiento (el ID tiene error de dedo, viene vacío o es una fecha-hora de la modalidad). Un solo expediente con estudio ese día | Ligado, `name_dob` |
| 2b | Varios expedientes con ese nombre y fecha de nacimiento | Revisión |
| 3 | Nombre + fecha del estudio. **Candado:** fuera el homónimo con fecha de nacimiento conocida y distinta | **Siempre revisión** (`name_date`) |
| — | El PatientID es de un expediente con **otro nombre** | Revisión con los estudios de ese expediente y los de quien se llama igual |
| — | Nada de lo anterior | Sin coincidencia |

- **Nombre:** sin acentos, sin `^`, sin importar el orden, sin partículas (DE, LA, DEL…), reparando el
  UTF-8 mal leído («PEÃ‘A») y tolerando un error de dedo en palabras de 5 letras o más. Coinciden con al
  menos 2 palabras en común; si una versión es corta, todas sus palabras.
- **Fecha de nacimiento 1900-01-01** = sin dato (convención común para quien no la tiene).
- **Dentro del día del paciente:** se descartan los cancelados si hay otro; se filtra por modalidad
  (DICOM CT → TC, MR → RM, CR/DX → RX, US, MG; los reportes SR/PR/PDF no cuentan); con varios servicios, se
  queda con los que la descripción del estudio o de las series menciona (rodilla, lumbar, tórax…, con
  sinónimos en inglés de los protocolos). Si las series cubren varios servicios, **se liga a todos**: es
  una sola sesión DICOM.
- **Un estudio de la app puede tener varios StudyInstanceUID** (la modalidad partió la sesión). El visor
  abre todos; el enlace del paciente los cubre todos y nada más.

## 2. Estados y lo que ve cada quien

| Estado (`pacs_studies.state`) | Visor del personal | Visor del paciente | Bandeja |
|---|---|---|---|
| `linked` (automático o confirmado) | Sí | Sí, solo su estudio | Pestaña «Ligados», para corregir |
| `review` | No | No | «Por revisar», con candidatos |
| `unmatched` | No | No | «Sin coincidencia»: reasignar a un folio o descartar |
| `ignored` | No | No | «Descartados» |

Lo que decide una persona (`reviewed_at`) manda. El comando sigue actualizando la foto DICOM, pero no
vuelve a emparejar ni toca esas ligas hasta que alguien pulse «Volver a automático».

**Bitácora (`audit_log`):** `PACS_LINK_CONFIRMED`, `PACS_LINK_REASSIGNED`, `PACS_LINK_DISCARDED`,
`PACS_LINK_REOPENED` (con los folios antes y después), `PACS_REVIEW_VIEW`, `PACS_EXPEDIENTE_VIEW` y
`STAFF_IMAGES_VIEW` (cada apertura del visor del personal). Lo automático se rastrea en `pacs_studies`
(`matched_by`, `match_note`, `synced_at`).

**Permisos:**
- `ver-imagenes`: visor y expediente radiológico. Todo el personal, salvo la dependencia y el médico
  referente. Antes, cualquier sesión del personal podía listar todo el PACS por el proxy.
- `revisar-pacs`: bandeja. Lo tienen admin, administrativo, recepción, técnico, médico radiólogo y
  radiólogo maestro.

## 3. Cómo corre

```sh
php artisan rad:pacs-ligar            # cambios nuevos de Orthanc + reintento de pendientes (14 días)
php artisan rad:pacs-ligar --todo     # recorre todo el PACS (primera carga o tras cambiar reglas)
php artisan rad:pacs-ligar --max=50000 --dias=30
```

- **Cursor:** `settings.pacs_changes_seq`, el último `Seq` del registro de cambios de Orthanc ya leído. Se
  procesan los `StableStudy`: el estudio terminó de llegar o cambió.
- **Si Orthanc se reindexa** (por ejemplo, el paso de SQLite a PostgreSQL), el registro de cambios vuelve
  a empezar. El comando lo detecta y relee desde cero. Hay dos señales: el cursor es mayor que el último
  cambio, o cambió la huella del índice (`settings.pacs_changes_origin`, ID y fecha del primer cambio).
  La huella cubre el caso de un índice nuevo que ya rebasó el cursor viejo. Los IDs de Orthanc son
  hashes de los UID, así que no se duplica nada.
- **Reintento:** cada corrida vuelve a emparejar, desde la foto guardada y sin ir a Orthanc, lo que quedó
  por revisar o sin coincidencia en los últimos 14 días. Así se liga el estudio que recepción registró
  después de que llegaron las imágenes.
- **Salida:** solo conteos (`linked_patient_id=…`, `review=…`, `cursor=…`), sin datos de pacientes.

### En el servidor (lo aplica quien despliega)

1. `php artisan migrate --force` (crea las dos tablas y el índice de `patients.birth_date`).
2. Primera carga: `php artisan rad:pacs-ligar --todo` como `_www`. Es idempotente: se puede cortar
   y repetir.
3. **Cada 5 minutos.** El servidor no tiene un `schedule:run` permanente. LaunchDaemon propuesto,
   `/Library/LaunchDaemons/com.<instancia>.pacs-ligar.plist`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>com.<instancia>.pacs-ligar</string>
  <key>UserName</key><string>_www</string>
  <key>GroupName</key><string>_www</string>
  <key>ProgramArguments</key>
  <array>
    <string>/opt/homebrew/bin/php</string>
    <string>/opt/<instancia>/app/artisan</string>
    <string>rad:pacs-ligar</string>
  </array>
  <key>WorkingDirectory</key><string>/opt/<instancia>/app</string>
  <key>StartInterval</key><integer>300</integer>
  <key>RunAtLoad</key><true/>
  <key>StandardOutPath</key><string>/opt/<instancia>/shared/storage/logs/pacs-ligar.log</string>
  <key>StandardErrorPath</key><string>/opt/<instancia>/shared/storage/logs/pacs-ligar.log</string>
</dict>
</plist>
```

   - El vigía `com.exclie.guardia` lo deja vivir: su `KEEP_RE` permite el prefijo `com.<instancia>.` y el
     PHP de Homebrew está permitido desde el 2026-10-23.
   - `launchd` no lanza una corrida si la anterior sigue viva.
   - Ajustar la ruta del log a donde viva `storage` en el release.
4. Revisar la bandeja «Ligado PACS» y el log tras la primera hora.

## 4. Límites conocidos

- **Estudios DICOM sin estudio en la app:** si el PACS tiene estudios que todavía no existen en la app
  (por ejemplo, de antes de empezar a usarla), quedan «sin coincidencia» hasta que existan. El reintento solo
  mira 14 días atrás; para liberar los viejos, correr `--todo`.
- **Sin la worklist DICOM encendida**, el PatientID depende de lo que teclee el técnico. Con ella
  (`docs/DICOM_MWL_MPPS.md`, `wlmscpfs` de DCMTK) la modalidad toma de la app el número de expediente como
  PatientID y el folio en el AccessionNumber.
- **Unificar expedientes** no reescribe el DICOM (Orthanc es de solo lectura para la app). Las ligas
  siguen al estudio, y el PatientID viejo resuelve al expediente vigente. La worklist pendiente sí se
  reescribe, y la corrección en Orthanc queda en `pacs_relocations` (`docs/DICOM_MWL_MPPS.md`, sección 4).
