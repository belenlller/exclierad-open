# Interfaz HL7 v2.x

Motor propio en `app/Domain/Hl7` (sin bibliotecas ni motores de integración de terceros): analizador y generador
de mensajes en codificación ER7, transporte MLLP de entrada y de salida, acuses (ACK) en modo original, cola de
salida con reintentos y bitácora de cada mensaje. Reutiliza el modelo que ya publica el nodo FHIR
(`docs/NODO_FHIR.md`): mismo paciente, mismo estudio, mismo informe aprobado.

Versiones aceptadas: 2.3 a 2.8 (los campos que se leen existen igual en todas). Se generan en 2.5.1 por omisión;
cada destino puede fijar otra versión en MSH-12.

## Encender

| Variable | Por omisión | Qué hace |
|---|---|---|
| `HL7_ENABLED` | `false` | Sin `true` el oyente no arranca y no se encola nada de salida |
| `HL7_LISTEN_HOST` / `HL7_LISTEN_PORT` | `127.0.0.1` / `2575` | Dónde escucha el oyente MLLP |
| `HL7_SENDING_APPLICATION` / `HL7_SENDING_FACILITY` | `RIS` / `IMAGEN` | MSH-3 / MSH-4 de lo que mandamos y de los ACK |
| `HL7_ASSIGNING_AUTHORITY` | `RIS` | Autoridad (CX.4) de nuestro número de expediente en PID-3 |
| `HL7_VERSION` | `2.5.1` | Versión por omisión de la salida |
| `HL7_ACCEPT_UNKNOWN_ORIGINS` | `false` | `true` registra solo a un origen desconocido (nace sin IP permitidas y no recibe nada hasta que se le den); `false` lo rechaza (AR) |
| `HL7_MAX_CLIENTES` | `20` | Conexiones a la vez en el oyente; las de más se cierran al aceptarse |
| `HL7_MAX_MENSAJE_KB` | `2048` | Tamaño máximo de un mensaje; más grande se corta la conexión |
| `HL7_PLAZO_ESCRITURA` | `10` | Segundos para que el cliente lea su ACK; si no, se corta la conexión |
| `HL7_BITACORA_MAX_KB` | `256` | Lo que se guarda del texto de un mensaje de un origen autorizado |
| `HL7_BITACORA_DIAS` | `90` | Días que la bitácora conserva el texto de los mensajes (`hl7:depurar`) |

Procesos:

```
php artisan hl7:escuchar                 # oyente MLLP de larga vida (launchd: docs/launchd/com.INSTANCIA.hl7-escuchar.plist)
php artisan hl7:enviar                   # manda la cola una vez; el programador lo corre cada minuto
php artisan hl7:enviar --loop            # o como proceso de larga vida (docs/launchd/com.INSTANCIA.hl7-enviar.plist)
php artisan hl7:mandar mensaje.hl7 --host=… --port=…   # prueba de conexión: manda un archivo y muestra el ACK
php artisan hl7:depurar [--dias=90]      # vacía el texto de los mensajes viejos (diario; docs/launchd/com.INSTANCIA.hl7-depurar.plist)
```

Configuración en pantalla: **Integración HL7** (`/integraciones/hl7`, permiso `gestionar-dicom`):

- **Orígenes** (nos mandan ADT y órdenes): se identifican por MSH-3 (aplicación) y, si se fija, MSH-4
  (institución), **y por su IP**: la lista de IP permitidas (admite CIDR) es obligatoria, porque MSH-3 y MSH-4 los
  escribe quien manda; un origen sin IP no recibe nada. Unidad y dependencia donde caen sus órdenes; usuario de
  integración a cuyo nombre quedan las altas, órdenes, cancelaciones y unificaciones en `audit_log`; autoridad de
  sus expedientes cuando PID-3.4 llega vacío. Dos permisos, apagados por omisión:
  - **Puede unificar expedientes** (`allow_merge`): sin él, `ADT^A40` responde AR.
  - **Puede ubicar expedientes por nuestro folio** (`allow_internal_ids`): sin él, un PID-3 con nuestra autoridad
    (`HL7_ASSIGNING_AUTHORITY`) se ignora, y si era el único identificador el mensaje responde AR (204). Nuestros
    folios son consecutivos: con este permiso, quien hable por ese origen puede reescribir cualquier expediente.
