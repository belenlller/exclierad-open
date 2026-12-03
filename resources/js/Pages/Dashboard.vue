<script setup>
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import LineRevenue from '@/charts/LineRevenue.vue';
import BarBranches from '@/charts/BarBranches.vue';
import DonutModalities from '@/charts/DonutModalities.vue';
import BarDays from '@/charts/BarDays.vue';
import ProductivityIndex from '@/Components/Matriz2/ProductivityIndex.vue';
import {
  SlidersHorizontal, X, RotateCcw, ArrowRight, Check,
  ChevronLeft, ChevronRight, CalendarDays,
  FileClock, FileCheck2, FileEdit, PackageCheck, UserCheck, ClipboardList, Banknote,
  CircleDollarSign, CalendarClock, Users, TicketPercent, Ban, AlarmClock, PackageMinus,
  GraduationCap, Star, UserPlus, TrendingUp, PieChart, Building2, Activity, LayoutDashboard, BarChart3,
  ShieldAlert,
} from 'lucide-vue-next';

// Tablero modular. El backend resuelve los widgets activos (usuario → rol → catálogo) y su data.
const props = defineProps({
  catalog: { type: Array, default: () => [] },
  enabled: { type: Array, default: () => [] },
  widgetData: { type: Object, default: () => ({}) },
  isAdmin: { type: Boolean, default: false },
  roleDefaults: { type: Object, default: null },
  roles: { type: Array, default: null },
  filters: { type: Object, default: () => ({}) },
  statuses: { type: Array, default: () => [] },
  // Vencimientos de licencia o aviso COFEPRIS y del aviso de responsable sanitario (solo quien los captura).
  sanitaryAlerts: { type: Array, default: () => [] },
});

const ICONS = {
  FileClock, FileCheck2, FileEdit, PackageCheck, UserCheck, ClipboardList, Banknote,
  CircleDollarSign, CalendarClock, Users, TicketPercent, Ban, AlarmClock, PackageMinus,
  GraduationCap, Star, UserPlus, TrendingUp, PieChart, Building2, Activity, BarChart3,
};
const iconFor = (name) => ICONS[name] || LayoutDashboard;

const byKey = computed(() => Object.fromEntries(props.catalog.map((w) => [w.key, w])));
// Widgets activos: primero los KPIs (números), luego las gráficas, al final las listas.
// Así las gráficas quedan prominentes (no enterradas bajo las listas).
const TYPE_ORDER = { kpi: 0, chart: 1, list: 2 };
const activeWidgets = computed(() => {
  const idx = Object.fromEntries(props.catalog.map((w, i) => [w.key, i]));
  return props.catalog
    .filter((w) => props.enabled.includes(w.key))
    .sort((a, b) => (TYPE_ORDER[a.type] - TYPE_ORDER[b.type]) || (idx[a.key] - idx[b.key]));
});
const sizeClass = (w) => ({ sm: 'sm:col-span-1', md: 'sm:col-span-2', lg: 'sm:col-span-2 lg:col-span-4' }[w.size] || 'sm:col-span-1');

// Insignia de color por KPI (círculo con icono) — da vida al tablero, estilo clásico.
const BADGE = {
  pendientes_interpretar: 'bg-amber-500', interpretados_hoy: 'bg-emerald-500', en_revision: 'bg-sky-500',
  para_entrega: 'bg-violet-500', mis_asignados: 'bg-teal-500',
  estudios_hoy: 'bg-teal-500', recaudacion_hoy: 'bg-emerald-500', por_cobrar: 'bg-amber-500',
  citas_hoy: 'bg-indigo-500', pacientes_total: 'bg-blue-500',
  descuentos_periodo: 'bg-fuchsia-500', cancelados_periodo: 'bg-rose-500', retrasos: 'bg-orange-500',
  materiales_bajo_stock: 'bg-orange-500', residentes_activos: 'bg-cyan-500', practicas_por_calificar: 'bg-purple-500',
};
const badge = (key) => (BADGE[key] || 'bg-primary') + ' text-white';

