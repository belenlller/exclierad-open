<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { FileStack, Play, Save, Download, Trash2 } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import InformesNav from '@/Components/Informes/InformesNav.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { requestJson, xsrfToken } from '@/lib/http';
import { confirmDialog } from '@/composables/useDialogs';
import StatsChart from '@/charts/StatsChart.vue';

// Matriz 2, renglón 65: el resultado agrupado se grafica en barras, pastel o líneas. La primera
// agrupación es el eje; la segunda, las series.
const CHARTS = { tabla: 'Solo tabla', barras: 'Barras', pastel: 'Pastel', lineas: 'Líneas' };
const chartData = computed(() => {
  if (!result.value || !def.group_by.length) return [];
  const two = def.group_by.length === 2;
  return result.value.rows.map((r) => ({ label: String(r[0] ?? ''), series: two ? String(r[1] ?? '') : '', value: Number(r[r.length - 1] || 0) }));
});

// Creador de reportes personalizados (cédula 131): se eligen fuente, columnas, filtros y hasta dos
// agrupaciones; se ve en pantalla, se exporta a CSV y se guarda (privado o para todos).
const props = defineProps({
  saved: { type: Array, default: () => [] },
  sources: Object,
  columns: Object,
  groupable: { type: Array, default: () => [] },
  modalities: { type: Array, default: () => [] },
  radiologists: { type: Array, default: () => [] },
  statuses: { type: Array, default: () => [] },
});

const def = reactive({ source: 'informes', chart: 'tabla', columns: ['fecha', 'paciente', 'servicio', 'estado_informe'], group_by: [], filters: { from: '', to: '', modality_id: '', radiologist_id: '', status: '' } });
const meta = reactive({ id: null, name: '', is_public: false });
const result = ref(null);
const error = ref('');
const running = ref(false);
const cols = computed(() => props.columns[def.source] || {});
const groupCols = computed(() => Object.keys(cols.value).filter((c) => props.groupable.includes(c)));
watch(() => def.source, () => {
  def.columns = def.columns.filter((c) => c in cols.value);
  def.group_by = def.group_by.filter((c) => c in cols.value);
});
const toggle = (list, c) => { const i = list.indexOf(c); if (i >= 0) list.splice(i, 1); else list.push(c); };

async function run() {
  running.value = true;
  const res = await requestJson('/informes/reportes/run', { method: 'POST', body: { definition: def } });
  running.value = false;
  error.value = res.ok ? '' : (res.errors.definition || res.message);
  result.value = res.ok ? res.data : null;
}
function load(r) {
  Object.assign(def, { chart: 'tabla' }, JSON.parse(JSON.stringify(r.definition)));
  def.filters = { from: '', to: '', modality_id: '', radiologist_id: '', status: '', ...(r.definition.filters || {}) };
  // Un reporte ajeno se carga como copia: al guardarlo nace uno propio.
  Object.assign(meta, { id: r.user_id === usePage().props.auth?.user?.id ? r.id : null, name: r.name, is_public: r.is_public });
  run();
}
function save() {
  router.post('/informes/reportes', { id: meta.id, name: meta.name, is_public: meta.is_public, definition: def }, { preserveScroll: true });
}
async function remove(r) {
  if (!(await confirmDialog({ title: 'Eliminar reporte', message: `¿Eliminar «${r.name}»?`, confirmText: 'Eliminar' }))) return;
  router.delete(`/informes/reportes/${r.id}`, { preserveScroll: true });
}
// Exportación: el servidor arma el CSV y el navegador lo descarga.
async function exportCsv() {
  const res = await fetch('/informes/reportes/export', {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'text/csv', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
    body: JSON.stringify({ name: meta.name || 'reporte', definition: def }),
  });
  if (!res.ok) { error.value = 'No se pudo exportar. Revisa columnas y filtros.'; return; }
  const url = URL.createObjectURL(await res.blob());
  const a = document.createElement('a');
  a.href = url; a.download = `${(meta.name || 'reporte').replace(/[^A-Za-z0-9_-]+/g, '-')}.csv`;
  document.body.appendChild(a); a.click(); a.remove();
  URL.revokeObjectURL(url);
}
</script>

