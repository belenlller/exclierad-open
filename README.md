# ExclieRAD

ExclieRAD es un RIS-PACS para centros de imagen: agenda, lista de trabajo, cobro y caja, interpretación con
versiones, visor DICOM (OHIF sobre Orthanc), portal de resultados para pacientes, médico referente, reportes y
facturación electrónica (CFDI 4.0). Está hecho con Laravel, Vue e Inertia, y la interfaz está en español de México.

> **Aviso clínico.** ExclieRAD es una herramienta de apoyo. No sustituye el juicio clínico del médico ni de ningún
> profesional de la salud. Las funciones de inteligencia artificial producen borradores y sugerencias que una persona
> calificada revisa, corrige y firma; ninguna firma, aprueba ni entrega un resultado por sí sola. Quien instale el
> sistema responde de su validación, de su configuración y del cumplimiento de la normativa que le aplique.

## Qué trae

- **RIS:** pacientes con unificación de expedientes, agenda por unidad y equipo, lista de trabajo, estados del
  estudio, cobro con IVA calculado en el servidor, caja y corte, convenios, puntos, honorarios como datos y reportes.
- **Interpretación:** versiones inmutables (una aprobada no se edita, se crea otra), plantillas, códigos CIE-11 y
  CIE-10 (los catálogos los carga cada instalación), firma por niveles y doble lectura, impresos en PDF con QR.
- **Imagen:** liga de estudios con Orthanc, visor OHIF integrado con capa propia, discos DICOM, objetos no DICOM,
  worklist (MWL) y MPPS con DCMTK, colaboración en tiempo real sobre un estudio (opcional).
- **Integración:** HL7 v2 (entrada y salida), nodo FHIR R4 (apagado por omisión), directorio LDAP o Active Directory.
- **Pacientes y referentes:** portal de resultados con enlace opaco de un solo uso y segundo factor; acceso del médico
  referente solo a lo que envió.
- **Marca por configuración:** nombre, logotipos, colores, membrete y avisos salen de variables `BRAND_*`.
- **Apoyo con IA (opcional):** captura de datos desde una identificación, dictado de interpretaciones (en la nube o
  100 % local con whisper.cpp), borrador de apoyo radiológico, asistente que resume antecedentes e ilustración para
  paciente en mastografía. Son ayudas, no diagnóstico: ver «Funciones de inteligencia artificial de apoyo clínico».

## Requisitos

- macOS o Linux. Las pruebas de este repositorio se corren en macOS con herramientas nativas (Homebrew).
- PHP 8.4 o posterior (se desarrolla con 8.5) con las extensiones `ctype`, `curl`, `dom`, `fileinfo`, `gd`, `iconv`,
  `mbstring`, `openssl`, `pdo_sqlite`, `xml` y `zip`; `pdo_mysql` para MySQL y `ldap` solo si se usa directorio.
- Composer 2.
- Node.js 20.19 o 22.12 en adelante, y npm.
- SQLite para desarrollo; MySQL 8 o MariaDB para un servidor.
- Opcionales: Orthanc 1.13 con el plugin DICOMweb (imágenes), DCMTK (worklist, MPPS y discos), ffmpeg y whisper.cpp
  (dictado local), Meilisearch (búsqueda).

## Levantarlo en local con datos de demostración

Todo lo que siembra la demostración es ficticio: pacientes, médicos, sucursales, convenios y precios. La siembra
no trae catálogos de diagnósticos: avisa que la CIE-11 y la CIE-10 no vienen incluidas y de dónde obtenerlas (ver
«Catálogos de diagnósticos»).

```bash
git clone https://github.com/belenlller/exclierad-open.git
cd exclierad-open
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed      # esquema y base de demostración completa
npm ci
npm run build                   # o `npm run dev` mientras se programa
php artisan serve               # http://127.0.0.1:8000
```

En la pantalla de inicio aparecen los accesos rápidos de demostración, uno por perfil (administración, recepción,
técnico, radiólogo, capturista, docencia). También se puede entrar con las cuentas `*@exclierad.test` que crea
`database/seeders/DemoUsersSeeder.php`; su contraseña es la de `DEMO_USERS_PASSWORD` o, si no está, la de
demostración que define ese seeder.

