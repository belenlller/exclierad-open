<script setup>
import { useTerms } from '@/composables/useTerms';
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  Printer, Download, Lock, LockOpen, Check, AlertTriangle, Pencil, ReceiptText, FlaskConical, History, Ban,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Dialog } from '@/Components/ui/dialog';
import { Textarea } from '@/Components/ui/textarea';
import { confirmDialog, promptDialog } from '@/composables/useDialogs';

// Corte de caja: por cajero (cada quien el suyo) o maestro por unidad. Todos los números vienen
// calculados del servidor (App\Domain\Reports\CorteService); aquí solo se pintan.
// Terminología de la instancia (BM-06).
const term = useTerms();
const props = defineProps({
  fecha: String,
  hoy: String,
  esMaestro: Boolean,
  puedeVerTodos: Boolean,
  esSupervisor: Boolean,
  esAdmin: Boolean,
  usuarioActual: [String, Number],
  usuarioLogueado: Number,
  nombreUsuario: String,
  cajeros: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  branchId: { type: Number, default: null },
  report: { type: Object, default: () => ({}) },
  corte: { type: Object, default: null },
  reaperturas: { type: Array, default: () => [] },
  puedeCerrar: Boolean,
  puedeReabrir: Boolean,
  puedeCerrarTodos: Boolean,
  paymentMethods: { type: Array, default: () => [] },
  puedeCancelarCobros: Boolean,
});

const page = usePage();
const flashSuccess = computed(() => page.props.flash?.success);
const flashError = computed(() => {
  const e = page.props.errors || {};
  return e.error || e.reason || e.tenders || e.fecha || e.usuario || e.supervisor_pin || null;
});

const money = (n) => '$' + Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fechaLabel = computed(() => {
  const [y, m, d] = (props.fecha || '').split('-');
  return d ? `${d}/${m}/${y}` : props.fecha;
});
const totals = computed(() => props.report.totals || {});
const blocks = computed(() => props.report.blocks || {});
const billing = computed(() => props.report.billing || {});

const bucketMeta = {
  facturado: { label: 'Facturado', tone: 'emerald' },
  por_facturar: { label: 'Por facturar', tone: 'amber' },
  revisar: { label: 'Revisar', tone: 'rose' },
  no_se_factura: { label: 'No se factura', tone: 'neutral' },
};

// ── Filtros (fecha, cajero, unidad) ─────────────────────────────────────────
const filtros = ref({ fecha: props.fecha, usuario: props.usuarioActual, branch_id: props.branchId ?? '' });
function aplicar() {
  const q = { fecha: filtros.value.fecha, usuario: filtros.value.usuario };
  // Siempre explícito en el maestro: '' = todas (si se omite, manda la unidad activa del selector global).
  if (filtros.value.usuario === 'maestro') q.branch_id = filtros.value.branch_id ?? '';
  router.get('/corte', q, { preserveScroll: false });
}
function hojaImprimible() {
  const q = new URLSearchParams({ fecha: props.fecha, usuario: String(props.usuarioActual) });
  if (props.esMaestro && props.branchId) q.set('branch_id', props.branchId);
  window.open(`/corte/hoja?${q.toString()}`, '_blank');
}
function exportar() {
  const q = new URLSearchParams({ fecha: props.fecha, usuario: String(props.usuarioActual) });
  if (props.esMaestro && props.branchId) q.set('branch_id', props.branchId);
  window.location.href = `/corte/export?${q.toString()}`;
}
const imprimir = () => window.print();

// ── Cierre manual ───────────────────────────────────────────────────────────
const cerrando = ref(false);
// BX-20: diálogo propio en lugar de window.confirm.
async function cerrar(usuario) {
  const msg = usuario === 'todos'
    ? `¿Cerrar TODOS los cortes abiertos del ${fechaLabel.value}? Después solo un Administrador podrá corregir sus cobros.`
    : `¿Cerrar el corte de ${props.nombreUsuario} del ${fechaLabel.value}? Después ya no se podrá cobrar ni corregir sin un Administrador.`;
  const ok = await confirmDialog({
    title: usuario === 'todos' ? 'Cerrar todos los cortes' : 'Cerrar corte',
    message: msg, confirmText: 'Cerrar corte', tone: 'destructive',
  });
  if (!ok) return;
  cerrando.value = true;
  router.post('/corte/cerrar', { fecha: props.fecha, usuario }, {
    preserveScroll: true,
    onFinish: () => { cerrando.value = false; },
  });
}

