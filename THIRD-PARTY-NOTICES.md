# Avisos de terceros

ExclieRAD se distribuye bajo la licencia AGPL-3.0 (archivo `LICENSE`). Este repositorio también trae, versionado,
código y datos que no son del proyecto. Cada uno conserva su propia licencia, que se resume aquí. Lo que se baja con
`composer install` y `npm ci` no está versionado: su lista completa, con la licencia que declara cada paquete, está en
`sbom/exclierad.cdx.json` (CycloneDX).

## 1. Visor OHIF compilado (`public/ohif/`)

- **Qué es:** OHIF Viewer 3.9.2 (commit `e5286d9f`), compilado. Lo sirve la aplicación en `/ohif`.
- **Licencia:** MIT, Copyright (c) 2018 Open Health Imaging Foundation. Texto completo en `public/ohif/LICENSE`.
- **Fuente:** <https://github.com/OHIF/Viewers/tree/v3.9.2>.
- **Bibliotecas empaquetadas dentro del visor:** sus avisos van en los archivos `public/ohif/*.LICENSE.txt` y
  `public/ohif/dicom-microscopy-viewer/*.LICENSE.txt`, generados por el compilador junto a cada paquete. Incluyen
  licencias MIT, Apache-2.0, ISC, BSD y MPL-2.0 (esta última con opción Apache-2.0). Tres bibliotecas de Robert Eisele
  se ofrecen con doble licencia MIT o GPL-2.0; aquí se usan bajo MIT.
- **Archivos sueltos del mismo compilado:** `es6-shim.min.js` (MIT), `oidc-client.min.js` (Apache-2.0), `polyfill.min.js`,
  `sw.js`, `init-service-worker.js`, `google.js`, `assets/` e íconos: vienen con la distribución de OHIF. `google.js` es
  la configuración de ejemplo de OHIF para Google Cloud y trae el identificador público de cliente OAuth de la demo de
  OHIF; esta aplicación no lo usa.
- **No es de terceros:** `public/ohif/exclie/` (capa propia del visor) y `public/ohif/app-config.js` (configuración de
  esta aplicación) son parte de ExclieRAD y van bajo AGPL-3.0.

### Códecs WebAssembly del visor

Nueve archivos `.wasm` (cinco distintos; los del visor de microscopía son copias). El paquete que los envuelve declara
la licencia de la segunda columna en npm; la biblioteca de C o C++ que llevan dentro tiene la suya.

| Archivo | Biblioteca | Paquete npm (licencia declarada) | Biblioteca de origen |
|---|---|---|---|
| `5004fdc02f329ce53b69.wasm` | CharLS (JPEG-LS) | `@cornerstonejs/codec-charls` (MIT) | CharLS, BSD-3-Clause |
| `c22b37c3488e1d6c3aa4.wasm` | libjpeg-turbo | `@cornerstonejs/codec-libjpeg-turbo-8bit` (ISC) | libjpeg-turbo, licencias IJG, BSD-3-Clause y zlib |
| `031089e563a18ada8441.wasm`, `dicom-microscopy-viewer/65916ef3def695744bda.wasm` | OpenJPEG (JPEG 2000) | `@cornerstonejs/codec-openjpeg` (MIT) | OpenJPEG, BSD-2-Clause |
| `20fc4c659b85ccd2a9c0.wasm` | OpenJPH (HTJ2K) | `@cornerstonejs/codec-openjph` (MIT) | OpenJPH, BSD-2-Clause |
| `17dd54813d5acc10bf8f.wasm` | PolySeg (con VTK) | `@icr/polyseg-wasm` (MIT) | VTK, BSD-3-Clause |
| `dicom-microscopy-viewer/b6b803111e2d06a825bd.wasm` | dicomicc (con Little CMS) | `dicomicc` (MIT) | Little CMS, MIT |

La versión exacta de cada códec empaquetado no se pudo leer del binario. Las licencias de la última columna son las
que publica cada proyecto; si se necesita el texto exacto de la versión empaquetada, se toma del paquete npm de la
versión que usa OHIF 3.9.2.