Cuando una base vaya a tener datos reales, se declara **en vivo** en Configuración: las cuentas de demostración
quedan bloqueadas, los accesos rápidos desaparecen y los seeders de demostración dejan de correr. No hay botón para
regresar; se hace por consola con `php artisan exclierad:volver-a-demo` y solo en bases sin datos reales.

### Pruebas

```bash
npm run build                                                      # primero: algunas pruebas leen el manifiesto de Vite
php -d opcache.enable_cli=0 -d memory_limit=1G vendor/bin/phpunit --no-progress
node --test tests/js/                                              # pruebas del frontend
```

Se apaga opcache en la línea de comandos porque el JIT de algunas instalaciones de PHP provoca fallas falsas, y la
suite completa necesita más de los 128 MB de memoria por omisión.

## Configurar la marca

Ningún nombre de producto ni de clínica se escribe a mano en el código: todo sale de `config/brand.php` (helper
`brand()`), que lee variables del `.env`. Las principales:

| Variable | Qué cambia |
|---|---|
| `BRAND_PRODUCT`, `BRAND_TAGLINE`, `BRAND_VENDOR` | Nombre del producto, lema y proveedor (vacío oculta al proveedor) |
| `BRAND_CLINIC_NAME`, `BRAND_CLINIC_SHORT` | Nombre del centro de imagen |
| `BRAND_LOGO`, `BRAND_LOGO_DARK`, `BRAND_LOGO_EMAIL`, `BRAND_LOGO_MARK`, `BRAND_FAVICON` | Logotipos (rutas relativas a `public/`) |
| `BRAND_COLOR_PRIMARY`, `BRAND_COLOR_NAV`, `BRAND_COLOR_ACCENT` | Colores en hexadecimal |
| `BRAND_LEGAL_NAME`, `BRAND_TAX_ID`, `BRAND_ADDRESS`, `BRAND_CONTACT_PHONE`, `BRAND_CONTACT_EMAIL` | Membrete y datos fiscales de los impresos |
| `BRAND_LICENCIA_SANITARIA`, `BRAND_RESPONSABLE_SANITARIO*` | Datos sanitarios al pie de los impresos |
| `BRAND_LEGAL_FOOTER` | Leyenda al pie de los impresos clínicos |
| `BRAND_PRIVACY_NOTICE`, `BRAND_PRIVACY_URL`, `BRAND_PRIVACY_SHORT_URL` | Aviso de privacidad |
| `BRAND_PACKAGE_DIR` | Carpeta de un paquete de marca fuera del repositorio (sedes iniciales, membretes) |

La lista completa, con su valor por omisión, está en `config/brand.php` y en `.env.example`. Los logotipos y datos de
cada centro no se versionan: `.gitignore` deja fuera `config/brands/*`, `public/brands/*` y `database/demos/*.sqlite`.

El pie legal y el aviso de privacidad por omisión no afirman cumplimiento de ninguna norma ni ley: dicen solo
«Documento clínico generado electrónicamente.» y «Sus datos personales y de salud son confidenciales.». Cada centro
escribe los suyos en `BRAND_LEGAL_FOOTER` y `BRAND_PRIVACY_NOTICE`, y responde de lo que afirme en ellos.

## Plantillas de reporte normal

`database/data/report_templates.json` trae 19 plantillas de «reporte normal» para radiografía, ultrasonido,
tomografía, resonancia magnética, mastografía y densitometría, escritas para este repositorio. **Son ejemplos que
cada instalación debe validar con su médico radiólogo** antes de usarlas, y adaptar a sus equipos y protocolos. Las
siembra `database/seeders/ReportTemplatesSeeder.php` con el nombre «Normal» seguido de la región.

## Catálogos de diagnósticos