- **Destinos** (les mandamos resultados y estados): servidor y puerto MLLP, MSH-5/MSH-6, eventos suscritos (ORU,
  ORM), intentos máximos y espera del ACK.
- **Equivalencias de servicios**: código de OBR-4 de cada origen (o de todos) → servicio del catálogo.
- **Bitácora**: cada mensaje de entrada y salida con su texto, su ACK, estado, intentos, error y el expediente o
  estudio que tocó. Botón «Reenviar» (salida: copia nueva con otro MSH-10) y «Procesar otra vez» (entrada con
  error, por ejemplo después de agregar una equivalencia).

## Transporte (MLLP)

Marco `<VT>` mensaje `<FS><CR>` (0x0B … 0x1C 0x0D). Segmentos separados por CR; al recibir también se aceptan LF y
CRLF. Varias conexiones a la vez (hasta `HL7_MAX_CLIENTES`), varios mensajes por conexión, mensajes partidos en
varios paquetes. Máximo `HL7_MAX_MENSAJE_KB` por mensaje; una conexión muda por 5 minutos se cierra, y una que no lee
su ACK en `HL7_PLAZO_ESCRITURA` segundos también. Al aceptar una conexión, si su IP no está en la lista de ningún
origen activo se cierra sin leer nada (salvo con `HL7_ACCEPT_UNKNOWN_ORIGINS=true`).

Sin TLS propio: en la red del hospital se publica detrás de una VPN o de un túnel TLS con certificado de cliente.

### Túnel TLS con certificado de cliente

Detrás de un túnel local todas las conexiones llegan al oyente desde una IP de loopback, así que la lista de IP por
sí sola ya no distingue a un origen de otro ni de cualquiera que alcance el túnel. Lo que autentica es el
certificado de cliente, y cada origen sale del túnel con su propia IP de loopback:

1. Una CA propia de la integración firma un certificado por origen (HIS, ECE). Nada de certificados públicos.
2. Un servicio de stunnel por origen, cada uno en su puerto público, exigiendo certificado firmado por esa CA y
   conectando al oyente desde una dirección de loopback distinta:

   ```
   [hl7-his]
   accept  = 0.0.0.0:2576
   connect = 127.0.0.1:2575
   cert    = /opt/INSTANCIA/tls/servidor.pem
   key     = /opt/INSTANCIA/tls/servidor.key
   CAfile  = /opt/INSTANCIA/tls/ca-integracion.pem
   verify  = 2            ; exige certificado de cliente firmado por la CA
   checkHost = his.hospital.local
   local   = 127.0.0.2    ; IP de origen hacia el oyente (alias de lo0)
   ```

   En macOS cada dirección extra de loopback se da de alta con `ifconfig lo0 alias 127.0.0.2` (y su LaunchDaemon
   para que sobreviva al reinicio).
3. En la pantalla, el origen «HIS» lleva como IP permitida solo `127.0.0.2`; el siguiente origen, `127.0.0.3`, y así.
   `HL7_LISTEN_HOST=127.0.0.1`: el oyente no se publica fuera de la máquina.

Sin `verify = 2` (o `requireCert`) el túnel solo cifra y cualquiera que llegue al puerto público entra como ese
origen. La configuración de stunnel no se ha ensayado en esta rama (stunnel no está instalado en el equipo de
desarrollo).

## Acuses

Modo original. Cada mensaje de entrada recibe un `ACK^<evento>^ACK`:

