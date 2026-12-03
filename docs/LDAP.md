# Directorio LDAP o Active Directory

Numerales 4 y 74 de la cédula: integración con directorios LDAP y similares para gestionar usuarios.
Es opcional y por instalación: viene apagado (`LDAP_ENABLED=false`) y nada cambia mientras siga así.

## Qué hace

- La persona escribe su usuario y contraseña del directorio en el mismo login de siempre.
- El sistema busca a la persona con una cuenta de servicio de solo lectura, valida la contraseña con un
  bind como ella y, si pertenece a un grupo mapeado, da de alta o actualiza su cuenta local con el rol y
  la unidad de ese grupo. La contraseña del directorio no se guarda: la cuenta local recibe una
  contraseña aleatoria que no sirve para entrar.
- En cada acceso y en cada sincronización se vuelven a leer nombre, correo, rol y unidad. Quien sale del
  directorio, queda deshabilitado o se queda sin grupo mapeado pasa a inactivo, su cookie «recordarme»
  deja de valer y su sesión abierta se cierra en la siguiente petición. Un intento de acceso solo da de
  baja si el directorio devuelve a esa misma persona (mismo GUID) deshabilitada; que no encuentre lo
  tecleado no basta (con otra forma de escribir el usuario, cualquiera sin la contraseña sacaría a la
  persona de su sesión). Las bajas por ausencia las hace `ldap:sync`. La cuenta conocida es la que tiene
  exactamente el usuario tecleado: MySQL compara sin acentos ni mayúsculas y la comparación final se hace
  en PHP.
- Las cuentas locales siguen entrando con su contraseña, con el directorio encendido o caído. Así queda
  el administrador de emergencia. El directorio nunca toma una cuenta local: si el usuario del directorio
  coincide con una cuenta local, el acceso se rechaza y queda en la bitácora como conflicto.
- El límite de intentos del login es el mismo (5 por minuto por usuario e IP, 60 por IP) y la bitácora
  registra los accesos con las mismas acciones que el acceso local. Además, cada intento es un bind real
  contra el directorio, así que hay un límite por cuenta sin importar la IP: tras
  `LDAP_INTENTOS_POR_CUENTA` (3) fallos en `LDAP_VENTANA_MINUTOS` (15) ya no se consulta al directorio por
  esa cuenta hasta que pase la ventana (acción `LOGIN_LDAP_THROTTLED`). Todas las formas de escribir el
  usuario (mayúsculas, acentos, ancho completo) comparten el contador y un acceso correcto lo reinicia. Debe
  quedar por debajo del umbral de bloqueo de Active Directory del hospital, para que nadie pueda bloquear
  desde aquí la cuenta institucional (Windows, correo).

## Por qué la extensión ldap de PHP y no una librería

Se usó la extensión `ldap` de PHP directa (`app/Domain/Ldap/NativeLdapClient.php`), sin LdapRecord ni
otra dependencia. La extensión viene en el PHP 8.5 de Homebrew (CLI y PHP-FPM);
lo que hace falta son cuatro operaciones (bind de servicio, búsqueda, bind de la persona y búsqueda
paginada para la sincronización), y así no se suma una dependencia más a `composer.lock`, que comparten
todas las ramas. LdapRecord-Laravel (MIT) sería la alternativa si un cliente pide algo que esto no cubre,
como grupos anidados sin el filtro de AD o varios dominios a la vez.

## Configuración (.env)

| Variable | Qué es | Active Directory | OpenLDAP |
| --- | --- | --- | --- |
| `LDAP_ENABLED` | Enciende el acceso por directorio | `true` | `true` |
| `LDAP_HOST` | Nombre del servidor; debe coincidir con su certificado | `dc1.hospital.gob.mx` | `ldap.hospital.gob.mx` |
| `LDAP_ENCRYPTION` | `ldaps` o `starttls`; no hay modo sin cifrar | `ldaps` | `starttls` |
| `LDAP_PORT` | 636 con ldaps, 389 con starttls | `636` | `389` |
| `LDAP_CA_CERT` | Ruta al PEM de la CA del directorio; vacío usa las del sistema | ruta | ruta |
| `LDAP_BASE_DN` | Dónde se busca | `dc=hospital,dc=gob,dc=mx` | `dc=hospital,dc=gob,dc=mx` |
| `LDAP_BIND_DN` | Cuenta de servicio de solo lectura | `cn=svc-rad,ou=Servicios,dc=...` | `cn=svc-rad,ou=servicios,dc=...` |
| `LDAP_BIND_PASSWORD` | Su contraseña; solo aquí, nunca en pantalla ni en git | | |
| `LDAP_USER_FILTER` | Quién puede entrar; lleva `{username}` | ver abajo | ver abajo |
| `LDAP_USERNAME_ATTRIBUTE` | Atributo del usuario | `sAMAccountName` | `uid` |
| `LDAP_NAME_ATTRIBUTE` | Nombre para mostrar | `displayName` | `cn` |
| `LDAP_EMAIL_ATTRIBUTE` | Correo | `mail` | `mail` |
| `LDAP_GUID_ATTRIBUTE` | Identificador estable | `objectGUID` | `entryUUID` |
| `LDAP_GROUP_ATTRIBUTE` | Grupos como atributo de la persona | `memberOf` | vacío |
| `LDAP_GROUP_FILTER` | Búsqueda de grupos que la contienen; lleva `{dn}` | vacío | `(&(objectClass=groupOfNames)(member={dn}))` |
| `LDAP_TIMEOUT` | Segundos de espera (1 a 30) | `5` | `5` |
| `LDAP_SYNC_HOURLY` | Sincronización automática cada hora | `true` | `true` |
| `LDAP_SYNC_MAX_DISABLE_RATIO` | Tope de bajas por corrida | `0.5` | `0.5` |
| `LDAP_INTENTOS_POR_CUENTA` | Fallos por cuenta antes de dejar de consultar al directorio | `3` | `3` |
| `LDAP_VENTANA_MINUTOS` | Ventana de ese límite | `15` | `15` |