- **CIE-11:** no viene en el repositorio. Es de la Organización Mundial de la Salud, con licencia CC BY-ND 3.0 IGO
  (ver `THIRD-PARTY-NOTICES.md`), y no se redistribuye aquí. Cada instalación la descarga de la OMS
  (<https://icd.who.int>, archivo «SimpleTabulation-ICD-11-MMS-es»), la convierte a un CSV de dos columnas (código y
  título) y la deja en `database/data/cie11.csv`, que `migrate --seed` carga y git ignora, o la carga con
  `php artisan catalogos:cargar-cie CIE11 /ruta/a/cie11.csv`. El archivo de la OMS es texto separado por tabuladores,
  con encabezados; esta conversión toma las columnas `Code` y `Title`, quita los guiones que marcan el nivel en el
  título y deja fuera las agrupaciones sin código:

  ```bash
  python3 - SimpleTabulation-ICD-11-MMS-es.txt database/data/cie11.csv <<'EOF'
  import csv, re, sys
  with open(sys.argv[1], encoding='utf-8-sig', newline='') as src, \
       open(sys.argv[2], 'w', encoding='utf-8', newline='') as dst:
      out = csv.writer(dst)
      out.writerow(['codigo', 'descripcion'])
      for row in csv.DictReader(src, delimiter='\t'):
          if row['Code']:
              out.writerow([row['Code'], re.sub(r'^(- )+', '', row['Title']).strip()])
  EOF
  ```

  Los códigos sin título en español quedan fuera, porque el cargador omite los renglones sin descripción (en la
  edición del 17 de enero de 2026 son los de los capítulos 26, medicina tradicional, y X, códigos de extensión).
- **CIE-10:** no viene en el repositorio. Cada instalación obtiene su copia de la fuente oficial de su autoridad
  sanitaria o de la OMS/OPS, según su licencia, la deja en un CSV de dos columnas (código y descripción, UTF-8, con
  encabezado opcional) y la carga con:

  ```bash
  php artisan catalogos:cargar-cie CIE10 /ruta/a/cie10.csv               # agrega lo nuevo y actualiza descripciones
  php artisan catalogos:cargar-cie CIE10 /ruta/a/cie10.csv --reemplazar  # borra antes los códigos CIE-10 oficiales
  ```

  El comando no toca los diagnósticos personales de los médicos y no cambia nada si el archivo no trae renglones
  válidos. Sin catálogos oficiales, el sistema funciona con los diagnósticos personales de cada médico.

## Funciones de inteligencia artificial de apoyo clínico

ExclieRAD trae siete funciones de inteligencia artificial. Son ayudas para el profesional de la salud:

1. **Captura de datos desde una identificación:** lee la foto de una identificación y propone los datos del paciente.
   Recepción los revisa y confirma; la función no crea al paciente.
2. **Dictado del reporte en la nube:** transcribe el audio que dicta el médico.
3. **Estructura del dictado:** ordena lo dictado en técnica, hallazgos, impresión y códigos CIE, y descarta lo que el
   médico no dijo.
4. **Dictado local:** transcribe con whisper.cpp en el mismo servidor; la voz no sale del equipo y no usa créditos.
5. **Apoyo de interpretación por imagen:** propone un borrador de interpretación a partir de las imágenes del estudio.
6. **Residente, asistente clínico:** resume y compara el historial del paciente del estudio abierto. No diagnostica ni
   firma.
7. **Ilustración para paciente en mastografía:** genera una imagen explicativa sobre un recorte, con consentimiento
   firmado y un rótulo impreso en la imagen. No cambia el estudio, el informe ni el PACS.

El código declara además un «reporte narrado» que no está implementado.

**Son apoyo, no diagnóstico.** No sustituyen el juicio del médico. Todo texto o imagen que generan es un borrador que
un profesional de la salud revisa, corrige y firma antes de usarlo. Ninguna función guarda, aprueba, firma ni entrega
un resultado por sí sola.

**No es un dispositivo médico certificado.** ExclieRAD no es un dispositivo médico certificado ni cuenta con registro
sanitario en ningún país, y no se afirma que cumpla ninguna norma.

**Quien lo instala responde.** Quien instala y opera el sistema es responsable de su uso, de validarlo antes de
usarlo con pacientes y de cumplir la regulación de su país. Eso incluye la protección de datos personales: las
funciones en la nube envían datos del paciente (la foto de la identificación, el audio del dictado, las imágenes del
estudio o el historial) a un proveedor de IA externo, y quien instala necesita la base legal, los contratos con el
proveedor y los avisos de privacidad que eso exija.

**Cómo se configuran y cómo se apagan.** Cada instalación usa sus propias llaves, que van solo en su `.env` y se leen
en `config/services.php`. Esto es lo que el código permite hoy:

