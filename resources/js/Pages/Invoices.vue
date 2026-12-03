<script setup>
import { ref, reactive, computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  ReceiptText, Layers, Search, FileDown, FileCode2, Ban, X, Building2, CheckCircle2, AlertCircle, Globe,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import ClienteSelector from '@/Components/Facturacion/ClienteSelector.vue';
import { promptDialog } from '@/composables/useDialogs';

const page = usePage();
const props = defineProps({
  invoices: { type: Object, default: () => ({ data: [] }) },
  filters: { type: Object, default: () => ({}) },
  payers: { type: Array, default: () => [] },
  paymentMethods: { type: Array, default: () => [] },
  regimes: { type: Array, default: () => [] },
  cfdiUses: { type: Array, default: () => [] },
  cancelMotives: { type: Array, default: () => [] },
});

const { can: vcan } = useCaps();

function money(v) {
  return '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
const statusTone = { stamped: 'emerald', canceled: 'rose', error: 'amber', draft: 'slate' };
const statusLabel = { stamped: 'Timbrada', canceled: 'Cancelada', error: 'Error', draft: 'Borrador' };

// ---- Modal concentradora ----
const showConc = ref(false);
const conc = reactive({ payer_id: null, start_date: '', end_date: '', payment_method: 'transferencia', notes: '' });
const pending = ref([]);
const selected = ref(new Set());
const loadingPending = ref(false);
const clientSel = ref(null);
const submitting = ref(false);

const selectedTotal = computed(() =>
  pending.value.filter((s) => selected.value.has(s.id)).reduce((a, s) => a + Number(s.amount), 0));

function openConc() {
  showConc.value = true;
  conc.payer_id = null; pending.value = []; selected.value = new Set(); clientSel.value = null;
}

async function loadPending() {
  if (!conc.payer_id) return;
  loadingPending.value = true;
  try {
    const params = new URLSearchParams({ payer_id: conc.payer_id });
    if (conc.start_date) params.set('start_date', conc.start_date);
    if (conc.end_date) params.set('end_date', conc.end_date);
    const r = await fetch(`/facturas/concentradora/pendientes?${params}`, { headers: { Accept: 'application/json' } });
    const data = await r.json();
    pending.value = data.studies || [];
    selected.value = new Set();
  } finally { loadingPending.value = false; }
}

function toggle(id) {
  const s = new Set(selected.value);
  s.has(id) ? s.delete(id) : s.add(id);
  selected.value = s;
}
function toggleAll() {
  selected.value = selected.value.size === pending.value.length ? new Set() : new Set(pending.value.map((s) => s.id));
}

function submitConc() {
  if (!selected.value.size || !clientSel.value) return;
  submitting.value = true;
  router.post('/facturas/concentradora', {
    payer_id: conc.payer_id,
    study_ids: [...selected.value],
    payment_method: conc.payment_method,
    notes: conc.notes,
    ...clientSel.value,
  }, {
    preserveScroll: true,
    onFinish: () => { submitting.value = false; },
    onSuccess: () => { showConc.value = false; },
  });
}

async function cancelInvoice(inv) {
  const motive = await promptDialog({
    title: 'Cancelar factura',
    message: '01 Con errores con relación · 02 Con errores sin relación · 03 No se llevó a cabo la operación · 04 Nominativa relacionada en una global.',
    label: 'Motivo de cancelación SAT (01-04)', value: '02', required: true, inputmode: 'numeric',
    confirmText: 'Cancelar factura', cancelText: 'Volver', tone: 'destructive',
    validate: (v) => (/^0[1-4]$/.test(v.trim()) ? null : 'Escriba 01, 02, 03 o 04.'),
  });
  if (!motive) return;
  router.post(`/facturas/${inv.id}/cancelar`, { motive: motive.trim() }, { preserveScroll: true });
}

// ---- Modal factura global (Público en General) ----
const branches = computed(() => page.props.catalogs?.branches || page.props.branches || []);
const showGlobal = ref(false);
const glob = reactive({ date: new Date().toISOString().slice(0, 10), branch_id: null });
const globPending = ref([]);
const globSelected = ref(new Set());
const loadingGlob = ref(false);
const submittingGlob = ref(false);

const globTotal = computed(() =>
  globPending.value.filter((p) => globSelected.value.has(p.id)).reduce((a, p) => a + Number(p.total), 0));

function openGlobal() {
  showGlobal.value = true;
  globPending.value = []; globSelected.value = new Set();
  loadGlobPending();
}
async function loadGlobPending() {
  loadingGlob.value = true;
  try {
    const params = new URLSearchParams({ date: glob.date });
    if (glob.branch_id) params.set('branch_id', glob.branch_id);
    const r = await fetch(`/facturas/global/pendientes?${params}`, { headers: { Accept: 'application/json' } });
    const data = await r.json();
    globPending.value = data.payments || [];
    globSelected.value = new Set(globPending.value.map((p) => p.id)); // todos por defecto
  } finally { loadingGlob.value = false; }
}
function toggleGlob(id) {
  const s = new Set(globSelected.value);
  s.has(id) ? s.delete(id) : s.add(id);
  globSelected.value = s;
}
function toggleAllGlob() {
  globSelected.value = globSelected.value.size === globPending.value.length ? new Set() : new Set(globPending.value.map((p) => p.id));
}
function submitGlobal() {
  if (!globSelected.value.size) return;
  submittingGlob.value = true;
  router.post('/facturas/global', {
    payment_ids: [...globSelected.value],
    date: glob.date,
  }, {
    preserveScroll: true,
    onFinish: () => { submittingGlob.value = false; },
    onSuccess: () => { showGlobal.value = false; },
  });
}
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Encabezado -->
      <div class="flex items-center justify-between">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <ReceiptText class="h-[18px] w-[18px] text-primary" /> Facturación CFDI
        </h2>
        <div v-if="vcan('menu.facturacion', 'crear')" class="flex items-center gap-2">
          <Button variant="secondary" @click="openGlobal">
            <Globe class="h-4 w-4" /> Factura global PG
          </Button>
          <Button variant="primary" @click="openConc">
            <Layers class="h-4 w-4" /> Factura concentradora
          </Button>
        </div>
      </div>

      <!-- Flash -->
      <div v-if="page.props.flash?.success" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash.success }}
      </div>
      <div v-if="page.props.errors?.factura" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
        <AlertCircle class="h-4 w-4" /> {{ page.props.errors.factura }}
      </div>

      <!-- Listado de facturas -->
      <Card class="cr-rise">
        <CardHeader><CardTitle>Facturas emitidas</CardTitle></CardHeader>
        <CardContent class="pt-3">
          <table class="w-full">
            <thead>
              <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                <th class="pb-2 font-medium">Folio fiscal</th>
                <th class="pb-2 font-medium">Tipo</th>
                <th class="pb-2 font-medium">Cliente</th>
                <th class="pb-2 text-right font-medium">Total</th>
                <th class="pb-2 text-center font-medium">Estatus</th>
                <th class="pb-2 text-right font-medium">Acciones</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="inv in invoices.data" :key="inv.id" class="border-b border-border/60 last:border-0 hover:bg-muted/60">
                <td class="py-2 font-mono text-xs text-muted-foreground">{{ inv.uuid || '—' }}</td>
                <td class="py-2 text-sm">
                  <Badge :tone="inv.type === 'concentradora' ? 'teal' : inv.type === 'global' ? 'amber' : 'neutral'">
                    {{ inv.type === 'concentradora' ? 'Concentradora' : inv.type === 'global' ? 'Global PG' : 'Normal' }}
                  </Badge>
                </td>
                <td class="py-2 text-sm text-foreground">{{ inv.client?.legal_name }}</td>
                <td class="py-2 text-right font-mono text-sm font-medium tabular-nums">{{ money(inv.total) }}</td>
                <td class="py-2 text-center"><Badge :tone="statusTone[inv.status]">{{ statusLabel[inv.status] }}</Badge></td>
                <td class="py-2">
                  <div class="flex items-center justify-end gap-1">
                    <a v-if="inv.status === 'stamped'" :href="`/facturas/${inv.id}/pdf`" class="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="PDF"><FileDown class="h-4 w-4" /></a>
                    <a v-if="inv.status === 'stamped'" :href="`/facturas/${inv.id}/xml`" class="rounded p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" title="XML"><FileCode2 class="h-4 w-4" /></a>
                    <button v-if="inv.status === 'stamped'" @click="cancelInvoice(inv)" class="rounded p-1.5 text-rose-500 hover:bg-rose-50" title="Cancelar"><Ban class="h-4 w-4" /></button>
                  </div>
                </td>
              </tr>
              <tr v-if="!invoices.data?.length">
                <td colspan="6" class="py-8 text-center text-xs text-muted-foreground">Aún no hay facturas emitidas.</td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>

    <!-- ================= MODAL CONCENTRADORA ================= -->
    <div v-if="showConc" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4">
      <div class="my-8 w-full max-w-3xl rounded-xl border border-border bg-card shadow-xl">
        <div class="flex items-center justify-between border-b border-border px-5 py-3">
          <h3 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Layers class="h-[18px] w-[18px] text-primary" /> Factura concentradora (dependencia)
          </h3>
          <button @click="showConc = false" class="text-muted-foreground hover:text-foreground"><X class="h-5 w-5" /></button>
        </div>

        <div class="space-y-4 p-5">
          <!-- Filtros -->
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
            <label class="block sm:col-span-2">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Dependencia</span>
              <select v-model="conc.payer_id" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option :value="null">Selecciona…</option>
                <option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}</option>
              </select>
            </label>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Desde</span>
              <input v-model="conc.start_date" type="date" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            </label>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Hasta</span>
              <input v-model="conc.end_date" type="date" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            </label>
          </div>
          <Button variant="secondary" size="sm" :disabled="!conc.payer_id || loadingPending" @click="loadPending">
            <Search class="h-4 w-4" /> {{ loadingPending ? 'Buscando…' : 'Buscar estudios pendientes' }}
          </Button>

          <!-- Estudios pendientes -->
          <div v-if="pending.length" class="rounded-md border border-border">
            <div class="max-h-56 overflow-auto">
              <table class="w-full text-sm">
                <thead class="sticky top-0 bg-muted/80">
                  <tr class="text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="px-3 py-2"><input type="checkbox" :checked="selected.size === pending.length" @change="toggleAll" /></th>
                    <th class="px-3 py-2">Fecha</th>
                    <th class="px-3 py-2">Paciente</th>
                    <th class="px-3 py-2">Servicios</th>
                    <th class="px-3 py-2 text-right">Importe</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="s in pending" :key="s.id" class="border-t border-border/60 hover:bg-muted/40">
                    <td class="px-3 py-2"><input type="checkbox" :checked="selected.has(s.id)" @change="toggle(s.id)" /></td>
                    <td class="px-3 py-2 font-mono text-xs text-muted-foreground">{{ s.study_date }}</td>
                    <td class="px-3 py-2 text-foreground">{{ s.patient }}</td>
                    <td class="px-3 py-2 text-xs text-muted-foreground">{{ s.services.join(', ') }}</td>
                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ money(s.amount) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div class="flex items-center justify-between border-t border-border bg-muted/40 px-3 py-2 text-sm">
              <span class="text-muted-foreground">{{ selected.size }} seleccionados</span>
              <span class="font-mono font-semibold tabular-nums">Total c/IVA: {{ money(selectedTotal * 1.16) }}</span>
            </div>
          </div>
          <p v-else-if="conc.payer_id && !loadingPending" class="text-xs text-muted-foreground">
            Sin estudios pendientes para esta dependencia/periodo (o aún no buscas).
          </p>

          <!-- Cliente fiscal + forma de pago -->
          <template v-if="selected.size">
            <div class="border-t border-border pt-4">
              <h4 class="mb-2 flex items-center gap-1 text-sm font-semibold text-foreground"><Building2 class="h-4 w-4 text-primary" /> Cliente fiscal (receptor)</h4>
              <ClienteSelector v-model="clientSel" :regimes="regimes" :cfdi-uses="cfdiUses" :payer-id="conc.payer_id" />
            </div>
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Forma de pago</span>
              <select v-model="conc.payment_method" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option v-for="m in paymentMethods" :key="m.value" :value="m.value">{{ m.label }}</option>
              </select>
            </label>
          </template>
        </div>

        <div class="flex items-center justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="ghost" @click="showConc = false">Cancelar</Button>
          <Button variant="primary" :disabled="!selected.size || !clientSel || submitting" @click="submitConc">
            {{ submitting ? 'Timbrando…' : 'Timbrar concentradora' }}
          </Button>
        </div>
      </div>
    </div>

    <!-- ================= MODAL FACTURA GLOBAL (PÚBLICO EN GENERAL) ================= -->
    <div v-if="showGlobal" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4">
      <div class="my-8 w-full max-w-3xl rounded-xl border border-border bg-card shadow-xl">
        <div class="flex items-center justify-between border-b border-border px-5 py-3">
          <h3 class="flex items-center gap-2 text-base font-semibold text-foreground">
            <Globe class="h-[18px] w-[18px] text-primary" /> Factura global: Público en General
          </h3>
          <button @click="showGlobal = false" class="text-muted-foreground hover:text-foreground"><X class="h-5 w-5" /></button>
        </div>

        <div class="space-y-4 p-5">
          <p class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700">
            Consolida en un solo CFDI los cobros de <strong>público en general</strong> que ya pagaron y <strong>no pidieron factura</strong> (CFDI 4.0, Información Global diaria). Un renglón por concepto, con el paciente.
          </p>
          <!-- Filtros: fecha + sucursal/institución -->
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <label class="block">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Fecha del corte</span>
              <input v-model="glob.date" type="date" @change="loadGlobPending" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            </label>
            <label class="block sm:col-span-2">
              <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Alcance</span>
              <select v-model="glob.branch_id" @change="loadGlobPending" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <option :value="null">Toda la institución</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
            </label>
          </div>

          <!-- Cobros candidatos -->
          <div v-if="loadingGlob" class="py-6 text-center text-xs text-muted-foreground">Buscando cobros…</div>
          <div v-else-if="globPending.length" class="rounded-md border border-border">
            <div class="max-h-56 overflow-auto">
              <table class="w-full text-sm">
                <thead class="sticky top-0 bg-muted/80">
                  <tr class="text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="px-3 py-2"><input type="checkbox" :checked="globSelected.size === globPending.length" @change="toggleAllGlob" /></th>
                    <th class="px-3 py-2">Paciente</th>
                    <th class="px-3 py-2">Servicios</th>
                    <th class="px-3 py-2">Sucursal</th>
                    <th class="px-3 py-2 text-right">Total c/IVA</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="p in globPending" :key="p.id" class="border-t border-border/60 hover:bg-muted/40">
                    <td class="px-3 py-2"><input type="checkbox" :checked="globSelected.has(p.id)" @change="toggleGlob(p.id)" /></td>
                    <td class="px-3 py-2 text-foreground">{{ p.patient }}</td>
                    <td class="px-3 py-2 text-xs text-muted-foreground">{{ p.services.join(', ') }}</td>
                    <td class="px-3 py-2 text-xs text-muted-foreground">{{ p.branch }}</td>
                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ money(p.total) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div class="flex items-center justify-between border-t border-border bg-muted/40 px-3 py-2 text-sm">
              <span class="text-muted-foreground">{{ globSelected.size }} cobro(s) seleccionado(s)</span>
              <span class="font-mono font-semibold tabular-nums">Total a facturar: {{ money(globTotal) }}</span>
            </div>
          </div>
          <p v-else class="text-xs text-muted-foreground">No hay cobros de público general sin facturar para esa fecha / alcance.</p>
        </div>

        <div class="flex items-center justify-end gap-2 border-t border-border px-5 py-3">
          <Button variant="ghost" @click="showGlobal = false">Cancelar</Button>
          <Button variant="primary" :disabled="!globSelected.size || submittingGlob" @click="submitGlobal">
            {{ submittingGlob ? 'Timbrando…' : 'Timbrar factura global' }}
          </Button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