const money = (n) => '$' + Number(n || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const num = (n) => Number(n || 0).toLocaleString('es-MX');
const statusLabel = (v) => props.statuses.find((s) => s.value === v)?.label ?? '';
const go = (path) => path && router.get(path);

// ── Selector de periodo (semana activa Lun–Vie) ──
// Formatea una fecha local a YYYY-MM-DD sin pasar por UTC (evita el off-by-one de toISOString).
function ymd(d) {
  const y = d.getFullYear(), m = String(d.getMonth() + 1).padStart(2, '0'), day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}
// Lunes de la semana de la fecha dada (semana inicia en lunes).
function mondayOf(date) {
  const x = new Date(date);
  const dow = x.getDay();                 // 0=Dom … 6=Sáb
  x.setDate(x.getDate() + (dow === 0 ? -6 : 1 - dow));
  x.setHours(0, 0, 0, 0);
  return x;
}
function navigatePeriod(startDate, endDate) {
  const params = { start_date: startDate, end_date: endDate };
  if (props.filters.branch_id) params.branch_id = props.filters.branch_id;
  router.get('/dashboard', params, { preserveScroll: true, preserveState: false });
}
// Salta N semanas respecto a la semana mostrada (negativo = atrás).
function shiftWeek(offset) {
  const base = props.filters.start_date ? new Date(props.filters.start_date + 'T00:00:00') : new Date();
  const mon = mondayOf(base);
  mon.setDate(mon.getDate() + offset * 7);
  const fri = new Date(mon); fri.setDate(mon.getDate() + 4);
  navigatePeriod(ymd(mon), ymd(fri));
}
function thisWeek() {
  const mon = mondayOf(new Date());
  const fri = new Date(mon); fri.setDate(mon.getDate() + 4);
  navigatePeriod(ymd(mon), ymd(fri));
}
function thisMonth() {
  const now = new Date();
  navigatePeriod(ymd(new Date(now.getFullYear(), now.getMonth(), 1)), ymd(new Date(now.getFullYear(), now.getMonth() + 1, 0)));
}
// Etiqueta legible del rango mostrado, ej. "22 jun – 26 jun 2026".
const rangeLabel = computed(() => {
  const s = props.filters.start_date, e = props.filters.end_date;
  if (!s || !e) return '';
  const sd = new Date(s + 'T00:00:00'), ed = new Date(e + 'T00:00:00');
  const f = (d, yr) => d.toLocaleDateString('es-MX', { day: '2-digit', month: 'short', ...(yr ? { year: 'numeric' } : {}) });
  return `${f(sd, false)} – ${f(ed, true)}`;
});
// ¿El rango mostrado es exactamente la semana actual Lun–Vie?
const isThisWeek = computed(() => {
  const mon = mondayOf(new Date());
  const fri = new Date(mon); fri.setDate(mon.getDate() + 4);
  return props.filters.start_date === ymd(mon) && props.filters.end_date === ymd(fri);
});

function barPct(serie, count) {
  const max = Math.max(1, ...serie.map((r) => r.count || 0));
  return Math.round(((count || 0) / max) * 100);
}

// ── Personalizar (modal) ──
const showCustomize = ref(false);
const localEnabled = ref([...props.enabled]);
function openCustomize() { localEnabled.value = [...props.enabled]; adminRole.value = props.isAdmin && props.roles?.length ? props.roles[0].value : null; loadAdminRole(); showCustomize.value = true; }
function toggle(key) {
  const i = localEnabled.value.indexOf(key);
  if (i >= 0) localEnabled.value.splice(i, 1); else localEnabled.value.push(key);
}
const saving = ref(false);
function saveCustomize() {
  saving.value = true;
  router.post('/dashboard/widgets', { widgets: localEnabled.value }, {
    preserveScroll: true, onSuccess: () => { showCustomize.value = false; }, onFinish: () => { saving.value = false; },
  });
}
function resetMine() {
  router.post('/dashboard/widgets/reset', {}, { preserveScroll: true, onSuccess: () => { showCustomize.value = false; } });
}

// ── Admin: defaults por rol ──
const adminRole = ref(null);
const adminRoleWidgets = ref([]);
function loadAdminRole() {
  if (!props.isAdmin || adminRole.value == null) return;
  adminRoleWidgets.value = [...(props.roleDefaults?.[adminRole.value] || [])];
}
function toggleAdminRole(key) {
  const i = adminRoleWidgets.value.indexOf(key);
  if (i >= 0) adminRoleWidgets.value.splice(i, 1); else adminRoleWidgets.value.push(key);
}
const savingRole = ref(false);
function saveRoleDefaults() {
  savingRole.value = true;
  router.post('/configuracion/dashboard-defaults', { role: adminRole.value, widgets: adminRoleWidgets.value }, {
    preserveScroll: true, onFinish: () => { savingRole.value = false; },
  });
}

// Catálogo agrupado para el editor.
const grouped = computed(() => {
  const g = {};
  props.catalog.forEach((w) => { (g[w.group] ||= []).push(w); });
  return g;
});
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1400px] space-y-5 p-1">
      <!-- Encabezado -->
      <div class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-primary/10 text-primary">
            <LayoutDashboard class="h-5 w-5" />
          </div>
          <div>
            <h1 class="text-xl font-semibold text-foreground">Tablero</h1>
            <p class="text-sm text-muted-foreground">Tus indicadores · {{ activeWidgets.length }} widgets activos</p>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <!-- Selector de periodo: semana activa Lun–Vie con navegación e indicador -->
          <div class="flex items-center gap-1 rounded-lg border border-border bg-card p-0.5">
            <button type="button" title="Semana anterior"
                    class="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" @click="shiftWeek(-1)">
              <ChevronLeft class="h-4 w-4" />
            </button>
            <div class="flex items-center gap-1.5 px-2 text-sm font-medium text-foreground">
              <CalendarDays class="h-4 w-4 text-primary" />
              <span class="tabular-nums">{{ rangeLabel }}</span>
            </div>
            <button type="button" title="Semana siguiente"
                    class="rounded-md p-1.5 text-muted-foreground hover:bg-muted hover:text-foreground" @click="shiftWeek(1)">
              <ChevronRight class="h-4 w-4" />
            </button>
          </div>
          <Button v-if="!isThisWeek" variant="ghost" size="sm" @click="thisWeek">Esta semana</Button>
          <Button variant="ghost" size="sm" @click="thisMonth">Mes</Button>
          <Button variant="outline" size="sm" @click="openCustomize">
            <SlidersHorizontal class="h-4 w-4" /> Personalizar
          </Button>
        </div>
      </div>

      <!-- Datos sanitarios COFEPRIS por vencer o vencidos (se capturan en Configuración › Empresa) -->
      <div v-for="a in sanitaryAlerts" :key="`${a.branch_id}-${a.field}`"
           :class="['flex flex-wrap items-center justify-between gap-2 rounded-md border px-4 py-2.5 text-sm',
                    a.expired ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-amber-200 bg-amber-50 text-amber-800']">
        <span class="flex items-center gap-2">
          <ShieldAlert class="h-4 w-4 shrink-0" />
          <span><strong>{{ a.branch }}</strong> · {{ a.label }} ({{ a.date }}): {{ a.message }}</span>
        </span>
        <Button variant="ghost" size="sm" @click="go('/configuracion')">Capturar <ArrowRight class="h-4 w-4" /></Button>
      </div>

      <!-- Grid de widgets -->
      <div v-if="activeWidgets.length" class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div v-for="w in activeWidgets" :key="w.key" :class="sizeClass(w)">
          <!-- KPI -->
          <Card v-if="w.type === 'kpi'" :class="['h-full', w.link ? 'cursor-pointer transition-colors hover:border-primary' : '']" @click="go(w.link)">
            <CardContent class="flex h-full flex-col justify-between gap-2 py-4">
              <div class="flex items-start justify-between">
                <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">{{ w.label }}</span>
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full shadow-sm" :class="badge(w.key)">
                  <component :is="iconFor(w.icon)" class="h-[18px] w-[18px]" />
                </span>
              </div>
              <div class="font-mono text-2xl font-semibold tabular-nums text-foreground">
                {{ widgetData[w.key]?.money ? money(widgetData[w.key]?.value) : num(widgetData[w.key]?.value) }}
              </div>
              <p class="text-xs text-muted-foreground">{{ w.desc }}</p>
            </CardContent>
          </Card>

          <!-- LISTA -->
          <Card v-else-if="w.type === 'list'" class="flex h-full flex-col">
            <CardHeader class="flex flex-row items-center justify-between">
              <CardTitle class="flex items-center gap-2 text-sm"><component :is="iconFor(w.icon)" class="h-4 w-4 text-primary" /> {{ w.label }}</CardTitle>
              <Button v-if="w.link" variant="ghost" size="sm" @click="go(w.link)">Ver <ArrowRight class="h-3.5 w-3.5" /></Button>
            </CardHeader>
            <CardContent class="pt-2">
              <div v-if="(widgetData[w.key]?.items || []).length" class="divide-y divide-border/60">
                <button v-for="(it, i) in widgetData[w.key].items" :key="i" type="button"
                        class="flex w-full items-center justify-between gap-2 py-2 text-left text-sm hover:bg-muted/50"
                        @click="go(w.link)">
                  <span class="min-w-0">
                    <span class="block truncate font-medium text-foreground">{{ it.patient || it.name }}</span>
                    <span class="block truncate text-xs text-muted-foreground">
                      <template v-if="it.types">{{ it.types }} · {{ it.date }}</template>
                      <template v-else-if="it.total !== undefined">{{ money(it.total) }} · {{ it.date }}</template>
                      <template v-else-if="it.age != null">{{ it.age }} años</template>
                      <template v-else-if="it.date">{{ it.date }}</template>
                    </span>
                  </span>
                  <span v-if="it.status != null" class="shrink-0 rounded bg-muted px-1.5 py-0.5 text-[10px] text-muted-foreground">{{ statusLabel(it.status) }}</span>
                </button>
              </div>
              <p v-else class="py-6 text-center text-xs text-muted-foreground">Sin registros.</p>
            </CardContent>
          </Card>

          <!-- GRÁFICA -->
          <Card v-else-if="w.type === 'chart'" class="h-full">
            <CardHeader><CardTitle class="flex items-center gap-2 text-sm"><component :is="iconFor(w.icon)" class="h-4 w-4 text-primary" /> {{ w.label }}</CardTitle></CardHeader>
            <CardContent>
              <!-- Matriz 2, renglón 46: índice de productividad configurable. -->
              <ProductivityIndex v-if="w.chart === 'productivity'" :data="widgetData[w.key]" />
              <template v-else-if="w.chart === 'bardays'">
                <BarDays v-if="(widgetData[w.key]?.serie || []).length" :data="widgetData[w.key].serie" />
                <p v-else class="py-10 text-center text-xs text-muted-foreground">Sin estudios en el periodo</p>
              </template>
              <template v-else-if="w.chart === 'line'">
                <LineRevenue v-if="(widgetData[w.key]?.serie || []).length" :data="widgetData[w.key].serie" />
                <p v-else class="py-10 text-center text-xs text-muted-foreground">Sin cobros en el periodo</p>
              </template>
              <template v-else-if="w.chart === 'donut'">
                <DonutModalities v-if="(widgetData[w.key]?.serie || []).length" :data="widgetData[w.key].serie" />
                <p v-else class="py-10 text-center text-xs text-muted-foreground">Sin estudios en el periodo</p>
              </template>
              <template v-else-if="w.chart === 'bar' && w.key === 'recaudacion_unidad'">
                <BarBranches v-if="(widgetData[w.key]?.serie || []).length" :data="widgetData[w.key].serie" />
                <p v-else class="py-10 text-center text-xs text-muted-foreground">Sin datos de unidades</p>
              </template>
              <!-- Barras simples (name→count) para productividad y otros -->
              <template v-else>
                <div v-if="(widgetData[w.key]?.serie || []).length" class="space-y-1.5 py-1">
                  <div v-for="(r, i) in widgetData[w.key].serie" :key="i" class="flex items-center gap-2 text-xs">
                    <span class="w-40 shrink-0 truncate text-foreground">{{ r.name }}</span>
                    <div class="h-3 flex-1 rounded bg-muted">
                      <div class="h-full rounded bg-primary" :style="{ width: barPct(widgetData[w.key].serie, r.count) + '%' }" />
                    </div>
                    <span class="w-8 shrink-0 text-right font-mono tabular-nums text-muted-foreground">{{ r.count }}</span>
                  </div>
                </div>
                <p v-else class="py-10 text-center text-xs text-muted-foreground">Sin datos en el periodo</p>
              </template>
            </CardContent>
          </Card>
        </div>
      </div>

      <Card v-else class="cr-rise">
        <CardContent class="py-10 text-center text-sm text-muted-foreground">
          No tienes widgets activos. Pulsa <strong>Personalizar</strong> para elegir tus indicadores.
        </CardContent>
      </Card>
    </div>

    <!-- MODAL PERSONALIZAR -->
    <div v-if="showCustomize" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4" @click.self="showCustomize = false">
      <div class="my-8 w-full max-w-3xl rounded-lg border border-border bg-card shadow-xl">
        <div class="flex items-center justify-between border-b border-border px-5 py-3">
          <h3 class="text-sm font-semibold text-foreground">Personalizar tablero</h3>
          <button type="button" class="rounded-md p-1 text-muted-foreground hover:bg-muted" @click="showCustomize = false"><X class="h-4 w-4" /></button>
        </div>

        <div class="max-h-[70vh] space-y-5 overflow-y-auto px-5 py-4">
          <p class="text-xs text-muted-foreground">Elige los indicadores que quieres ver. Tu selección es personal; puedes restablecerla al default de tu rol.</p>
          <div v-for="(items, group) in grouped" :key="group">
            <p class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-muted-foreground">{{ group }}</p>
            <div class="grid gap-1.5 sm:grid-cols-2">
              <button v-for="w in items" :key="w.key" type="button"
                      class="flex items-start gap-2 rounded-md border px-3 py-2 text-left text-sm transition-colors"
                      :class="localEnabled.includes(w.key) ? 'border-primary/40 bg-primary/5' : 'border-border hover:bg-muted'"
                      @click="toggle(w.key)">
                <span class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded border" :class="localEnabled.includes(w.key) ? 'border-primary bg-primary text-primary-foreground' : 'border-input'">
                  <Check v-if="localEnabled.includes(w.key)" class="h-3 w-3" />
                </span>
                <span>
                  <span class="block font-medium text-foreground">{{ w.label }}</span>
                  <span class="block text-xs text-muted-foreground">{{ w.desc }}</span>
                </span>
              </button>
            </div>
          </div>

          <!-- Admin: defaults por rol -->
          <div v-if="isAdmin" class="rounded-md border border-amber-200 bg-amber-50/50 p-3">
            <p class="mb-2 text-xs font-semibold text-amber-800">Default por rol (admin): qué ve cada rol al entrar si no ha personalizado.</p>
            <div class="mb-2 flex items-center gap-2">
              <select v-model="adminRole" @change="loadAdminRole" class="h-8 rounded-md border border-input bg-card px-2 text-xs">
                <option v-for="r in roles" :key="r.value" :value="r.value">{{ r.label }}</option>
              </select>
              <Button size="sm" variant="secondary" :disabled="savingRole" @click="saveRoleDefaults">Guardar default del rol</Button>
            </div>
            <div class="grid max-h-40 gap-1 overflow-y-auto sm:grid-cols-2">
              <label v-for="w in catalog" :key="w.key" class="flex items-center gap-1.5 text-xs text-foreground">
                <input type="checkbox" :checked="adminRoleWidgets.includes(w.key)" @change="toggleAdminRole(w.key)" />
                {{ w.label }}
              </label>
            </div>
          </div>
        </div>

        <div class="flex items-center justify-between border-t border-border px-5 py-3">
          <Button variant="ghost" size="sm" @click="resetMine"><RotateCcw class="h-4 w-4" /> Restablecer a mi rol</Button>
          <div class="flex gap-2">
            <Button variant="secondary" size="sm" @click="showCustomize = false">Cancelar</Button>
            <Button size="sm" :disabled="saving" @click="saveCustomize">{{ saving ? 'Guardando…' : 'Guardar' }}</Button>
          </div>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