| Función | Proveedor y variables | Cómo se apaga |
|---|---|---|
| Captura desde identificación | Gemini: `GEMINI_API_KEY` | No tiene interruptor propio. Sin llave o sin saldo, falla al usarse y el botón sigue a la vista |
| Dictado en la nube | Gemini: `GEMINI_API_KEY`; `DICTATION_PROVIDER=cloud` (valor por omisión) | `DICTATION_PROVIDER=local` lo cambia por el dictado local; no hay un valor que apague el dictado |
| Estructura del dictado | `DICTATION_STRUCTURE_PROVIDER=opus` (Claude, por Vertex AI con `GOOGLE_VERTEX_CREDENTIALS` y `ANTHROPIC_VERTEX_PROJECT`, o por la API directa con `ANTHROPIC_USE_VERTEX=false` y `ANTHROPIC_API_KEY`) o `gemini` | Va con el dictado en la nube; con `DICTATION_PROVIDER=local` la hace el servidor sin enviar nada fuera |
| Dictado local | `DICTATION_PROVIDER=local`, `DICTATION_LOCAL_URL`, `DICTATION_FFMPEG` (ver `docs/DICTADO_LOCAL.md`) | `DICTATION_PROVIDER=cloud` |
| Apoyo por imagen | MedGemma en Vertex AI: `MEDGEMMA_PROJECT_ID`, `MEDGEMMA_LOCATION`, `MEDGEMMA_ENDPOINT_ID`, `MEDGEMMA_DEDICATED_DNS` y `GOOGLE_VERTEX_CREDENTIALS` | No tiene interruptor propio. Sin esas variables, falla al usarse |
| Residente | Gemini: `GEMINI_API_KEY` | En Configuración, interruptor «Residente IA» (apagado por omisión); apagado, la pestaña no aparece y su ruta responde 404. Encendido, sin llave o sin saldo, falla al usarse |
| Ilustración para paciente | Gemini: `GEMINI_API_KEY`, `ILLUSTRATION_IMAGE_MODEL` | En Configuración, interruptor «Ilustración para paciente» (encendido por omisión); apagado, sus rutas responden 404. Con la base declarada en vivo no se usa con pacientes reales salvo `ILLUSTRATION_ALLOW_LIVE_PATIENTS=true` |

- **Monedero de créditos:** las funciones en la nube cobran de un monedero de créditos por instalación. Una
  instalación nueva lo crea con saldo cero, así que responden «saldo insuficiente» hasta que un administrador cargue
  créditos; la base de demostración siembra saldo. El dictado local no cobra.
- **Permisos:** el dictado y el apoyo por imagen los usan administración, médicos, técnicos y docentes; el residente,
  quien consulta interpretaciones y tiene la pestaña «Residente (IA)» en una unidad con interpretación, sobre un
  estudio que puede ver; a su contexto solo entran los estudios previos del paciente que esa misma persona puede ver
  y, de cada uno, una interpretación que puede ver (los borradores, solo para quien escribe interpretaciones); la
  captura desde identificación, quien puede dar de alta pacientes en Pacientes o en la Lista de trabajo; la
  ilustración, administración, médicos y radiólogo maestro. Si el proveedor falla, la pantalla recibe un mensaje
  genérico y el detalle queda en el registro del servidor.
- **Proveedor propio:** `GEMINI_BASE_URL` y `ANTHROPIC_BASE_URL` apuntan a otra dirección compatible con esas API, y
  MedGemma acepta un endpoint dedicado (`MEDGEMMA_DEDICATED_DNS`). No hay un conector para otros proveedores.

El código está en `app/Domain/Ai/`, `app/Domain/Clinical/Services/MedGemmaService.php` y `app/Domain/Illustration/`.

## Documentación técnica

En `docs/`: declaración de conformidad DICOM, declaración de integración IHE, worklist y MPPS, HL7, LDAP, nodo FHIR,
ligado con el PACS, nginx del visor, portal de resultados, discos y objetos no DICOM, médico referente, colaboración,
dictado local, hemodiálisis y diseño de la facturación. En `docs/launchd/` hay plantillas de servicios para macOS.
Algunos comentarios del código citan notas de diseño internas que no se publican.

## Seguridad

Si encuentras una vulnerabilidad, no abras un reporte público: escribe en privado al titular del proyecto,
Gustavo Alberto Morales Fierro, por el reporte privado de vulnerabilidades del repositorio en GitHub (pestaña
«Security»), para coordinar la corrección. No uses datos reales de pacientes en reportes ni pruebas.

