# Hemodiálisis (módulo de instancia)

Lo mínimo para que un centro de hemodiálisis opere en este sistema: agenda por turnos con sesiones
recurrentes, nota de sesión con firmas y su impreso, y el historial en el expediente (también de las
sesiones registradas como estudio fuera del módulo). Es la misma app; solo cambia el `.env` de la instancia.

- Código: `app/Domain/Hemodialysis/`, `HemodialysisController`, `HemodialysisNoteController`,
  `resources/js/Pages/Hemodialisis/`, `resources/views/pdf/hemodialysis-session.blade.php`.
- Reglas: `config/features.php` (bandera) y `config/hemodialisis.php` (turnos y límites).
- Pruebas: `tests/Feature/HemodialysisTest.php`.

## 1. Encenderlo en el servidor

En el `.env` de la instancia (solo la del centro de hemodiálisis):

```dotenv
FEATURE_HEMODIALISIS=true
# Opcionales (valores por omisión):
# HD_TURNOS=07:30-11:30,12:00-16:00,16:00-20:00
# HD_TIPO_SESION=hemodi        # texto del nombre que hace de un tipo de estudio una «sesión»
# HD_MAX_DIAS_ESQUEMA=186
# HD_DIAS_ATRAS=31             # un esquema puede empezar hasta tantos días atrás
```

Después:

```bash
php artisan migrate --force      # crea las 4 tablas (aditivas)
php artisan config:clear         # o config:cache si la instancia cachea la configuración
```

y reiniciar PHP-FPM. Para apagarlo: `FEATURE_HEMODIALISIS=false` y `config:clear`. Apagado no se borra
nada: las rutas responden 404 y el menú, el permiso del editor y la pestaña del expediente no existen.

**Membrete de la «Nota médica»** (carta vertical, sin QR ni credenciales): sale de las mismas variables
`BRAND_*` que el PDF de interpretación — `BRAND_CLINIC_NAME`, `BRAND_LOGO`, `BRAND_LEGAL_NAME` (razón social),
`BRAND_ADDRESS`, `BRAND_CONTACT_PHONE`, `BRAND_SCHEDULE`, `BRAND_WEBSITE`, `BRAND_DOCUMENT_PLACE` (lugar de la
fecha), `BRAND_LICENCIA_SANITARIA`, `BRAND_RESPONSABLE_SANITARIO` con `BRAND_RESPONSABLE_SANITARIO_ESPECIALIDAD`,
`BRAND_RESPONSABLE_SANITARIO_CEDULA` y `BRAND_RESPONSABLE_SANITARIO_CEDULA_ESPECIALIDAD`, `BRAND_PRIVACY_URL`.
Los valores de cada empresa van solo en el `.env` de su
instancia. Cada médico necesita en su perfil la especialidad, la cédula profesional, la de especialidad y su
firma digitalizada: el impreso los pone junto al sello electrónico de la nota.

**Antes de agendar:** dar de alta los puestos (botón «Puestos» del tablero) y revisar que el catálogo
tenga activos los servicios de sesión (su nombre contiene «hemodi») con precio en cada convenio.

## 2. Quién hace qué

| Acción | Roles |
|---|---|
| Ver tablero, sesiones y notas | Admin, Administrativo, Recepción, Técnico, Médicos, Capturista |
| Agendar esquemas y sesiones sueltas, alta de puestos | Admin, Administrativo, Recepción, Técnico, Capturista |
| Mover, cancelar, terminar esquema, editar puestos | Los anteriores menos Capturista (`editar`) |
| Capturar la parte de enfermería | Técnico (enfermería), Médicos, Admin |
| Firmar como enfermería | Técnico, Admin |
| Escribir la parte médica, firmar y cerrar | Médicos, Admin |

Las enfermeras deben tener el rol **Técnico**; los nefrólogos, **Médico** (la etiqueta del rol todavía
dice «Médico Radiólogo»).

## 3. Cómo funciona

- **Una sesión es un estudio** AGENDADO con su costo por convenio (`StudyCostService`): la lista de
  trabajo, el cobro, la facturación y los reportes la ven como a cualquier estudio. El turno, el puesto y
  su lugar en la serie van en `dialysis_sessions`.
- **Esquema**: días de la semana + turno + puesto (opcional) + servicio + convenio + médico, por un
  periodo. Al guardarlo se generan todas sus sesiones. Si el puesto ya está ocupado en ese turno, o el
  paciente ya tiene sesión ese día, se rechaza completo y se dicen las fechas.
- **Mover / cancelar una sesión**: cambia solo esa sesión (conserva su esquema y su fecha original en la
  serie). Cancelar libera el lugar. No se cancela una sesión con nota firmada.
- **Terminar un esquema**: cancela sus sesiones pendientes desde la fecha elegida y acorta el periodo.
- **Nota de sesión** (NOM-004), impresa como «Nota médica» con el orden de la plantilla anterior: enfermería captura acceso, pesos, prescripción, signos pre/intra/post e
  incidencias y firma (su parte se congela); el médico escribe evolución, indicaciones y pronóstico y
  firma (la nota se cierra y se sella con SHA-256). Corregir lo firmado crea la versión siguiente sin
  firmas; la anterior se conserva. Estado del estudio: En proceso → En revisión → Aprobado.
- **Sesiones registradas fuera del módulo**: estudios con un tipo de sesión, sin agenda del módulo, y su nota
  como interpretación (a veces en HTML). Se ven en el expediente y se imprimen como texto; si su nota no quedó
  aprobada, se captura la nota estructurada.
- Todo deja rastro en `audit_log` (`HD_*`).

## 4. Pendiente (P2)

- Kit de insumos por tipo de acceso que se descuente por sesión.
- Reporte mensual de sesiones por convenio y por paciente (hoy: reportes generales por convenio).
- «Duplicar» una sesión suelta y extender un esquema sin crear otro.
- Etiqueta del rol médico para nefrología; catálogo y precios propios por empresa (multiempresa).
