# Módulo de Facturación CFDI 4.0 — Diseño (ExclieRAD)

> PAC: **Facturapi** (multi-emisor). Reglas: **todo PUE**, factura solo si está pagado, Cliente ≠ Paciente,
> concentradora solo para dependencias. Respeta la verdad del cobro (`payments`, sin flags cacheados;
> IVA 16% server-side) y la inmutabilidad de los documentos fiscales.

## 1. Diagrama de entidades (cómo se conecta a lo existente)

```
            (EXISTENTE)                                   (NUEVO — facturación)
  patients ──1:N── studies ──N:M─ study_types ──────────────┐
     │              │ │           (+ sat_product_key?)       │
     │              │ └─N:M(payment_study)─ payments ─┐      │
     │              │                          │       │     │
     │              └─ payer_id ─> payers      │       │     │
     │                              │          │       │     │
     │                              │   discount_reason_id ─> discount_reasons (NUEVO)
     │                              │                  │
  clients (NUEVO) ── patient_id? ──┘                  │
     │   └────────── payer_id? (dependencia) ─────────┘
     │
     ├──1:N── invoices (NUEVO) ──1:N── invoice_study (NUEVO) ─> studies / study_types
     │            │   │
     │            │   └──N:M(invoice_payment, NUEVO)── payments
     │            │
     │            └── emisor_id ─> emisores (NUEVO: 1 por org Facturapi = el centro, médicos…)
```

## 2. Tablas nuevas

### `emisores` — cada empresa que factura (= una organización de Facturapi)
| col | tipo | nota |
|---|---|---|
| id | pk | |
| name | string | "Centro de Imagen Demostración", Dr. X… |
| rfc | string | RFC del emisor |
| facturapi_organization_id | string | id de la org en Facturapi |
| secret_key_ref | string | **referencia** al secreto (Secret Manager), nunca la llave |
| default_sat_product_key | string | clave ProdServ default (ej. 85121800) |
| default_sat_unit_key | string | clave Unidad default (ej. E48) |
| default_cfdi_use | string | uso CFDI default (ej. G03) |
| series | string | serie de folios |
| active | bool | |

### `clients` — receptores fiscales (reutilizables)
| col | tipo | nota |
|---|---|---|
| id | pk | |
| legal_name | string | razón social exacta (SAT) |
| tax_id | string, index | RFC |
| tax_system | string | régimen fiscal (c_RegimenFiscal) |
| zip | string | CP fiscal del receptor |
| email | string? | para enviar el CFDI |
| default_cfdi_use | string | uso CFDI por defecto |
| patient_id | fk? patients, nullOnDelete | si nació de un paciente |
| payer_id | fk? payers, restrict | si es una dependencia (AXA, IMSS…) |
| facturapi_customer_id | string? | cache del cliente en Facturapi |
| active | bool | |
| created_by | fk users | |

### `invoices` — el CFDI
| col | tipo | nota |
|---|---|---|
| id | pk | |
| type | enum | `normal` \| `concentradora` |
| emisor_id | fk emisores, restrict | quién emite |
| client_id | fk clients, restrict | receptor |
| payer_id | fk? payers, restrict | solo concentradora (dependencia) |
| branch_id | fk branches, restrict | |
| series / folio | string/int | folio interno |
| facturapi_invoice_id | string? | id en Facturapi |
| uuid | string?, index | folio fiscal (al timbrar) |
| status | enum | `draft` \| `stamped` \| `canceled` \| `error` |
| subtotal / tax / total | decimal | recalculado server-side (s/IVA, IVA, c/IVA) |
| payment_form | string | forma de pago (c_FormaPago, del cobro) |
| payment_method | string | **siempre `PUE`** |
| cfdi_use | string | uso CFDI |
| period_start / period_end | date? | concentradora: periodo en descripción |
| xml_path / pdf_path | string? | almacenamiento (GCS) |
| stamped_at / canceled_at | ts? | |
| cancellation_reason | string? | clave SAT de cancelación |
| created_by | fk users | |

### `invoice_study` — conceptos (1 línea por estudio)
| col | tipo | nota |
|---|---|---|
| id | pk | |
| invoice_id | fk invoices, cascade | |
| study_id | fk studies, restrict | |
| study_type_id | fk study_types, restrict | |
| description | string | **snapshot** del nombre del servicio |
| sat_product_key | string | **snapshot** de la clave usada |
| sat_unit_key | string | snapshot (ej. E48) |
| quantity | int | default 1 |
| unit_price | decimal | s/IVA |
| amount | decimal | s/IVA |
| tax | decimal | IVA 16% |

> Snapshots = inmutabilidad fiscal (NOM-004 §5): la factura no cambia aunque luego cambie el catálogo.

### `invoice_payment` — qué pagos respaldan la factura (PUE)
| invoice_id (fk, cascade) | payment_id (fk, restrict) |
|---|---|