| MSA-1 | Cuándo |
|---|---|
| `AA` | Procesado. Un reenvío (mismo MSH-10 del mismo origen y mismo contenido salvo MSH-7) recibe el mismo ACK sin procesarse otra vez |
| `AE` | Error de aplicación: falta un dato, servicio sin equivalencia, expediente u orden inexistente. No se guarda nada (la transacción se revierte) |
| `AR` | Rechazo: no es HL7, origen no configurado, IP no permitida, tipo o evento no soportado, A40 o folio interno sin permiso, MSH-10 ya usado con otro contenido (`205`: el cambio se manda con un MSH-10 nuevo) |

Con `AE`/`AR` va `ERR`: ERR-2 ubicación (segmento^1^campo), ERR-3 código de la tabla HL7 0357 (`100` segmento,
`101` campo requerido, `103` valor de tabla, `200` tipo no soportado, `201` evento no soportado, `204` llave
desconocida, `205` llave duplicada, `207` error interno), ERR-4 `E` y ERR-8 el texto. MSA-3 lleva el mismo texto
(80 caracteres) para versiones anteriores a 2.5.

## Mensajes de entrada

| Mensaje | Qué hace |
|---|---|
| `ADT^A01`, `A04`, `A05`, `A28` | Alta del paciente; si ya existe (por cualquiera de sus identificadores), se actualiza |
| `ADT^A08`, `A31` | Actualización de datos; si no existe, se da de alta |
| `ADT^A40` | Fusión: PID = expediente que sobrevive, MRG-1 = el que desaparece. Usa la unificación de expedientes (`PatientMergeService`): el absorbido queda como alias, sus estudios y documentos pasan al que sobrevive, nada se borra y se puede revertir en Pacientes. Repetir la fusión no hace nada. Si el sobreviviente no existe aquí, el expediente anterior recibe el identificador nuevo |
| `ORM^O01`, `OMI^O23` | Órdenes: cada par ORC/OBR es una solicitud que crea un estudio `AGENDADO` |

ORC-1 en órdenes: `NW` nueva (si ya existe con ese número de orden, se actualiza: no se duplica), `XO`/`RO` cambio
de fecha (solo mientras sigue agendado), médico o notas; `CA`/`OC`/`DC`/`CR`/`OD` cancelación (motivo de ORC-16; no
si ya se entregó); `SC`, `SN` y demás se acusan sin cambios.

### Campos que se leen

| Campo | Uso |
|---|---|
| MSH-1, MSH-2 | Delimitadores (se respetan los que traiga el mensaje) |
| MSH-3, MSH-4 | Identifican al origen |
| MSH-9 | Tipo y evento |
| MSH-10 | Identificador del mensaje (requerido; con la huella del contenido detecta reenvíos) |
| MSH-12 | Versión (se devuelve igual en el ACK) |
| PID-3 (repetible) | CX.1 número, CX.4 autoridad, CX.5 tipo. Nuestro número (autoridad `HL7_ASSIGNING_AUTHORITY`) ubica el expediente directo solo si el origen tiene «Puede ubicar expedientes por nuestro folio»; los de otros sistemas se guardan en `hl7_patient_identifiers`; la CURP se reconoce por autoridad `CURP`/`RENAPO`/OID `2.16.840.1.113883.4.629` o tipo `CURP` |
| PID-5 | XPN: .1.1 apellido paterno, .1.3 apellido materno (FN.3), .2 nombre, .3 segundos nombres |
| PID-7 | Fecha de nacimiento (requerida para dar de alta) |
| PID-8 | Sexo: F, M; O/A/N como «Otro» |
| PID-11 | .1 calle, .3 municipio, .4 estado, .5 código postal |
| PID-13 | Teléfono (.6 lada + .7 número, o .1); correo si .2 es `NET` o .3 es `Internet` (.4) |
| PID-16 | Estado civil (S, M, D, W, A, P/C) |
| MRG-1 | Identificador del expediente que desaparece (A40) |
| ORC-1 | Control de la orden |
| ORC-2 / OBR-2 | Número de orden del solicitante (requerido) |
| ORC-4 | Grupo de la orden |
| ORC-7.4, TQ1-7, OBR-36, OBR-27.4, OBR-6 | Fecha y hora pedida (la primera que traiga); sin ninguna, la hora de llegada |
| ORC-12 / OBR-16 | Médico que pide: por cédula (XCN.1) o por nombre en el catálogo de médicos |
| ORC-16 | Motivo de la cancelación |
| OBR-4 | Servicio: tabla de equivalencias (del origen, luego general) y, si no hay, nombre exacto del catálogo |
| OBR-13, OBR-31, NTE-3 | Datos clínicos, motivo del estudio y notas: van a las notas del estudio |