<template>
  <Head title="Reportes personalizados" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><FileStack class="h-5 w-5" /> Informes</h1>
        <p class="text-sm text-muted-foreground">Arma tus propios reportes de estudios e informes, sin salir del sistema.</p>
      </div>
      <InformesNav />

      <div class="grid gap-5 lg:grid-cols-[260px_1fr]">
        <Card>
          <CardContent class="space-y-2 pt-4">
            <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Guardados</p>
            <p v-if="!saved.length" class="text-xs text-muted-foreground">Todavía no hay reportes guardados.</p>
            <div v-for="r in saved" :key="r.id" class="flex items-center gap-1">
              <button type="button" class="flex-1 truncate rounded-md px-2 py-1 text-left text-sm hover:bg-muted" @click="load(r)">{{ r.name }}</button>
              <span v-if="r.is_public" class="text-[10px] text-muted-foreground">público</span>
              <Button v-if="r.user_id === $page.props.auth?.user?.id" size="icon" variant="ghost" :aria-label="`Eliminar ${r.name}`" @click="remove(r)"><Trash2 class="h-3.5 w-3.5" /></Button>
            </div>
          </CardContent>
        </Card>

        <div class="space-y-5">
          <Card>
            <CardContent class="space-y-4 pt-4">
              <div class="grid gap-3 sm:grid-cols-3">
                <div><Label class="mb-1 block text-xs">Fuente</Label><Select v-model="def.source"><option v-for="(l, k) in sources" :key="k" :value="k">{{ l }}</option></Select></div>
                <div><Label class="mb-1 block text-xs">Desde</Label><Input v-model="def.filters.from" type="date" /></div>
                <div><Label class="mb-1 block text-xs">Hasta</Label><Input v-model="def.filters.to" type="date" /></div>
                <div><Label class="mb-1 block text-xs">Modalidad</Label><Select v-model="def.filters.modality_id"><option value="">Todas</option><option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.code }} · {{ m.name }}</option></Select></div>
                <div><Label class="mb-1 block text-xs">Radiólogo</Label><Select v-model="def.filters.radiologist_id"><option value="">Todos</option><option v-for="r in radiologists" :key="r.id" :value="r.id">{{ r.name }}</option></Select></div>
                <div><Label class="mb-1 block text-xs">Estado del estudio</Label><Select v-model="def.filters.status"><option value="">Todos</option><option v-for="s in statuses" :key="s.value" :value="s.value">{{ s.label }}</option></Select></div>
              </div>
              <fieldset>
                <legend class="mb-1 text-xs font-medium text-muted-foreground">Columnas</legend>
                <div class="flex flex-wrap gap-2">
                  <label v-for="(l, k) in cols" :key="k" class="inline-flex items-center gap-1.5 rounded-md border border-border px-2 py-1 text-xs">
                    <input type="checkbox" :checked="def.columns.includes(k)" @change="toggle(def.columns, k)" /> {{ l }}
                  </label>
                </div>
              </fieldset>
              <fieldset>
                <legend class="mb-1 text-xs font-medium text-muted-foreground">Agrupar y contar por (hasta dos)</legend>
                <div class="flex flex-wrap gap-2">
                  <label v-for="k in groupCols" :key="k" class="inline-flex items-center gap-1.5 rounded-md border border-border px-2 py-1 text-xs">
                    <input type="checkbox" :checked="def.group_by.includes(k)" :disabled="!def.group_by.includes(k) && def.group_by.length >= 2" @change="toggle(def.group_by, k)" /> {{ cols[k] }}
                  </label>
                </div>
              </fieldset>
              <div class="w-48">
                <Label class="mb-1 block text-xs">Gráfica (con agrupación)</Label>
                <Select v-model="def.chart" :disabled="!def.group_by.length"><option v-for="(l, k) in CHARTS" :key="k" :value="k">{{ l }}</option></Select>
              </div>
              <div class="flex flex-wrap items-end gap-2">
                <Button :disabled="running" @click="run"><Play class="h-4 w-4" /> {{ running ? 'Calculando…' : 'Ver reporte' }}</Button>
                <Button variant="secondary" @click="exportCsv"><Download class="h-4 w-4" /> Exportar CSV</Button>
                <div class="ml-auto flex items-end gap-2">
                  <div><Label class="mb-1 block text-xs">Nombre</Label><Input v-model="meta.name" class="w-56" maxlength="191" /></div>
                  <label class="inline-flex h-9 items-center gap-1.5 text-xs"><input v-model="meta.is_public" type="checkbox" /> Para todos</label>
                  <Button variant="secondary" :disabled="!meta.name.trim()" @click="save"><Save class="h-4 w-4" /> Guardar</Button>
                </div>
              </div>
              <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>
            </CardContent>
          </Card>

          <Card v-if="result && def.chart !== 'tabla' && chartData.length">
            <CardContent class="pt-4">
              <StatsChart :data="chartData" :type="def.chart" />
            </CardContent>
          </Card>
          <Card v-if="result">
            <CardContent class="p-0">
              <p class="border-b border-border px-3 py-2 text-xs text-muted-foreground">
                <span class="font-mono tabular-nums">{{ result.total }}</span> registros<span v-if="result.truncated"> (se muestran los primeros 10,000; acota las fechas)</span>
              </p>
              <div class="max-h-[560px] overflow-auto">
                <table class="w-full text-sm">
                  <thead class="sticky top-0 border-b border-border bg-card text-left text-xs text-slate-500">
                    <tr><th v-for="h in result.headers" :key="h" class="px-3 py-2 font-medium">{{ h }}</th></tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, i) in result.rows" :key="i" class="border-b border-border">
                      <td v-for="(c, j) in row" :key="j" :class="['px-3 py-1.5', typeof c === 'number' ? 'text-right font-mono tabular-nums' : '']">{{ c }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