// ── Reabrir (solo supervisor, con motivo) ───────────────────────────────────
// BX-20: el motivo se pide en un diálogo propio (obligatorio), no con window.prompt.
async function reabrir() {
  const reason = await promptDialog({
    title: 'Reabrir corte',
    message: `Corte de ${props.nombreUsuario} del ${fechaLabel.value}. El cajero podrá volver a cobrar y el cierre automático lo cerrará de nuevo.`,
    label: 'Motivo para reabrir', placeholder: 'Por qué se reabre (obligatorio)',
    required: true, multiline: true, confirmText: 'Reabrir corte',
  });
  if (!reason || !reason.trim()) return;
  cerrando.value = true;
  router.post('/corte/reabrir', { fecha: props.fecha, usuario: props.usuarioActual, reason }, {
    preserveScroll: true,
    onFinish: () => { cerrando.value = false; },
  });
}

// ── Corrección de un cobro (con bitácora) ───────────────────────────────────
const editOpen = ref(false);
const editRow = ref(null);
const editForm = ref({});
const savingEdit = ref(false);
const selectable = computed(() => props.paymentMethods.filter((m) => m.selectable));
const capturesCard = (m) => props.paymentMethods.find((x) => x.value === m)?.capturesCard ?? false;
const capturesReference = (m) => props.paymentMethods.find((x) => x.value === m)?.capturesReference ?? false;

function canEdit(row) {
  if (row.cut_closed) return props.esAdmin;
  return props.esAdmin || props.esSupervisor || row.cashier_id === props.usuarioLogueado;
}
function findRow(paymentId) {
  return [...(props.report.detail || []), ...(props.report.drills || [])].find((r) => r.payment_id === paymentId);
}
function abrirEdicion(row) {
  editRow.value = row;
  editForm.value = {
    billing_folio: row.billing_folio ?? '',
    invoice_intent: row.invoice_intent ?? '',
    notes: row.notes ?? '',
    is_drill: row.is_drill,
    reason: '',
    tenders: row.tenders.filter((t) => t.id).map((t) => ({
      id: t.id,
      method: t.method,
      card_last4: t.card_last4 ?? '',
      card_bank: t.card_bank ?? '',
      reference: t.reference ?? '',
      covers: [...t.covers],
      amount: t.gross,
    })),
  };
  editOpen.value = true;
}
function guardarEdicion() {
  const f = editForm.value;
  const payload = {
    billing_folio: f.billing_folio || null,
    invoice_intent: f.invoice_intent || null,
    notes: f.notes || null,
    reason: f.reason || null,
    tenders: f.tenders.map((t) => ({
      id: t.id,
      method: t.method,
      card_last4: t.card_last4 || null,
      card_bank: t.card_bank || null,
      reference: t.reference || null,
      ...(f.tenders.length > 1 ? { covers: t.covers } : {}),
    })),
  };
  if (props.esAdmin) payload.is_drill = f.is_drill;
  savingEdit.value = true;
  router.patch(`/payments/${editRow.value.payment_id}`, payload, {
    preserveScroll: true,
    onSuccess: () => { editOpen.value = false; },
    onFinish: () => { savingEdit.value = false; },
  });
}
const verRecibo = (id) => window.open(`/payments/${id}/receipt`, '_blank');

// ── Cancelar un cobro (motivo + autorización de supervisor; no se borra nada) ────
// Corte abierto: quien cobró o un supervisor; si no es supervisor, autoriza un supervisor con su
// PIN. Corte cerrado: solo el Administrador. El servidor vuelve a validar todo.
const cancelOpen = ref(false);
const cancelRow = ref(null);
const cancelForm = ref({ reason: '', supervisor_pin: '' });
const cancelling = ref(false);
function canCancel(row) {
  if (!props.puedeCancelarCobros || row.cancelled) return false;
  if (row.cut_closed) return props.esAdmin;
  return props.esAdmin || props.esSupervisor || row.cashier_id === props.usuarioLogueado;
}
const cancelNeedsPin = computed(() => !!cancelRow.value && !props.esSupervisor && !props.esAdmin);
const cancelError = computed(() => {
  const e = page.props.errors || {};
  return e.supervisor_pin || e.reason || e.error || null;
});
function abrirCancelacion(row) {
  cancelRow.value = row;
  cancelForm.value = { reason: '', supervisor_pin: '' };
  cancelOpen.value = true;
}
function confirmarCancelacion() {
  cancelling.value = true;
  router.post(`/payments/${cancelRow.value.payment_id}/cancelar`, {
    reason: cancelForm.value.reason,
    supervisor_pin: cancelNeedsPin.value ? cancelForm.value.supervisor_pin : null,
  }, {
    preserveScroll: true,
    onSuccess: () => { cancelOpen.value = false; },
    onFinish: () => { cancelling.value = false; cancelForm.value.supervisor_pin = ''; },
  });
}
</script>