Reglas de datos: un dato que no viene no borra el que ya existe; una CURP ya capturada no se sobrescribe; un
identificador que otro sistema asignó a un expediente no se pasa a otro en silencio (AE 205). Cada alta, cambio,
orden, cancelación y unificación queda en `audit_log` a nombre del usuario de integración del origen. La orden
calcula precio y honorarios en el servidor con la lista de la dependencia (`StudyCostService`), como recepción.

## Mensajes de salida

| Mensaje | Cuándo | A quién |
|---|---|---|
| `ORU^R01` | Al quedar aprobado el informe de cada servicio del estudio (el mismo momento en que el estudio pasa a Aprobado). Una versión corregida y aprobada después sale otra vez con estado `C` | Destinos con el evento ORU |
| `ORM^O01` | Cuando cambia el estado de un estudio que llegó como orden HL7 (ORC-1 `SC`; `OC` al cancelar). Un cambio pedido por el propio origen (su cancelación) no se le devuelve | Destinos con el evento ORM |

### ORU^R01

```
MSH|^~\&|RIS|IMAGEN|ECE|HOSP|20261119070156||ORU^R01^ORU_R01|261119070156914DA9|P|2.5.1
PID|1||1^^^RIS^MR~EXP-9001^^^HIS^MR~<CURP>^^^RENAPO^CURP||PRUEBA&&FICTICIA^ANA LUCIA||19930620|F|||…
PV1|1|O
ORC|RE|PED-E2E-1^HIS|1^RIS||CM||||20261119070156
OBR|1|PED-E2E-1^HIS|1^RIS|RX-TX01^Tórax PA|||20261119070100|||||||||||||||20261119070156||RAD|F|||||||<cédula>&<radiólogo>
OBX|1|TX|18782-3^Hallazgos^LN|1|Campos pulmonares sin consolidación (ficticio).||||||F|||20261119070156||<cédula>^<radiólogo>
OBX|2|TX|19005-8^Impresión diagnóstica^LN|2|Tórax sin alteraciones (ficticio).||||||F|||20261119070156||…
OBX|3|ST|113014^Study Instance UID^DCM|3|1.2.826.0.1.3680043.8.498.1||||||F|||…
```

| Campo | Contenido |
|---|---|
| PID-3 | Nuestro número de expediente (`MR`), los números de otros sistemas que conocemos y la CURP |
| PID-5, 7, 8, 11, 13 | Nombre «PATERNO&&MATERNO^NOMBRE», nacimiento, sexo, domicilio, teléfono |
| ORC-1 / ORC-5 | `RE` / `CM` |
| ORC-2, OBR-2 | Número de orden del solicitante (si la orden llegó por HL7) ^ su aplicación |
| ORC-3, OBR-3 | Número del estudio ^ `HL7_SENDING_APPLICATION`; con varios servicios, `estudio-servicio` |
| ORC-12, OBR-16 | Médico que pidió (cédula ^ nombre) |
| OBR-4 | El código con que llegó la orden; si no, la equivalencia; si no, `ST<id>^<servicio>^L` |
| OBR-7 | Fecha del estudio |
| OBR-22 | Fecha de aprobación |
| OBR-24 | `RAD` |
| OBR-25, OBX-11 | `F` final; `C` corregido (versión vigente mayor que 1) |
| OBR-32 | Radiólogo que aprobó (cédula & nombre) |
| OBX `18782-3` (LN) | Hallazgos, un OBX por renglón del informe (sin renglones vacíos) |
| OBX `19005-8` (LN) | Impresión diagnóstica |
| OBX `113014` (DCM) | Study Instance UID, si el estudio tiene imágenes (para abrir el visor desde el expediente) |