Filtro de usuario:

- Active Directory (valor por omisión): personas por `sAMAccountName` y fuera las deshabilitadas.
  `(&(objectClass=user)(objectCategory=person)(sAMAccountName={username})(!(userAccountControl:1.2.840.113556.1.4.803:=2)))`
  Además, si la cuenta trae `userAccountControl` con el bit 2, se trata como deshabilitada.
- OpenLDAP: el filtro decide qué es «deshabilitada». Por ejemplo, con ppolicy
  `(&(objectClass=inetOrgPerson)(uid={username})(!(pwdAccountLockedTime=*)))`, o con un atributo propio
  como en el laboratorio: `(&(objectClass=inetOrgPerson)(uid={username})(!(employeeType=inactivo)))`.
- Grupos anidados en AD: `LDAP_GROUP_FILTER=(&(objectClass=group)(member:1.2.840.113556.1.4.1941:={dn}))`.

`{username}` y `{dn}` se escapan siempre (RFC 4515): un usuario como `*` o `ana)(uid=*` no amplía la
búsqueda. Una búsqueda que devuelve más de una persona no deja entrar a nadie.

TLS: el certificado del directorio se verifica siempre y el mínimo es TLS 1.2. La CA se fija para todo
el proceso de PHP (la extensión de esta versión no permite fijarla por conexión), así que después de
cambiar `LDAP_CA_CERT` hay que reiniciar PHP-FPM. `LDAP_HOST` tiene que ser un nombre o IP que esté en el
certificado; con el laboratorio local funciona `127.0.0.1` (está en el SAN) y `localhost` no.

Después de cambiar el `.env`: `php artisan config:cache` y reiniciar PHP-FPM.

## Mapeo de grupos (Configuración › Usuarios y permisos › Directorio LDAP)

Solo el Administrador ve esta pantalla (`/configuracion/directorio`). Cada fila dice: grupo, rol, unidad
opcional y prioridad.

- El grupo se escribe como DN completo (`cn=rad-tecnicos,ou=grupos,dc=hospital,dc=gob,dc=mx`). Se compara
  sin distinguir mayúsculas ni espacios. Solo con el nombre (`rad-tecnicos`) ya no se acepta: coincidía
  con un grupo del mismo nombre en cualquier OU, y quien administra otra OU puede crear uno igual y darse
  el rol. Los mapeos por nombre de antes no se aplican y la pantalla los marca para corregirlos.
- El rol es uno de los que ya existen; recibe exactamente la plantilla de ese rol en «Roles y
  plantillas». No hay permisos nuevos. Médico referente y Dependencia no se mapean, porque cada cuenta
  necesita su ficha (médico que envía o convenio): esas se dan de alta a mano.
- Sin grupo mapeado no hay acceso. No existe un rol por omisión.
- Si alguien está en varios grupos mapeados gana la prioridad más baja; a igual prioridad, el rol con
  menos permisos. Para dar un rol mayor a quien está en dos grupos, el Administrador baja la prioridad de
  ese mapeo.
- El rol y la unidad que vienen del directorio se reescriben en cada acceso y sincronización. Si se
  cambian a mano en «Usuarios», el directorio los regresa. Los permisos por persona («Permisos») sí se
  respetan, porque son locales.
- Un mapeo a Administrador hace administrador a cualquiera que el área de sistemas ponga en ese grupo.
  Úsalo con cuidado.

La pantalla también muestra el estado de la conexión (sin la contraseña), prueba la conexión y busca a
una persona por usuario para ver sus grupos y el rol que recibiría, sin pedir su contraseña. Cada
cambio de mapeo, prueba y sincronización queda en la bitácora.

## Bajas, bloqueos y sincronización

- Baja en el directorio, cuenta deshabilitada o sin grupo mapeado: la cuenta pasa a inactiva con
  `directory_disabled_at`. Si vuelve al directorio y a un grupo mapeado, se reactiva en su siguiente
  acceso o sincronización.