<template>
  <AppLayout>
    <div class="corte-doc mx-auto max-w-[1400px] space-y-5">
      <!-- Barra de acciones (no se imprime) -->
      <Card class="no-print">
        <CardContent class="flex flex-wrap items-end gap-3 pt-5">
          <div>
            <Label for="c-fecha" class="mb-1 block text-xs">Fecha de cobro</Label>
            <Input id="c-fecha" v-model="filtros.fecha" type="date" :max="hoy" class="w-40" @change="aplicar" />
          </div>
          <div v-if="puedeVerTodos" class="min-w-[220px]">
            <Label for="c-usuario" class="mb-1 block text-xs">Corte de</Label>
            <Select id="c-usuario" v-model="filtros.usuario" @update:model-value="aplicar">
              <option value="maestro">Corte maestro (todos los cajeros)</option>
              <option v-for="c in cajeros" :key="c.id" :value="c.id">{{ c.name }}</option>
            </Select>
          </div>
          <div v-if="esMaestro && branches.length" class="min-w-[200px]">
            <Label for="c-unidad" class="mb-1 block text-xs">Unidad</Label>
            <Select id="c-unidad" v-model="filtros.branch_id" @update:model-value="aplicar">
              <option value="">Todas las unidades</option>
              <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
            </Select>
          </div>
          <div class="ml-auto flex flex-wrap gap-2">
            <Button variant="secondary" @click="exportar"><Download class="h-4 w-4" /> Exportar CSV</Button>
            <Button variant="secondary" @click="imprimir"><Printer class="h-4 w-4" /> Imprimir</Button>
            <Button variant="secondary" @click="hojaImprimible"><ReceiptText class="h-4 w-4" /> Hoja del corte</Button>
            <Button v-if="puedeCerrar" :disabled="cerrando" @click="cerrar(usuarioActual)">
              <Lock class="h-4 w-4" /> Cerrar corte
            </Button>
            <Button v-if="puedeReabrir" variant="secondary" :disabled="cerrando" @click="reabrir">
              <LockOpen class="h-4 w-4" /> Reabrir corte
            </Button>
            <Button v-if="puedeCerrarTodos" :disabled="cerrando" @click="cerrar('todos')">
              <Lock class="h-4 w-4" /> Cerrar todos los cortes del día
            </Button>
          </div>
        </CardContent>
      </Card>

      <div v-if="flashSuccess" class="no-print rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">{{ flashSuccess }}</div>
      <div v-if="flashError" class="no-print rounded-md border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">{{ flashError }}</div>

      <!-- Encabezado -->
      <div class="flex flex-wrap items-center gap-3">
        <div>
          <h2 class="text-xl font-semibold text-foreground">Corte del {{ fechaLabel }}</h2>
          <p class="text-sm text-muted-foreground">{{ nombreUsuario }}</p>
          <p v-for="(r, i) in reaperturas" :key="i" class="text-xs text-muted-foreground">
            Cerrado {{ r.closed_at }} ({{ r.closed_by }}) · reabierto {{ r.reopened_at }} por {{ r.reopened_by }}: {{ r.reason }}
          </p>
        </div>
        <div class="ml-auto flex flex-wrap items-center gap-2">
          <template v-if="!esMaestro">
            <Badge v-if="corte" tone="emerald" class="gap-1">
              <Lock class="h-3.5 w-3.5" />
              Cerrado {{ corte.close_type === 'auto' ? 'automático' : 'por ' + corte.closed_by }} · {{ corte.closed_at }}
            </Badge>
            <Badge v-else tone="amber" class="gap-1"><LockOpen class="h-3.5 w-3.5" /> Abierto</Badge>
          </template>
          <Badge v-if="totals.cuadra" tone="emerald" class="gap-1"><Check class="h-3.5 w-3.5" /> cuadra</Badge>
          <Badge v-else tone="rose" class="gap-1">
            <AlertTriangle class="h-3.5 w-3.5" /> No cuadra · diferencia {{ money(totals.diferencia) }}
          </Badge>
        </div>
      </div>

      <!-- Bloques: Caja · Banco · Cobrado · No cobrado · Pagados -->
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <Card v-for="key in ['caja', 'banco']" :key="key">
          <CardContent class="pt-5">
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ blocks[key]?.label }}</div>
            <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-foreground">{{ money(blocks[key]?.total) }}</div>
            <div class="mt-3 space-y-1">
              <div v-for="r in blocks[key]?.rows || []" :key="r.method" class="flex justify-between text-xs text-muted-foreground">
                <span>{{ r.label }} <span v-if="r.count" class="tabular-nums">({{ r.count }})</span></span>
                <span class="font-mono tabular-nums text-foreground">{{ money(r.total) }}</span>
              </div>
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent class="pt-5">
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Cobrado</div>
            <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-primary">{{ money(totals.cobrado) }}</div>
            <p class="mt-3 text-xs text-muted-foreground">Caja + banco: el dinero que entró.</p>
          </CardContent>
        </Card>
        <Card>
          <CardContent class="pt-5">
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ blocks.no_cobrado?.label }}</div>
            <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-foreground">{{ money(blocks.no_cobrado?.total) }}</div>
            <div class="mt-3 space-y-1">
              <div v-for="r in blocks.no_cobrado?.rows || []" :key="r.method" class="flex justify-between text-xs text-muted-foreground">
                <span>{{ r.label }} <span v-if="r.count" class="tabular-nums">({{ r.count }})</span></span>
                <span class="font-mono tabular-nums text-foreground">{{ money(r.total) }}</span>
              </div>
            </div>
          </CardContent>
        </Card>
        <Card>
          <CardContent class="pt-5">
            <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Pagados</div>
            <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-foreground">{{ money(totals.pagados) }}</div>
            <div class="mt-3 space-y-1 text-xs text-muted-foreground">
              <div class="flex justify-between"><span>Cobros</span><span class="tabular-nums text-foreground">{{ totals.payments }}</span></div>
              <div class="flex justify-between"><span>Descuentos ({{ totals.discount_count }})</span><span class="font-mono tabular-nums text-foreground">{{ money(totals.discount_amount) }}</span></div>
              <div class="flex justify-between"><span>Pendientes de pago</span><span class="font-mono tabular-nums text-foreground">{{ money(totals.pendientes) }}</span></div>
              <div class="flex justify-between font-medium"><span>Venta del día</span><span class="font-mono tabular-nums text-foreground">{{ money(totals.venta) }}</span></div>
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Facturación: tres cubos (+ lo que no se factura) -->
      <Card>
        <CardHeader><CardTitle>Facturación</CardTitle></CardHeader>
        <CardContent class="grid grid-cols-2 gap-3 pt-3 md:grid-cols-4">
          <div v-for="(meta, key) in bucketMeta" :key="key" class="rounded-md border border-border p-3">
            <Badge :tone="meta.tone">{{ meta.label }}</Badge>
            <div class="mt-2 font-mono text-lg font-semibold tabular-nums text-foreground">{{ money(billing[key]?.total) }}</div>
            <div class="text-xs text-muted-foreground">{{ billing[key]?.count || 0 }} cobros</div>
          </div>
        </CardContent>
      </Card>

      <!-- Revisar -->
      <Card v-if="(report.review || []).length" class="border-rose-200">
        <CardHeader><CardTitle class="flex items-center gap-2 text-rose-700"><AlertTriangle class="h-4 w-4" /> Revisar</CardTitle></CardHeader>
        <CardContent class="pt-3">
          <table class="w-full text-sm">
            <tbody>
              <tr v-for="(r, i) in report.review" :key="i" class="border-b border-border/60 last:border-0">
                <td class="py-2 pr-3"><Badge tone="rose">{{ r.label }}</Badge></td>
                <td class="py-2 pr-3 text-xs text-muted-foreground">{{ r.date }} · {{ r.cashier }}<span v-if="r.receipt_folio"> · nota {{ r.receipt_folio }}</span></td>
                <td class="py-2 pr-3">{{ r.message }}</td>
                <td class="no-print py-2 text-right">
                  <Button
                    v-if="r.payment_id && findRow(r.payment_id) && canEdit(findRow(r.payment_id))"
                    variant="ghost" size="sm" @click="abrirEdicion(findRow(r.payment_id))"
                  ><Pencil class="h-3.5 w-3.5" /> Corregir</Button>
                </td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>

      <!-- Detalle de cobros -->
      <Card>
        <CardHeader><CardTitle>Detalle de cobros</CardTitle></CardHeader>
        <CardContent class="overflow-x-auto pt-3">
          <table class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                <th class="pb-2 pr-3">Hora</th>
                <th class="pb-2 pr-3">Nota</th>
                <th v-if="esMaestro" class="pb-2 pr-3">Cajero</th>
                <th class="pb-2 pr-3">Paciente · servicios</th>
                <th class="pb-2 pr-3">Formas de pago · qué ampara</th>
                <th class="pb-2 pr-3">Factura</th>
                <th class="pb-2 pr-3 text-right">Desc.</th>
                <th class="pb-2 pr-3 text-right">Total</th>
                <th class="no-print pb-2"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="d in report.detail || []" :key="d.payment_id" class="border-b border-border/60 align-top last:border-0 hover:bg-muted/40">
                <td class="py-2 pr-3 font-mono tabular-nums text-muted-foreground">{{ d.time }}</td>
                <td class="py-2 pr-3 font-mono tabular-nums">{{ d.receipt_folio }}</td>
                <td v-if="esMaestro" class="py-2 pr-3">{{ d.cashier }}<div class="text-xs text-muted-foreground">{{ d.branch }}</div></td>
                <td class="py-2 pr-3">
                  <div class="font-medium text-foreground">{{ d.patient }}</div>
                  <div class="text-xs text-muted-foreground">{{ d.services }} · {{ d.payer }}</div>
                </td>
                <td class="py-2 pr-3">
                  <div v-for="(t, i) in d.tenders" :key="i" class="text-xs">
                    <span class="font-medium text-foreground">{{ t.label }}</span>
                    <span class="ml-1.5 font-mono tabular-nums">{{ money(t.amount) }}</span>
                    <span v-if="t.card_last4" class="ml-1.5 font-mono text-muted-foreground">•••• {{ t.card_last4 }}</span>
                    <div class="text-muted-foreground">Ampara: {{ t.covers_labels.join(', ') || 'sin especificar' }}</div>
                  </div>
                  <div v-if="d.change > 0" class="text-xs text-muted-foreground">Cambio {{ money(d.change) }}</div>
                </td>
                <td class="py-2 pr-3">
                  <Badge :tone="bucketMeta[d.bucket]?.tone">{{ bucketMeta[d.bucket]?.label }}</Badge>
                  <div v-if="d.bucket !== 'facturado'" class="mt-0.5 text-xs text-muted-foreground">{{ d.intent_label }}</div>
                  <div v-if="d.billing_folio" class="font-mono text-xs text-muted-foreground">Folio {{ d.billing_folio }}</div>
                  <div v-else-if="d.stamped" class="text-xs text-muted-foreground">CFDI timbrado</div>
                </td>
                <td class="py-2 pr-3 text-right font-mono tabular-nums text-muted-foreground">
                  {{ d.discount > 0 ? money(d.discount) : '—' }}
                  <div v-if="d.discount_approved_by" class="text-[11px]">Aprobó {{ d.discount_approved_by }}</div>
                </td>
                <td class="py-2 pr-3 text-right font-mono font-medium tabular-nums">{{ money(d.total) }}</td>
                <td class="no-print whitespace-nowrap py-2 text-right">
                  <Button variant="ghost" size="sm" title="Recibo" @click="verRecibo(d.payment_id)"><ReceiptText class="h-3.5 w-3.5" /></Button>
                  <Button v-if="canEdit(d)" variant="ghost" size="sm" title="Corregir" @click="abrirEdicion(d)"><Pencil class="h-3.5 w-3.5" /></Button>
                  <Button v-if="canCancel(d)" variant="ghost" size="sm" title="Cancelar cobro" @click="abrirCancelacion(d)"><Ban class="h-3.5 w-3.5" /></Button>
                </td>
              </tr>
              <tr v-if="!(report.detail || []).length">
                <td colspan="9" class="py-6 text-center text-xs text-muted-foreground">Sin cobros en el día.</td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>

      <!-- Simulacros: no cuentan en ningún total -->
      <Card v-if="(report.drills || []).length" class="border-violet-200">
        <CardHeader>
          <CardTitle class="flex items-center gap-2 text-violet-700"><FlaskConical class="h-4 w-4" /> Simulacros (no cuentan en el corte)</CardTitle>
        </CardHeader>
        <CardContent class="pt-3">
          <table class="w-full text-sm">
            <tbody>
              <tr v-for="d in report.drills" :key="d.payment_id" class="border-b border-violet-100 last:border-0">
                <td class="py-2 pr-3 font-mono tabular-nums text-violet-700">{{ d.time }}</td>
                <td class="py-2 pr-3 font-mono tabular-nums text-violet-700">{{ d.receipt_folio }}</td>
                <td class="py-2 pr-3 text-violet-800">{{ d.patient }} · {{ d.services }}</td>
                <td class="py-2 pr-3 text-xs text-violet-700">{{ d.tenders.map((t) => t.label).join(' + ') }} · {{ d.cashier }}</td>
                <td class="py-2 pr-3 text-right font-mono tabular-nums text-violet-800">{{ money(d.total) }}</td>
                <td class="no-print py-2 text-right">
                  <Button v-if="canEdit(d)" variant="ghost" size="sm" @click="abrirEdicion(d)"><Pencil class="h-3.5 w-3.5" /></Button>
                  <Button v-if="canCancel(d)" variant="ghost" size="sm" title="Cancelar cobro" @click="abrirCancelacion(d)"><Ban class="h-3.5 w-3.5" /></Button>
                </td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>

      <!-- Cancelados: no cuentan en ningún total; su estudio volvió a pendientes -->
      <Card v-if="(report.cancelled || []).length" class="border-rose-200">
        <CardHeader>
          <CardTitle class="flex items-center gap-2 text-rose-700">
            <Ban class="h-4 w-4" /> Cancelados (no cuentan en el corte) · {{ totals.cancelled_count }} · {{ money(totals.cancelled_total) }}
          </CardTitle>
        </CardHeader>
        <CardContent class="overflow-x-auto pt-3">
          <table class="w-full text-sm">
            <tbody>
              <tr v-for="d in report.cancelled" :key="d.payment_id" class="border-b border-rose-100 align-top last:border-0">
                <td class="py-2 pr-3 font-mono tabular-nums text-muted-foreground">{{ d.time }}</td>
                <td class="py-2 pr-3 font-mono tabular-nums">{{ d.receipt_folio }}</td>
                <td class="py-2 pr-3">
                  <div class="font-medium text-foreground">{{ d.patient }}</div>
                  <div class="text-xs text-muted-foreground">{{ d.services }} · {{ d.cashier }}</div>
                </td>
                <td class="py-2 pr-3 text-xs">
                  <div class="text-foreground">Motivo: {{ d.cancel_reason }}</div>
                  <div class="text-muted-foreground">Canceló {{ d.cancelled_by ?? '—' }} · autorizó {{ d.cancel_authorized_by ?? '—' }} · {{ d.cancelled_at }}</div>
                </td>
                <td class="py-2 pr-3 text-right font-mono tabular-nums text-muted-foreground line-through">{{ money(d.total) }}</td>
                <td class="no-print py-2 text-right">
                  <Button variant="ghost" size="sm" title="Recibo" @click="verRecibo(d.payment_id)"><ReceiptText class="h-3.5 w-3.5" /></Button>
                </td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>

      <!-- Corte maestro: por cajero y por unidad -->
      <div v-if="esMaestro" class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader><CardTitle>Por cajero</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2">Cajero</th><th class="pb-2 text-right">Caja</th><th class="pb-2 text-right">Banco</th>
                  <th class="pb-2 text-right">No cobrado</th><th class="pb-2 text-right">Pagados</th><th class="pb-2 pl-3">Corte</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="c in report.cuts || []" :key="c.user_id + c.date" class="border-b border-border/60 last:border-0">
                  <td class="py-2">{{ c.cashier }}</td>
                  <td class="py-2 text-right font-mono tabular-nums">{{ money((report.byCashier || []).find((x) => x.user_id === c.user_id)?.caja) }}</td>
                  <td class="py-2 text-right font-mono tabular-nums">{{ money((report.byCashier || []).find((x) => x.user_id === c.user_id)?.banco) }}</td>
                  <td class="py-2 text-right font-mono tabular-nums">{{ money((report.byCashier || []).find((x) => x.user_id === c.user_id)?.no_cobrado) }}</td>
                  <td class="py-2 text-right font-mono font-medium tabular-nums">{{ money(c.pagados) }}</td>
                  <td class="py-2 pl-3">
                    <Badge v-if="c.closed" tone="emerald">Cerrado</Badge>
                    <Badge v-else tone="amber">Abierto</Badge>
                  </td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
        <Card>
          <CardHeader><CardTitle>Por unidad</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2">Unidad</th><th class="pb-2 text-right">Cobrado</th><th class="pb-2 text-right">No cobrado</th><th class="pb-2 text-right">Pagados</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="b in report.byBranch || []" :key="b.branch" class="border-b border-border/60 last:border-0">
                  <td class="py-2">{{ b.branch }}</td>
                  <td class="py-2 text-right font-mono tabular-nums">{{ money(b.cobrado) }}</td>
                  <td class="py-2 text-right font-mono tabular-nums">{{ money(b.no_cobrado) }}</td>
                  <td class="py-2 text-right font-mono font-medium tabular-nums">{{ money(b.pagados) }}</td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </div>

      <!-- Pendientes de pago (sin cancelados ni agendados) -->
      <Card>
        <CardHeader><CardTitle>Pendientes de pago</CardTitle></CardHeader>
        <CardContent class="pt-3">
          <table class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                <th class="pb-2">Paciente</th><th class="pb-2">Servicios</th><th class="pb-2">Unidad</th><th class="pb-2">Dependencia</th><th class="pb-2 text-right">Monto c/IVA</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="p in report.pending || []" :key="p.study_id" class="border-b border-border/60 last:border-0">
                <td class="py-2">{{ p.patient }}</td><td class="py-2 text-xs text-muted-foreground">{{ p.services }}</td>
                <td class="py-2">{{ p.branch }}</td><td class="py-2">{{ p.payer }}</td>
                <td class="py-2 text-right font-mono tabular-nums">{{ money(p.total) }}</td>
              </tr>
              <tr v-if="!(report.pending || []).length">
                <td colspan="5" class="py-4 text-center text-xs text-muted-foreground">{{ term('corte.sin_pendientes', 'Sin estudios pendientes de pago.') }}</td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>

      <!-- Bitácora de cambios en los cobros del corte -->
      <Card v-if="(report.changes || []).length">
        <CardHeader><CardTitle class="flex items-center gap-2"><History class="h-4 w-4" /> Bitácora de cambios</CardTitle></CardHeader>
        <CardContent class="pt-3">
          <table class="w-full text-sm">
            <thead>
              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                <th class="pb-2">Cuándo</th><th class="pb-2">Quién</th><th class="pb-2">Cobro</th><th class="pb-2">Campo</th>
                <th class="pb-2">Antes</th><th class="pb-2">Después</th><th class="pb-2">Motivo</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="c in report.changes" :key="c.id" class="border-b border-border/60 last:border-0">
                <td class="py-2 font-mono text-xs tabular-nums">{{ c.at }}</td>
                <td class="py-2">{{ c.user }}</td>
                <td class="py-2 font-mono tabular-nums">{{ c.payment_id ? '#' + c.payment_id : 'Corte' }}</td>
                <td class="py-2">{{ c.field }} <Badge v-if="c.after_close" tone="rose" class="ml-1">tras el cierre</Badge></td>
                <td class="py-2 text-muted-foreground">{{ c.old ?? '—' }}</td>
                <td class="py-2">{{ c.new ?? '—' }}</td>
                <td class="py-2 text-xs text-muted-foreground">{{ c.reason ?? '—' }}</td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>

    <!-- Corregir cobro -->
    <Dialog v-model:open="editOpen" variant="modal" title="Corregir cobro" content-class="max-w-[560px]">
      <div v-if="editRow" class="flex min-h-0 flex-col">
        <div class="shrink-0 border-b border-border px-5 py-4">
          <h2 class="text-base font-semibold text-foreground">Corregir cobro · nota {{ editRow.receipt_folio }}</h2>
          <p class="text-xs text-muted-foreground">{{ editRow.patient }} · {{ money(editRow.total) }}. Los montos no se modifican; cada cambio queda en la bitácora.</p>
        </div>
        <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
          <div v-if="editRow.cut_closed" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            Este cobro pertenece a un corte cerrado: el cambio se registra como posterior al cierre.
          </div>
          <div class="grid grid-cols-2 gap-3">
            <div>
              <Label for="e-folio" class="mb-1 block text-xs">Folio de factura</Label>
              <Input id="e-folio" v-model="editForm.billing_folio" />
            </div>
            <div>
              <Label for="e-intent" class="mb-1 block text-xs">Intención de factura</Label>
              <Select id="e-intent" v-model="editForm.invoice_intent">
                <option value="">Sin factura</option>
                <option value="PG">Público en general (PG)</option>
                <option value="CD">Con datos fiscales (CD)</option>
              </Select>
            </div>
          </div>
          <div v-for="t in editForm.tenders" :key="t.id" class="space-y-2 rounded-md border border-border p-3">
            <div class="flex items-center gap-2">
              <Select v-model="t.method" class="flex-1" :disabled="t.method === 'puntos'">
                <option v-if="t.method === 'puntos'" value="puntos">Puntos (canje)</option>
                <option v-for="m in selectable" :key="m.value" :value="m.value">{{ m.label }}</option>
              </Select>
              <span class="w-28 text-right font-mono text-sm tabular-nums">{{ money(t.amount) }}</span>
            </div>
            <div v-if="capturesCard(t.method)" class="grid grid-cols-2 gap-2">
              <Input v-model="t.card_last4" maxlength="4" inputmode="numeric" placeholder="Últimos 4 (opcional)" class="font-mono" />
              <Input v-model="t.card_bank" placeholder="Banco (opcional)" />
            </div>
            <Input v-if="capturesReference(t.method)" v-model="t.reference" placeholder="Referencia (opcional)" class="font-mono" />
            <div v-if="editForm.tenders.length > 1" class="rounded-md bg-muted/40 px-2.5 py-2">
              <div class="mb-1 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Ampara</div>
              <label v-for="line in editRow.service_lines" :key="line.key" class="flex items-center gap-2 py-0.5 text-xs">
                <input v-model="t.covers" type="checkbox" :value="line.key" class="h-3.5 w-3.5 rounded border-input accent-[var(--primary)]" />
                {{ line.label }}
              </label>
            </div>
          </div>
          <div>
            <Label for="e-notes" class="mb-1 block text-xs">Notas</Label>
            <Input id="e-notes" v-model="editForm.notes" />
          </div>
          <label v-if="esAdmin" class="flex items-center gap-2 text-xs">
            <input v-model="editForm.is_drill" type="checkbox" class="h-3.5 w-3.5 rounded border-input accent-violet-600" />
            Cobro de simulacro (no cuenta en el corte)
          </label>
          <div>
            <Label for="e-reason" class="mb-1 block text-xs">Motivo del cambio{{ editRow.cut_closed ? ' *' : '' }}</Label>
            <Input id="e-reason" v-model="editForm.reason" :placeholder="editRow.cut_closed ? 'Obligatorio: el corte está cerrado' : 'Opcional'" />
          </div>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" @click="editOpen = false">Cancelar</Button>
          <Button :disabled="savingEdit || (editRow.cut_closed && !editForm.reason)" @click="guardarEdicion">
            {{ savingEdit ? 'Guardando…' : 'Guardar corrección' }}
          </Button>
        </div>
      </div>
    </Dialog>

    <!-- Cancelar cobro -->
    <Dialog v-model:open="cancelOpen" variant="modal" title="Cancelar cobro" content-class="max-w-[480px]">
      <div v-if="cancelRow" class="flex min-h-0 flex-col">
        <div class="shrink-0 border-b border-border px-5 py-4">
          <h2 class="text-base font-semibold text-foreground">Cancelar cobro · nota {{ cancelRow.receipt_folio }}</h2>
          <p class="text-xs text-muted-foreground">
            {{ cancelRow.patient }} · {{ money(cancelRow.total) }}. El cobro no se borra: queda cancelado en la bitácora,
            sale del corte y {{ term('corte.sus_estudios', 'sus estudios') }} vuelven a pendientes de pago.
          </p>
        </div>
        <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
          <div v-if="cancelRow.cut_closed" class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            Este cobro pertenece a un corte cerrado: la cancelación se registra como posterior al cierre.
          </div>
          <div>
            <Label for="x-reason" class="mb-1 block text-xs">Motivo *</Label>
            <Textarea id="x-reason" v-model="cancelForm.reason" rows="3" placeholder="Por qué se cancela (obligatorio)" />
          </div>
          <div v-if="cancelNeedsPin">
            <Label for="x-pin" class="mb-1 block text-xs">PIN del supervisor de caja *</Label>
            <Input id="x-pin" v-model="cancelForm.supervisor_pin" type="password" inputmode="numeric" autocomplete="off" maxlength="10" class="w-40 font-mono" />
            <p class="mt-1 text-[11px] text-muted-foreground">Un Administrador o Administrativo autoriza la cancelación con su PIN.</p>
          </div>
          <div v-if="cancelError" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ cancelError }}</div>
        </div>
        <div class="flex shrink-0 justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="secondary" @click="cancelOpen = false">Volver</Button>
          <Button
            variant="destructive"
            :disabled="cancelling || cancelForm.reason.trim().length < 5 || (cancelNeedsPin && !cancelForm.supervisor_pin)"
            @click="confirmarCancelacion"
          >
            {{ cancelling ? 'Cancelando…' : 'Cancelar cobro' }}
          </Button>
        </div>
      </div>
    </Dialog>
  </AppLayout>
</template>

<style>
@media print {
  .app-shell > aside, .app-shell header, .no-print { display: none !important; }
  .corte-doc { max-width: none; }
  @page { size: landscape; margin: 8mm; }
}
</style>
