<script setup>
import { reactive, computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  BarChart3, Building2, Layers, Activity, Search, Download, ScrollText, Wallet, Users, GraduationCap, Handshake, FileText,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import BarReport from '@/charts/BarReport.vue';
import { useTerms } from '@/composables/useTerms';

const page = usePage();
const term = useTerms();

const props = defineProps({
  tipo: { type: String, default: 'directivo' },
  report: { type: Object, default: () => ({}) },
  branches: { type: Array, default: () => [] },
  payers: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  branchLocked: { type: Boolean, default: false },
  // Reportes que no aplican al tipo de centro (config/terminologia.php: en hemodiálisis, modalidad y residentes).
  hiddenReports: { type: Array, default: () => [] },
});

// Tipos de reporte (clave = la que entiende el backend).
const reportTypes = [
  { value: 'directivo', title: 'Directivo', desc: term('reportes.directivo_desc', 'Estudios y cobro por convenio'), icon: Building2 },
  { value: 'modalidad', title: 'Por modalidad', desc: 'Demanda e ingreso por modalidad', icon: Layers },
  { value: 'productividad', title: 'Productividad', desc: term('reportes.productividad_desc', 'Estudios por técnico y radiólogo'), icon: Activity },
  { value: 'sabana', title: 'Sábana', desc: 'Línea por servicio, montos auditables', icon: ScrollText },
  { value: 'corte', title: 'Corte de caja', desc: 'Caja, banco y no cobrado por fecha de cobro', icon: Wallet },
  { value: 'convenio', title: 'Por convenio', desc: 'Lo que se le cobra a cada convenio en el mes', icon: Handshake },
  { value: 'pacientes_clientes', title: 'Pacientes vs Clientes', desc: 'Pacientes atendidos vs clientes facturados', icon: Users },
  { value: 'residentes', title: 'Residentes', desc: 'KPIs educativos del Hospital Escuela', icon: GraduationCap },
].filter((t) => !props.hiddenReports.includes(t.value));

const form = reactive({
  tipo: props.filters.tipo ?? props.tipo,
  branch_id: props.filters.branch_id ?? null,
  start_date: props.filters.start_date ?? '',
  end_date: props.filters.end_date ?? '',
  // Reporte por convenio: convenio y mes (AAAA-MM; el servidor lo convierte en el rango).
  payer_id: props.filters.payer_id ?? null,
  mes: (props.filters.start_date ?? '').slice(0, 7),
  // Vista: por cobrar al convenio (lo que se le factura) o cobrado.
  vista: props.filters.vista ?? 'por_cobrar',
});
const isConvenio = computed(() => form.tipo === 'convenio');

const activeTitle = computed(
  () => reportTypes.find((r) => r.value === props.tipo)?.title ?? 'Reporte',
);

// --- Datos para la gráfica de barras (directivo / modalidad / corte) ---
const chartData = computed(() => {
  if (props.tipo === 'modalidad') {
    return (props.report.rows || []).map((r) => ({ label: r.modality, value: r.amount }));
  }
  if (props.tipo === 'directivo') {
    // Top tipos de estudio por conteo (la gráfica del directivo).
    return (props.report.studyTypeCounts || [])
      .slice(0, 12)
      .map((r) => ({ label: r.study_type, value: r.studies_count }));
  }
  if (props.tipo === 'corte') {
    return (props.report.byMethod || []).map((r) => ({ label: r.method, value: r.total }));
  }
  return [];
});

// La Sábana no lleva gráfica (es un libro línea por línea); las demás sí cuando hay datos.
const showChart = computed(() => props.tipo !== 'productividad' && props.tipo !== 'sabana' && chartData.value.length > 0);
const chartIsMoney = computed(() => props.tipo === 'modalidad' || props.tipo === 'corte');
const chartTitle = computed(() => ({
  modalidad: 'Ingreso cobrado por modalidad',
  corte: 'Cobro por forma de pago',
  directivo: term('reportes.por_tipo', 'Estudios por tipo de estudio'),
}[props.tipo] ?? 'Resumen'));

function money(value) {
  return '$' + Number(value || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function selectType(value) {
  form.tipo = value;
  applyFilters();
}

// Solo los filtros que entiende el tipo vigente (el mes y el convenio, solo el de convenio).
function query() {
  const { payer_id, mes, vista, ...q } = form;
  if (form.tipo === 'convenio') {
    if (mes) q.mes = mes;
    if (payer_id) q.payer_id = payer_id;
    q.vista = vista;
  }
  return q;
}

function selectVista(value) {
  form.vista = value;
  applyFilters();
}
const cobrado = computed(() => props.report.view === 'cobrado');

function applyFilters() {
  router.get('/reports', query(), { preserveState: true, preserveScroll: true });
}

function exportParams() {
  const params = new URLSearchParams();
  Object.entries(query()).forEach(([k, v]) => { if (v !== null && v !== '') params.set(k, v); });
  return params.toString();
}

function exportCSV() {
  window.location.href = `/reports/export?${exportParams()}`;
}

function exportPDF() {
  window.open(`/reports/convenio/pdf?${exportParams()}`, '_blank');
}
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-6">
      <!-- Selector de tipo de reporte -->
      <section>
        <h3 class="mb-3 text-sm font-semibold text-foreground">Tipo de reporte</h3>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <button
            v-for="(t, i) in reportTypes"
            :key="t.value"
            type="button"
            @click="selectType(t.value)"
            :style="{ '--i': i }"
            :class="[
              'cr-stagger group flex items-start gap-3 rounded-lg border bg-card p-4 text-left shadow-[0_1px_2px_rgba(15,23,42,0.04)] transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
              tipo === t.value ? 'border-primary ring-1 ring-primary' : 'border-border hover:border-primary',
            ]"
          >
            <span
              :class="[
                'flex h-10 w-10 shrink-0 items-center justify-center rounded-lg transition-colors',
                tipo === t.value ? 'bg-teal-50 text-primary' : 'bg-muted text-muted-foreground group-hover:bg-teal-50 group-hover:text-primary',
              ]"
            >
              <component :is="t.icon" class="h-5 w-5" />
            </span>
            <span>
              <span class="block text-sm font-medium text-foreground">{{ t.title }}</span>
              <span class="mt-0.5 block text-xs text-muted-foreground">{{ t.desc }}</span>
            </span>
          </button>
        </div>
      </section>

      <!-- Filtros -->
      <Card class="cr-rise">
        <CardContent class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
          <div class="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            <label class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Unidad</span>
              <select
                v-model="form.branch_id"
                :disabled="branchLocked"
                class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:cursor-not-allowed disabled:opacity-60"
              >
                <option :value="null">Todas las unidades</option>
                <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
              </select>
            </label>
            <template v-if="isConvenio">
              <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Convenio</span>
                <select
                  v-model="form.payer_id"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                >
                  <option :value="null">Todos los convenios (sin Público en General)</option>
                  <option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}{{ p.active ? '' : ' (inactivo)' }}</option>
                </select>
              </label>
              <label class="block">
                <span class="mb-1 block text-xs font-medium text-muted-foreground">Mes</span>
                <input
                  v-model="form.mes"
                  type="month"
                  class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                />
              </label>
            </template>
            <label v-if="!isConvenio" class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Desde</span>
              <input
                v-model="form.start_date"
                type="date"
                class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </label>
            <label v-if="!isConvenio" class="block">
              <span class="mb-1 block text-xs font-medium text-muted-foreground">Hasta</span>
              <input
                v-model="form.end_date"
                type="date"
                class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              />
            </label>
          </div>
          <div class="flex items-center gap-2">
            <Button variant="primary" @click="applyFilters">
              <Search class="h-4 w-4" /> Generar
            </Button>
            <Button variant="secondary" @click="exportCSV">
              <Download class="h-4 w-4" /> {{ isConvenio ? 'Excel (CSV)' : 'Exportar CSV' }}
            </Button>
            <Button v-if="isConvenio" variant="secondary" @click="exportPDF">
              <FileText class="h-4 w-4" /> PDF
            </Button>
          </div>
        </CardContent>
      </Card>

      <!-- Encabezado del reporte vigente -->
      <div class="flex items-center justify-between">
        <h2 class="flex items-center gap-2 text-lg font-semibold text-foreground">
          <BarChart3 class="h-[18px] w-[18px] text-primary" />
          Reporte {{ activeTitle }}
        </h2>
        <Badge tone="teal">
          {{ filters.start_date }} a {{ filters.end_date }}
        </Badge>
      </div>

      <!-- Gráfica (directivo / modalidad) -->
      <Card v-if="showChart" class="cr-rise">
        <CardHeader>
          <CardTitle class="flex items-center gap-2">
            <BarChart3 class="h-[18px] w-[18px] text-primary" />
            {{ chartTitle }}
          </CardTitle>
        </CardHeader>
        <CardContent>
          <BarReport :data="chartData" :money="chartIsMoney" />
        </CardContent>
      </Card>

      <!-- ================= DIRECTIVO ================= -->
      <template v-if="tipo === 'directivo'">
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>{{ term('reportes.por_tipo', 'Estudios por tipo de estudio') }}</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">{{ term('reportes.col_tipo', 'Tipo de estudio') }}</th>
                  <th class="pb-2 text-right font-medium">{{ term('reportes.col_estudios', 'Estudios') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.studyTypeCounts" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.study_type }}</td>
                  <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ r.studies_count }}</td>
                </tr>
                <tr v-if="!report.studyTypeCounts?.length">
                  <td colspan="2" class="py-6 text-center text-xs text-muted-foreground">{{ term('reportes.sin_estudios', 'Sin estudios en el periodo') }}</td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Resumen por dependencia / convenio</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Dependencia / Convenio</th>
                  <th class="pb-2 text-right font-medium">Pacientes</th>
                  <th class="pb-2 text-right font-medium">{{ term('reportes.col_estudios', 'Estudios') }}</th>
                  <th class="pb-2 text-right font-medium">Total cobrado</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.payerSummary" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.payer }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.patients_count }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies_count }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total_collected) }}</td>
                </tr>
                <tr v-if="!report.payerSummary?.length">
                  <td colspan="4" class="py-6 text-center text-xs text-muted-foreground">Sin cobranza en el periodo</td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </template>

      <!-- ================= MODALIDAD ================= -->
      <template v-if="tipo === 'modalidad'">
        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Estudios e ingreso por modalidad</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Modalidad</th>
                  <th class="pb-2 text-right font-medium">Estudios</th>
                  <th class="pb-2 text-right font-medium">Monto cobrado (c/IVA)</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.modality }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies_count }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.amount) }}</td>
                </tr>
                <tr v-if="!report.rows?.length">
                  <td colspan="3" class="py-6 text-center text-xs text-muted-foreground">Sin estudios en el periodo</td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </template>

      <!-- ================= PRODUCTIVIDAD ================= -->
      <template v-if="tipo === 'productividad'">
        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
          <Card class="cr-rise">
            <CardHeader>
              <CardTitle>{{ term('reportes.prod_tecnico', 'Productividad por técnico') }}</CardTitle>
            </CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">{{ term('reportes.col_tecnico', 'Técnico') }}</th>
                    <th class="pb-2 text-right font-medium">{{ term('reportes.col_atendidos', 'Estudios atendidos') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.technicians" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                    <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ r.studies_count }}</td>
                  </tr>
                  <tr v-if="!report.technicians?.length">
                    <td colspan="2" class="py-6 text-center text-xs text-muted-foreground">{{ term('reportes.sin_tecnicos', 'Sin estudios asignados a técnicos') }}</td>
                  </tr>
                </tbody>
              </table>
            </CardContent>
          </Card>

          <Card class="cr-rise">
            <CardHeader>
              <CardTitle>{{ term('reportes.prod_radiologo', 'Productividad por radiólogo') }}</CardTitle>
            </CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">{{ term('reportes.col_radiologo', 'Radiólogo') }}</th>
                    <th class="pb-2 text-right font-medium">{{ term('reportes.col_atendidos', 'Estudios atendidos') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.radiologists" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 text-sm font-medium text-foreground">{{ r.name }}</td>
                    <td class="py-2 text-right font-mono text-sm text-foreground tabular-nums">{{ r.studies_count }}</td>
                  </tr>
                  <tr v-if="!report.radiologists?.length">
                    <td colspan="2" class="py-6 text-center text-xs text-muted-foreground">{{ term('reportes.sin_radiologos', 'Sin estudios asignados a radiólogos') }}</td>
                  </tr>
                </tbody>
              </table>
            </CardContent>
          </Card>
        </div>
      </template>

      <!-- ================= SÁBANA ================= -->
      <template v-if="tipo === 'sabana'">
        <!-- Totales auditables -->
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Card v-for="(k, i) in [
            { label: 'Total c/IVA', value: report.totals?.total, tone: 'text-foreground' },
            { label: 'Pagado (caja)', value: report.totals?.paid, tone: 'text-emerald-600' },
            { label: 'Pendiente (por cobrar)', value: report.totals?.pending, tone: 'text-amber-600' },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">{{ money(k.value) }}</div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Sábana: {{ report.totals?.lines || 0 }} líneas · {{ report.totals?.studies || 0 }} estudios</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <div class="max-h-[640px] overflow-auto">
              <table class="w-full">
                <thead class="sticky top-0 bg-card">
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">ID</th>
                    <th class="pb-2 font-medium">Fecha</th>
                    <th class="pb-2 font-medium">Paciente</th>
                    <th class="pb-2 font-medium">Servicio</th>
                    <th class="pb-2 font-medium">Dependencia</th>
                    <th class="pb-2 text-right font-medium">s/IVA</th>
                    <th class="pb-2 text-right font-medium">IVA</th>
                    <th class="pb-2 text-right font-medium">c/IVA</th>
                    <th class="pb-2 text-center font-medium">Pago</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(l, i) in report.lines" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.study_id }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.date }}</td>
                    <td class="py-2 text-sm text-foreground">{{ l.patient }}</td>
                    <td class="py-2 text-sm text-foreground">
                      {{ l.service }}
                      <span v-if="l.mark" class="ml-1 text-xs text-rose-600">· {{ l.mark }}</span>
                    </td>
                    <td class="py-2 text-xs text-muted-foreground">{{ l.payer }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money(l.price_subtotal) }}</td>
                    <td class="py-2 text-right font-mono text-xs text-muted-foreground tabular-nums">{{ money(l.iva) }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(l.price_total) }}</td>
                    <td class="py-2 text-center">
                      <Badge :tone="l.status === 'Pagado' ? 'emerald' : 'amber'">{{ l.status }}</Badge>
                    </td>
                  </tr>
                  <tr v-if="!report.lines?.length">
                    <td colspan="9" class="py-6 text-center text-xs text-muted-foreground">Sin estudios en el periodo</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- ============== PACIENTES vs CLIENTES ============== -->
      <template v-if="tipo === 'pacientes_clientes'">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-4">
          <Card v-for="(k, i) in [
            { label: 'Pacientes atendidos', value: report.summary?.patients_total, money: false },
            { label: 'Clientes facturados', value: report.summary?.clients_total, money: false },
            { label: 'Facturas timbradas', value: report.summary?.invoices_total, money: false },
            { label: 'Total facturado', value: report.summary?.amount_invoiced, money: true },
          ]" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div class="mt-2 font-mono text-2xl font-semibold tabular-nums text-foreground">
                {{ k.money ? money(k.value) : (k.value || 0) }}
              </div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Clientes facturados en el periodo</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Cliente (receptor)</th>
                  <th class="pb-2 font-medium">RFC</th>
                  <th class="pb-2 text-right font-medium">Facturas</th>
                  <th class="pb-2 text-right font-medium">Estudios</th>
                  <th class="pb-2 text-right font-medium">Total facturado</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0 hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ r.client }}</td>
                  <td class="py-2 font-mono text-xs text-muted-foreground">{{ r.tax_id }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.invoices_count }}</td>
                  <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.studies_count }}</td>
                  <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total_invoiced) }}</td>
                </tr>
                <tr v-if="!report.rows?.length">
                  <td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Sin facturas en el periodo</td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>
      </template>

      <!-- ================= CORTE DE CAJA (mismo motor que /corte: CorteService) ================= -->
      <!-- ================= POR CONVENIO ================= -->
      <template v-if="tipo === 'convenio'">
        <!-- Vistas: lo que se le factura al convenio (no cobrado en caja) y lo ya cobrado -->
        <div class="flex gap-2">
          <Button
            v-for="v in [{ value: 'por_cobrar', label: 'Por cobrar al convenio' }, { value: 'cobrado', label: 'Cobrado' }]"
            :key="v.value"
            size="sm"
            :variant="(report.view || 'por_cobrar') === v.value ? 'primary' : 'secondary'"
            @click="selectVista(v.value)"
          >{{ v.label }}</Button>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <Card v-for="(k, i) in (cobrado ? [
            { label: 'Total cobrado', value: report.totals?.collected, tone: 'text-primary' },
            { label: 'Cobrado al paciente (caja)', value: report.totals?.patient_paid, tone: 'text-foreground' },
            { label: 'Cobrado al convenio (concentradora)', value: report.totals?.convenio_paid, tone: 'text-foreground' },
            { label: 'Facturado', value: report.totals?.invoiced, tone: 'text-muted-foreground' },
          ] : [
            { label: 'Por cobrar al convenio c/IVA', value: report.totals?.due, tone: 'text-primary' },
            { label: 'Subtotal s/IVA · IVA', value: report.totals?.due_subtotal, extra: report.totals?.due_iva, tone: 'text-foreground' },
            { label: 'Sin cobro', value: report.totals?.pending, tone: 'text-amber-600' },
            { label: 'Crédito convenio (caja)', value: report.totals?.credit, tone: 'text-foreground' },
          ])" :key="i" :style="{ '--i': i }" class="cr-stagger">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ k.label }}</div>
              <div :class="['mt-2 font-mono text-2xl font-semibold tabular-nums', k.tone]">
                {{ money(k.value) }}<span v-if="k.extra !== undefined" class="ml-2 text-sm text-muted-foreground">{{ money(k.extra) }}</span>
              </div>
            </CardContent>
          </Card>
        </div>

        <Card class="cr-rise">
          <CardHeader><CardTitle>Por convenio</CardTitle></CardHeader>
          <CardContent class="overflow-x-auto pt-3">
            <table class="w-full">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="pb-2 font-medium">Convenio</th>
                  <th class="pb-2 text-right font-medium">Estudios</th>
                  <template v-if="cobrado">
                    <th class="pb-2 text-right font-medium">Paciente</th>
                    <th class="pb-2 text-right font-medium">Convenio</th>
                    <th class="pb-2 text-right font-medium">Total cobrado</th>
                  </template>
                  <template v-else>
                    <th class="pb-2 text-right font-medium">s/IVA</th>
                    <th class="pb-2 text-right font-medium">IVA</th>
                    <th class="pb-2 text-right font-medium">Por cobrar c/IVA</th>
                    <th class="pb-2 text-right font-medium">Sin cobro</th>
                  </template>
                  <th class="pb-2 text-right font-medium">Facturado</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="p in report.byPayer || []" :key="p.payer" class="border-b border-border/60 last:border-0 hover:bg-muted/60">
                  <td class="py-2 text-sm font-medium text-foreground">{{ p.payer }}</td>
                  <td class="py-2 text-right font-mono text-sm tabular-nums">{{ p.studies }}</td>
                  <template v-if="cobrado">
                    <td class="py-2 text-right font-mono text-sm tabular-nums">{{ money(p.patient_paid) }}</td>
                    <td class="py-2 text-right font-mono text-sm tabular-nums">{{ money(p.convenio_paid) }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium tabular-nums text-foreground">{{ money(p.collected) }}</td>
                  </template>
                  <template v-else>
                    <td class="py-2 text-right font-mono text-sm tabular-nums text-muted-foreground">{{ money(p.due_subtotal) }}</td>
                    <td class="py-2 text-right font-mono text-xs tabular-nums text-muted-foreground">{{ money(p.due_iva) }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium tabular-nums text-foreground">{{ money(p.due) }}</td>
                    <td class="py-2 text-right font-mono text-sm tabular-nums text-amber-600">{{ money(p.pending) }}</td>
                  </template>
                  <td class="py-2 text-right font-mono text-sm tabular-nums text-muted-foreground">{{ money(p.invoiced) }}</td>
                </tr>
                <tr v-if="!(report.byPayer || []).length">
                  <td colspan="7" class="py-6 text-center text-xs text-muted-foreground">
                    {{ cobrado ? 'Nada cobrado de estudios del convenio en el periodo' : 'Nada por cobrar al convenio en el periodo' }}
                  </td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>

        <Card class="cr-rise">
          <CardHeader>
            <CardTitle>Detalle: {{ report.totals?.lines || 0 }} servicios · {{ report.totals?.studies || 0 }} estudios</CardTitle>
          </CardHeader>
          <CardContent class="pt-3">
            <div class="max-h-[640px] overflow-auto">
              <table class="w-full">
                <thead class="sticky top-0 bg-card">
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Fecha</th>
                    <th class="pb-2 font-medium">Estudio</th>
                    <th class="pb-2 font-medium">Paciente</th>
                    <th class="pb-2 font-medium">Servicio</th>
                    <th v-if="!filters.payer_id" class="pb-2 font-medium">Convenio</th>
                    <th class="pb-2 font-medium">Orden médica</th>
                    <th class="pb-2 text-right font-medium">Precio c/IVA</th>
                    <th class="pb-2 text-right font-medium">{{ cobrado ? 'Cobrado' : 'Por cobrar' }}</th>
                    <th class="pb-2 text-center font-medium">Cobro</th>
                    <th class="pb-2 font-medium">Factura</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(l, i) in report.lines" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.date }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground tabular-nums">{{ l.study_id }}</td>
                    <td class="py-2 text-sm text-foreground">{{ l.patient }}</td>
                    <td class="py-2 text-sm text-foreground">{{ l.service }}<div class="text-xs text-muted-foreground">{{ l.status }}</div></td>
                    <td v-if="!filters.payer_id" class="py-2 text-xs text-muted-foreground">{{ l.payer }}</td>
                    <td class="py-2 font-mono text-xs text-muted-foreground">
                      {{ l.order_folio || '—' }}<span v-if="l.order_date"> · {{ l.order_date }}</span>
                    </td>
                    <td class="py-2 text-right font-mono text-sm tabular-nums text-muted-foreground">{{ money(l.total) }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium tabular-nums text-foreground">{{ money(cobrado ? l.collected : l.due) }}</td>
                    <td class="py-2 text-center">
                      <Badge :tone="{ pendiente: 'amber', credito: 'teal', concentradora: 'emerald', pagado: 'neutral' }[l.cobro]">{{ l.cobro_label }}</Badge>
                    </td>
                    <td class="py-2 font-mono text-xs text-muted-foreground">{{ l.invoice || '—' }}</td>
                  </tr>
                  <tr v-if="!report.lines?.length">
                    <td colspan="10" class="py-6 text-center text-xs text-muted-foreground">Sin servicios en esta vista</td>
                  </tr>
                </tbody>
              </table>
            </div>
          </CardContent>
        </Card>
      </template>

      <template v-if="tipo === 'corte'">
        <Card class="cr-rise">
          <CardContent class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Pagados en el periodo (por fecha de cobro)</div>
              <div class="mt-1 font-mono text-2xl font-semibold text-foreground tabular-nums">{{ money(report.totals?.total) }}</div>
            </div>
            <div class="flex items-center gap-2 text-sm text-muted-foreground">
              {{ report.totals?.count || 0 }} cobros
              <Badge v-if="report.totals?.cuadra" tone="emerald">cuadra</Badge>
              <Badge v-else tone="rose">No cuadra · {{ money(report.totals?.diferencia) }}</Badge>
            </div>
          </CardContent>
        </Card>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-4">
          <Card v-for="key in ['caja', 'banco', 'no_cobrado']" :key="key" class="cr-rise">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">{{ report.blocks?.[key]?.label }}</div>
              <div class="mt-1 font-mono text-xl font-semibold text-foreground tabular-nums">{{ money(report.blocks?.[key]?.total) }}</div>
              <div v-for="r in report.blocks?.[key]?.rows || []" :key="r.method" class="mt-1 flex justify-between text-xs text-muted-foreground">
                <span>{{ r.label }}</span><span class="font-mono tabular-nums">{{ money(r.total) }}</span>
              </div>
            </CardContent>
          </Card>
          <Card class="cr-rise">
            <CardContent>
              <div class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Cobrado (caja + banco)</div>
              <div class="mt-1 font-mono text-xl font-semibold text-primary tabular-nums">{{ money(report.totals?.cobrado) }}</div>
              <div class="mt-2 space-y-1 text-xs text-muted-foreground">
                <div class="flex justify-between"><span>Facturado</span><span class="font-mono tabular-nums">{{ money(report.billing?.facturado?.total) }}</span></div>
                <div class="flex justify-between"><span>Por facturar</span><span class="font-mono tabular-nums">{{ money(report.billing?.por_facturar?.total) }}</span></div>
                <div class="flex justify-between"><span>Revisar</span><span class="font-mono tabular-nums">{{ money(report.billing?.revisar?.total) }}</span></div>
              </div>
            </CardContent>
          </Card>
        </div>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
          <Card class="cr-rise">
            <CardHeader><CardTitle>Por cajero</CardTitle></CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Cajero</th>
                    <th class="pb-2 text-right font-medium">Cobros</th>
                    <th class="pb-2 text-right font-medium">Cobrado</th>
                    <th class="pb-2 text-right font-medium">No cobrado</th>
                    <th class="pb-2 text-right font-medium">Total</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.byCashier" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 text-sm font-medium text-foreground">{{ r.cashier }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.count }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money((r.caja || 0) + (r.banco || 0)) }}</td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ money(r.no_cobrado) }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total) }}</td>
                  </tr>
                  <tr v-if="!report.byCashier?.length">
                    <td colspan="5" class="py-6 text-center text-xs text-muted-foreground">Sin cobros en el periodo</td>
                  </tr>
                </tbody>
              </table>
            </CardContent>
          </Card>

          <Card class="cr-rise">
            <CardHeader><CardTitle>Por forma de pago</CardTitle></CardHeader>
            <CardContent class="pt-3">
              <table class="w-full">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 font-medium">Forma de pago</th>
                    <th class="pb-2 text-right font-medium">Cobros</th>
                    <th class="pb-2 text-right font-medium">Total</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.byMethod" :key="i" class="border-b border-border/60 last:border-0 transition-colors hover:bg-muted/60">
                    <td class="py-2 text-sm font-medium text-foreground">
                      {{ r.method }} <Badge v-if="!r.collected" tone="neutral" class="ml-1">no cobrado</Badge>
                    </td>
                    <td class="py-2 text-right font-mono text-sm text-muted-foreground tabular-nums">{{ r.count }}</td>
                    <td class="py-2 text-right font-mono text-sm font-medium text-foreground tabular-nums">{{ money(r.total) }}</td>
                  </tr>
                  <tr v-if="!report.byMethod?.length">
                    <td colspan="3" class="py-6 text-center text-xs text-muted-foreground">Sin cobros en el periodo</td>
                  </tr>
                </tbody>
              </table>
            </CardContent>
          </Card>
        </div>

        <Card v-if="report.review?.length" class="cr-rise">
          <CardHeader><CardTitle>Revisar ({{ report.review.length }})</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <div v-for="(r, i) in report.review" :key="i" class="flex flex-wrap items-center gap-2 border-b border-border/60 py-2 text-sm last:border-0">
              <Badge tone="rose">{{ r.label }}</Badge>
              <span class="text-xs text-muted-foreground">{{ r.date }} · {{ r.cashier }}</span>
              <span>{{ r.message }}</span>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- ================= RESIDENTES (Hospital Escuela) ================= -->
      <template v-if="tipo === 'residentes'">
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-4">
          <Card class="cr-rise"><CardContent class="py-4">
            <div class="text-xs uppercase tracking-wide text-muted-foreground">Residentes activos</div>
            <div class="mt-1 text-2xl font-semibold text-foreground">{{ report.totals?.residentes ?? 0 }}</div>
          </CardContent></Card>
          <Card class="cr-rise"><CardContent class="py-4">
            <div class="text-xs uppercase tracking-wide text-muted-foreground">Prácticas</div>
            <div class="mt-1 text-2xl font-semibold text-foreground">{{ report.totals?.practicas ?? 0 }}</div>
          </CardContent></Card>
          <Card class="cr-rise"><CardContent class="py-4">
            <div class="text-xs uppercase tracking-wide text-muted-foreground">Calificadas</div>
            <div class="mt-1 text-2xl font-semibold text-foreground">{{ report.totals?.calificadas ?? 0 }}</div>
          </CardContent></Card>
          <Card class="cr-rise"><CardContent class="py-4">
            <div class="text-xs uppercase tracking-wide text-muted-foreground">Promedio global</div>
            <div class="mt-1 text-2xl font-semibold text-foreground">{{ report.totals?.promedio_global ?? '—' }}</div>
          </CardContent></Card>
        </div>

        <Card class="cr-rise">
          <CardHeader><CardTitle>{{ report.title }} · {{ report.period }}</CardTitle></CardHeader>
          <CardContent class="pt-3">
            <div class="overflow-x-auto">
              <table class="w-full text-sm">
                <thead>
                  <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                    <th class="pb-2 pr-2 font-medium">Residente</th>
                    <th class="pb-2 pr-2 font-medium">Grado</th>
                    <th class="pb-2 pr-2 text-right font-medium">Volumen</th>
                    <th class="pb-2 pr-2 text-right font-medium">Calif.</th>
                    <th class="pb-2 pr-2 text-right font-medium">Prom.</th>
                    <th class="pb-2 pr-2 text-right font-medium">Mediana</th>
                    <th class="pb-2 pr-2 text-right font-medium">Distribución</th>
                    <th class="pb-2 pr-2 text-right font-medium">Tasa corr.</th>
                    <th class="pb-2 pr-2 text-right font-medium">Tiempo prom.</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(r, i) in report.rows" :key="i" class="border-b border-border/60 last:border-0 hover:bg-muted/60">
                    <td class="py-2 pr-2 font-medium text-foreground">{{ r.name }}</td>
                    <td class="py-2 pr-2 text-muted-foreground">{{ r.grade_level }}</td>
                    <td class="py-2 pr-2 text-right tabular-nums">{{ r.volume }}</td>
                    <td class="py-2 pr-2 text-right tabular-nums">{{ r.graded }}</td>
                    <td class="py-2 pr-2 text-right font-medium tabular-nums">{{ r.avg ?? '—' }}</td>
                    <td class="py-2 pr-2 text-right tabular-nums">{{ r.median ?? '—' }}</td>
                    <td class="py-2 pr-2 text-right text-xs">
                      <span class="text-emerald-600">{{ r.excelente }}</span> /
                      <span class="text-amber-600">{{ r.aprobado }}</span> /
                      <span class="text-rose-600">{{ r.reprobado }}</span>
                    </td>
                    <td class="py-2 pr-2 text-right tabular-nums">{{ r.correction_rate }}%</td>
                    <td class="py-2 pr-2 text-right tabular-nums">{{ r.avg_minutes !== null ? r.avg_minutes + ' min' : '—' }}</td>
                  </tr>
                  <tr v-if="!report.rows?.length">
                    <td colspan="9" class="py-6 text-center text-xs text-muted-foreground">Sin actividad de residentes en el periodo</td>
                  </tr>
                </tbody>
              </table>
              <p class="mt-2 text-xs text-muted-foreground">Distribución: Excelente (≥90) / Aprobado (60–89) / Reprobado (&lt;60).</p>
            </div>
          </CardContent>
        </Card>
      </template>
    </div>
  </AppLayout>
</template>