### `discount_reasons` — motivo de descuento (CRUD admin)
| id | name | active | sort_order | created_by |
|---|---|---|---|---|
Seed inicial: Cortesía · Descuento Familiar Empleado · Cupón · Promoción Marketing · Campaña.

## 3. Cambios a tablas existentes
- `study_types` → **`sat_product_key`** (nullable): override por servicio. Default vive en `emisores`.
- `payments` → **`discount_reason_id`** (fk? discount_reasons, restrict): motivo de descuento del cobro.

## 4. Flujo A — Factura normal (paciente / cliente)

```
Precondición: estudio(s) YA pagados (payment existe) · mes en curso · rol Recepción/Admin

[Cobro pagado] ──"Facturar"──> [Validar: ¿pagado? ¿mes en curso?] ──no──> bloquear
        │ sí
        v
[Seleccionar cliente]
   ├─ buscar en directorio (RFC/nombre) ── existe ──> seleccionar
   └─ no existe ──> crear  (si cliente=paciente: prellenar nombre/CP; capturar RFC, régimen, uso CFDI)
        │
        v
[Armar conceptos = estudios del cobro]  (desc=nombre servicio, clave=default/override, importe s/IVA, IVA 16%)
[Recalcular totales server-side]
        │
        v
[Confirmar uso CFDI + forma de pago (del payment)]
        │
        v
[Timbrar en Facturapi]  PUE · fecha = hoy
   ├─ OK  ──> guardar invoice(stamped) + invoice_study + invoice_payment(cobro) + UUID + XML/PDF(GCS)
   │          └─ (opcional) enviar PDF/XML por correo al cliente
   └─ error ──> invoice(error), reintentable. El cobro ya existía: sin afectación.
```

## 5. Flujo B — Factura concentradora (dependencia)

```
Precondición: estudios de una dependencia PENDIENTES de cobro (isPaid()=false) · rol Recepción/Admin
La dependencia YA pagó (por eso se factura) → todo PUE.

["Factura concentradora"] ──> [Seleccionar dependencia (payer)]
        │
        v
[Seleccionar/confirmar su cliente fiscal]  (directorio; crear si no existe)
        │
        v
[Filtrar por rango de fechas (cualquiera)] ──> [Listar estudios de la dependencia PENDIENTES]
        │
        v
[Seleccionar los estudios que cubre la factura]
[Armar conceptos + recalcular totales server-side]
        │
        v
[Transacción DB]:
   1. Crear payments de los estudios seleccionados  ← VERDAD DEL COBRO (no flag PAGADO)
      + payment_study + income_entries  → dejan de aparecer pendientes
   2. Crear invoice(draft, type=concentradora, payer_id) + invoice_study + invoice_payment
   commit
        │
        v
[Timbrar en Facturapi]  PUE · fecha = hoy · periodo (rango) en descripción
   ├─ OK  ──> invoice(stamped) + UUID + XML/PDF(GCS)
   └─ error ──> invoice(error) reintentable; los payments quedan (el dinero SÍ se recibió)
```

## 6. Mapeo a Facturapi (conceptos)
```jsonc
{
  "customer": "<facturapi_customer_id>",        // o datos inline del client
  "use": "<cfdi_use>",                            // G03, etc.
  "payment_form": "<forma_pago>",                 // 01/03/04…
  "payment_method": "PUE",
  "items": [{
    "quantity": 1,
    "product": {
      "description": "<nombre del servicio>",
      "product_key": "<sat_product_key>",         // ClaveProdServ
      "unit_key": "<sat_unit_key>",               // E48
      "price": <unit_price_sin_iva>,
      "tax_included": false,
      "taxes": [{ "type": "IVA", "rate": 0.16 }]
    }
  }]
}
```

## 7. Consistencia y decisiones de diseño
- **Verdad del cobro:** "pagado" = registros reales en `payments` (deriva `Study::isPaid()`), nunca flag. La
  concentradora **genera** los pagos.
- **Recálculo server-side:** importes/IVA/total se recalculan en el backend; nunca se confía en el cliente.
- **Inmutabilidad fiscal:** los conceptos guardan snapshots (descripción, clave, precios). Cancelar = flujo de
  cancelación CFDI, nunca editar la factura timbrada.
- **Multi-emisor:** `emisor_id` en `invoices`; misma integración sirve para el centro y cada médico. (v1: un
  emisor = el centro. `clients.facturapi_customer_id` se refinará a per-emisor cuando se sumen más.)
- **Roles:** Recepción + Administración + Admin (Gates/Policies).

## 8. Pendientes / decisiones menores
- Clave ProdServ/Unidad default reales del centro (probable 85121800 / E48) — confirmar.
- Envío automático del CFDI por correo: ¿sí desde v1?
- Cancelación de CFDI (motivos SAT) — ¿incluir en v1 o fase 2?
- Reporte **pacientes vs clientes** (pedido en el PDF).
- ¿El módulo vive solo en ExclieRAD o como servicio compartido?