## Licencia

Copyright (C) 2026 Gustavo Alberto Morales Fierro.

Este programa es software libre: puedes redistribuirlo y modificarlo bajo los términos de la Licencia Pública General
Affero de GNU, versión 3, publicada por la Free Software Foundation. El texto completo está en `LICENSE`. Si ofreces
el sistema a usuarios a través de una red, la licencia te obliga a ofrecerles también el código fuente de tu versión.

Para usarlo en condiciones distintas a las de la AGPL-3.0 existe una licencia comercial aparte; pídela al titular.

El código de terceros que viene en el repositorio (visor OHIF compilado, códecs y fuentes) conserva su propia
licencia: ver `THIRD-PARTY-NOTICES.md`. La lista de dependencias está en `sbom/exclierad.cdx.json`.

---

## English summary

ExclieRAD is a RIS-PACS for diagnostic imaging centers, built with Laravel, Vue and Inertia. It covers scheduling,
worklist, billing and cash register, versioned reporting, an integrated OHIF viewer on top of Orthanc, a patient
results portal, referring physician access, HL7 v2, an optional FHIR R4 node, LDAP, and Mexican e-invoicing
(CFDI 4.0). The user interface is in Mexican Spanish.

**Clinical notice.** ExclieRAD is a support tool. It does not replace the clinical judgment of physicians or other
health professionals. AI features only produce drafts and suggestions that a qualified person reviews, edits and
signs.

**Clinical decision support AI.** ExclieRAD includes seven AI features that assist health professionals: data capture
from a photo of an ID, cloud dictation, structuring of the dictation, local dictation (whisper.cpp, nothing leaves
the server), image-based reading support (MedGemma), a clinical assistant ("Residente") that summarizes the patient's
history, and a patient illustration for mammography. They are support, not diagnosis: they do not replace the
physician's judgment, and every generated text or image must be reviewed and signed by a health professional before
it is used. ExclieRAD is not a certified medical device, has no health registration in any country, and no
compliance with any standard is claimed. Whoever installs it is responsible for its use, for validating it and for
complying with the regulations of their country, including data protection when patient data is sent to an external
AI provider. Each installation uses its own keys (`GEMINI_API_KEY`, `ANTHROPIC_*`, `MEDGEMMA_*`,
`GOOGLE_VERTEX_CREDENTIALS`); `DICTATION_PROVIDER=local` keeps dictation on the server; the patient illustration and
the assistant (off by default) have their own switch in Settings. The capture and image support features have no
switch of their own: without keys or credits they fail when used. Cloud features draw from a per-installation credit
wallet that starts at zero. See the Spanish section «Funciones de inteligencia artificial de apoyo clínico» for the
full table.

**Templates and diagnosis catalogs.** The 19 "normal report" templates are examples written for this repository; each
installation must validate them with its radiologist. Neither ICD-11 nor ICD-10 is included. Download ICD-11 from
WHO (<https://icd.who.int>, file «SimpleTabulation-ICD-11-MMS-es», CC BY-ND 3.0 IGO), convert it to a two-column CSV
(code, title) as shown in the Spanish section «Catálogos de diagnósticos», and place it in `database/data/cie11.csv`
or load it with `php artisan catalogos:cargar-cie CIE11 file.csv`. Load ICD-10 from your health authority or
WHO/PAHO, according to its license, with `php artisan catalogos:cargar-cie CIE10 file.csv`.

**Quick start:** `git clone https://github.com/belenlller/exclierad-open.git`, `composer install`,
`cp .env.example .env`, `php artisan key:generate`, `touch database/database.sqlite`, `php artisan migrate --seed`,
`npm ci`, `npm run build`, `php artisan serve`. All seeded data is fictitious. Branding is configured through the
`BRAND_*` variables in `config/brand.php`; the default legal footer and privacy notice make no compliance claim, and
each installation writes its own.

**License.** Copyright (C) 2026 Gustavo Alberto Morales Fierro. Licensed under the GNU Affero General Public License,
version 3 only (`LICENSE`). A separate commercial license is available from the copyright holder. Third-party
components keep their own licenses (`THIRD-PARTY-NOTICES.md`).