### Visor de microscopía

`public/ohif/dicom-microscopy-viewer/`: paquete `dicom-microscopy-viewer` (MIT), con sus avisos en
`dicomMicroscopyViewer.min.js.LICENSE.txt`.

## 2. Fuentes DejaVu (`resources/fonts/`)

`DejaVuSans.ttf` y `DejaVuSans-Bold.ttf`, copiadas de `dompdf/dompdf` para el rótulo de la ilustración para paciente.
Licencia de Bitstream Vera con cambios de DejaVu en el dominio público y glifos de Arev: texto completo en
`resources/fonts/LICENSE-DejaVu.txt` (tomado de <https://github.com/dejavu-fonts/dejavu-fonts>).

## 3. Datos de catálogos

| Archivo | Qué es | Titular y condiciones |
|---|---|---|
| `app/Domain/Billing/SatCatalog.php` | Catálogos del CFDI 4.0 (régimen fiscal, uso, forma y método de pago) | Datos públicos del Servicio de Administración Tributaria (México) |
| `app/Domain/Compliance/Sinba/` | Catálogos y diccionario de la guía GIIS-B002 | Datos públicos de la Dirección General de Información en Salud (México) |

### CIE-11: no viene en el repositorio

La Clasificación Internacional de Enfermedades, 11.ª revisión (CIE-11), es de la Organización Mundial de la Salud
(OMS), con licencia Creative Commons Reconocimiento-SinObraDerivada 3.0 IGO (CC BY-ND 3.0 IGO,
<https://creativecommons.org/licenses/by-nd/3.0/igo/>), y no se redistribuye aquí. Cada instalación la descarga de la
OMS (<https://icd.who.int>, archivo «SimpleTabulation-ICD-11-MMS-es») bajo esa licencia y la deja en
`database/data/cie11.csv` o la carga con `php artisan catalogos:cargar-cie CIE11 archivo.csv` (README, «Catálogos de
diagnósticos»). La OMS no respalda este programa.

### CIE-10: no viene en el repositorio

El catálogo CIE-10 no se redistribuye aquí. Cada instalación obtiene el suyo de la fuente oficial de su autoridad
sanitaria o de la OMS/OPS, según su licencia, y lo carga con
`php artisan catalogos:cargar-cie CIE10 archivo.csv` (CSV de dos columnas: código y descripción). Sin él, la
instalación funciona y el buscador de diagnósticos ofrece la CIE-11, si la instalación la cargó, y los diagnósticos
personales de cada médico.

### Códigos ACR

El catálogo de códigos ACR no viene en el repositorio: su licencia no lo permite. Lo carga cada instalación con
`php artisan informes:cargar-codigos ACR archivo.csv`.

## 4. Dependencias que se instalan aparte

Se bajan con Composer y npm y no están versionadas. Algunas tienen licencias que piden algo al redistribuir:

- LGPL: `dompdf/dompdf`, `dompdf/php-font-lib`, `dompdf/php-svg-lib`, `phpoffice/phpword` y los binarios de
  `@img/sharp-libvips-*` (los que traiga la plataforma).
- MPL-2.0: `lightningcss` (lo usa el compilador del frontend).
- OFL-1.1: las fuentes Geist que empaqueta el frontend.
- Varias de `nette/*` con licencia a elegir entre BSD-3-Clause, GPL-2.0 y GPL-3.0.

La licencia de cada paquete es la que declara su archivo de bloqueo (`composer.lock`, `package-lock.json`).

## 5. Herramientas que dependen de software externo

- `tools/dicom/mppsscu.cc` es código propio que se compila contra DCMTK (BSD-3-Clause). DCMTK no viene en el
  repositorio: se instala aparte (por ejemplo, `brew install dcmtk`).
- El dictado local (`docs/DICTADO_LOCAL.md`) usa whisper.cpp y ffmpeg instalados aparte; sus modelos se bajan de sus
  repositorios oficiales.