Un estudio con varios servicios sale en un solo ORU, con un grupo ORC/OBR/OBX por servicio, y solo cuando todos
los servicios con informe están aprobados. El PDF firmado no viaja en el mensaje; el expediente lo obtiene por el
nodo FHIR (`DiagnosticReport.presentedForm`).

### ORM^O01 de estado

ORC-1 `SC` (u `OC`), ORC-5 con la tabla 0038: Agendado/En espera → `SC`; En proceso, En revisión, Revisado → `IP`;
Aprobado, Retraso, Entregado → `CM`; Cancelado → `CA` (motivo en ORC-16.2). OBR-25: `S`, `I`, `F` o `X`.
ORC-2/ORC-3 y OBR-4 como en el ORU.

### Cola y reintentos

Cada mensaje de salida se guarda primero en la bitácora (`pending`) y lo manda el despachador, así que una caída
del destino no detiene la firma del informe. Resultado por intento:

- ACK `AA`/`CA` con MSA-2 igual a nuestro MSH-10: `acked`.
- ACK `AE`/`AR`/`CE`/`CR`: `failed`, sin reintento (el destino lo leyó y no lo aceptó; se corrige y se reenvía).
- Sin conexión, sin ACK a tiempo, ACK ilegible o de otro mensaje: se reintenta a 1, 2, 5, 10, 30 y 60 minutos
  (luego cada 60) hasta el máximo del destino; después queda `failed`.
- Los mensajes de un mismo destino salen en orden: si uno espera reintento, los siguientes de ese destino esperan.

## Integración con el expediente clínico (numeral 69)

Dos vías que se complementan: servicios web FHIR R4 de solo lectura (`docs/NODO_FHIR.md`, con enlace firmado al
visor) y HL7 v2.x (este documento): el expediente manda pacientes y órdenes y recibe el informe aprobado con el
Study Instance UID para abrir las imágenes.

## Relación con IHE (numeral 3)

En lo que toca a HL7, el sistema hace el papel de Order Filler / Department System Scheduler del perfil Scheduled
Workflow de IHE Radiología: recibe registro y actualización de pacientes (ADT A01/A04/A05/A08, transacciones
RAD-1 y RAD-12, incluida la fusión A40) y órdenes del Order Placer (RAD-2, ORM^O01 / OMI^O23), y devuelve su
estado. Esta interfaz no ha pasado por un Connectathon y no sustituye la declaración de integración IHE, que
depende también de la lista de trabajo de modalidades y de MPPS.

## Límites conocidos

- La orden no revisa capacidad del equipo ni horario de la unidad (lo decide el sistema que la manda); entra como
  cita agendada y recepción la mueve si hace falta.
- No se reciben resultados (ORU de entrada), citas SIU, ni ADT de movimientos de cama (A02/A03): responden AR.
- Acuse en modo original; el modo mejorado (MSH-15/16) no se negocia.
- Los códigos `18782-3`, `19005-8` (LOINC) y `113014` (DCM) se tomaron de la práctica habitual de informes de
  radiología; confirmar con el destino antes de la puesta en marcha.
- La bitácora guarda el texto de cada mensaje de un origen autorizado hasta `HL7_BITACORA_MAX_KB` (contiene datos
  del paciente): misma protección que el resto de la base y solo la ve quien administra la integración. De lo
  rechazado antes de saber quién lo manda (no es HL7, origen desconocido, IP no permitida) solo guarda el primer
  segmento (MSH, hasta 1 KB), el tamaño y la huella. `hl7:depurar` vacía el texto pasados `HL7_BITACORA_DIAS` días;
  la fila queda. Un mensaje recortado o depurado ya no se puede «Procesar otra vez» ni «Reenviar».