- Bloqueo del Administrador (desactivar en «Usuarios»): el directorio no la reabre.
- Mismo usuario pero otra persona en el directorio (otro `objectGUID` o `entryUUID`): no hereda la cuenta
  vieja; queda como conflicto en la bitácora y la cuenta vieja se da de baja en la sincronización.

Comando:

```bash
php artisan ldap:sync              # actualiza y da de baja las cuentas del directorio
php artisan ldap:sync --dry-run    # solo muestra qué haría
php artisan ldap:sync --import     # además da de alta a quien está en grupos mapeados
php artisan ldap:sync --force      # aplica aunque pase el tope de bajas
```

Lee todo antes de escribir: si el directorio falla a la mitad, no cambia nada. Si una corrida dejaría
inactivas más de la mitad de las cuentas activas del directorio (con 4 o más), se detiene, porque casi
siempre es un filtro o una base mal escritos. Está en el programador de Laravel cada hora cuando
`LDAP_ENABLED` está encendido (`routes/console.php`). El servidor no tiene un `schedule:run`
permanente: en una instalación con directorio hace falta un LaunchDaemon que corra
`php artisan ldap:sync` cada hora, con el mismo esquema que el de `docs/PACS_LIGADO.md`
(`StartInterval` 3600; plantilla en `docs/launchd/com.INSTANCIA.ldap-sync.plist`). Mientras no exista, la
baja de quien salió del directorio solo se aplica al sincronizar desde la pantalla (un intento de acceso
ya no da de baja por ausencia); una sesión ya abierta, o con «recordarme», sigue viva hasta esa
sincronización.

## Bitácora

Todo cae en el módulo «Acceso y usuarios» de `/bitacora`:

| Acción | Cuándo |
| --- | --- |
| `LOGIN_SUCCESS` | Acceso correcto (la descripción dice «directorio LDAP») |
| `LOGIN_FAILED` | No existe en el directorio o contraseña incorrecta |
| `LOGIN_BLOCKED_INACTIVE` | Deshabilitada en el directorio o bloqueada aquí |
| `LOGIN_LDAP_NO_GROUP` | Existe pero ningún grupo suyo está mapeado |
| `LOGIN_LDAP_CONFLICT` | Su usuario ya es de una cuenta local o de otra persona |
| `LOGIN_LDAP_UNAVAILABLE` | El directorio no respondió o la configuración no es válida |
| `LOGIN_LDAP_THROTTLED` | Demasiados fallos de esa cuenta: no se consultó al directorio |
| `LOGIN_BLOCKED_DIRECTORY` | Cuenta del directorio intentando entrar con contraseña local |
| `USER_DIRECTORY_PROVISIONED`, `USER_DIRECTORY_UPDATED`, `USER_DIRECTORY_DISABLED` | Alta, cambio y baja desde el directorio, con valores antes y después |
| `USER_DIRECTORY_SESSION_CLOSED` | Sesión abierta cerrada por baja |
| `USER_DIRECTORY_MAPPING_SAVED`, `USER_DIRECTORY_MAPPING_DELETED`, `USER_DIRECTORY_TEST`, `USER_DIRECTORY_SYNC` | Acciones del Administrador en la pantalla |

La persona siempre ve el mismo mensaje genérico; el motivo solo queda en la bitácora.

## Cómo se prueba

Pruebas sin directorio, en la suite normal: `tests/Feature/LdapLoginTest.php` y
`tests/Feature/LdapSyncAndAdminTest.php` (directorio en memoria, `tests/Fakes/FakeDirectoryClient.php`).

Prueba de verdad contra OpenLDAP nativo (sin Docker), con TLS:

```bash
tests/Fixtures/ldap/levantar-slapd.sh /tmp/ldap-lab          # slapd en 127.0.0.1:16636 (LDAPS) y :13389 (StartTLS)
LDAP_LAB_DIR=/tmp/ldap-lab php -d opcache.enable_cli=0 vendor/bin/phpunit --filter LdapLabServerTest
tests/Fixtures/ldap/levantar-slapd.sh /tmp/ldap-lab stop
```

El script usa el slapd de Homebrew (`openldap`) o, si falta, el de macOS; crea una CA de prueba, exige
TLS para cualquier bind con contraseña y carga `tests/Fixtures/ldap/semilla.ldif` (personas y grupos
ficticios). `LdapLabServerTest` comprueba por el login HTTP: entra un usuario válido con el rol de su
grupo (LDAPS y StartTLS), no entran la contraseña equivocada, la cuenta desactivada ni la que no tiene
grupo mapeado, el filtro no admite comodines ni inyección, varios grupos dan el mapeo correcto y nada
más, y `ldap:sync --import` da de alta y de baja contra el directorio real. Sin `LDAP_LAB_DIR` se omite.

Para probar contra el directorio del hospital: llenar el `.env`, entrar como administrador local a
Configuración › Directorio LDAP, «Probar conexión» con un usuario real, revisar sus grupos y el rol que
recibiría, y después entrar con esa persona.
