<script setup>
import { reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { FileStack, Search, History, FileText, FilterX } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import InformesNav from '@/Components/Informes/InformesNav.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { requestJson } from '@/lib/http';

// Administración de informes (cédula 121): informe vigente por servicio, su estado y su historial de
// versiones, con filtros por paciente, fecha, descripción, radiólogo, sala o modalidad y estado.
const props = defineProps({
  rows: { type: Array, default: () => [] },
  pagination: Object,
  filters: Object,
  states: Object,
  radiologists: { type: Array, default: () => [] },
  modalities: { type: Array, default: () => [] },
  equipment: { type: Array, default: () => [] },
});

const f = reactive({ patient: '', from: '', to: '', description: '', radiologist_id: '', modality_id: '', equipment_id: '', state: '', ...props.filters });
function go(params = {}) {
  const query = Object.fromEntries(Object.entries({ ...f, ...params }).filter(([, v]) => v !== '' && v !== null && v !== undefined));
  router.get('/informes', query, { preserveScroll: true, preserveState: true });
}
function clear() {
  Object.keys(f).forEach((k) => { f[k] = ''; });
  go({ page: 1 });
}

const open = ref(null);
const versions = ref([]);
const loading = ref(false);
async function toggle(row) {
  if (open.value === row.id) { open.value = null; return; }
  open.value = row.id;
  loading.value = true;
  const res = await requestJson(`/informes/${row.id}/versiones`);
  versions.value = res.ok ? res.data.versions : [];
  loading.value = false;
}
const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');
</script>

<template>
  <Head title="Informes" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><FileStack class="h-5 w-5" /> Informes</h1>
        <p class="text-sm text-muted-foreground">Informes vigentes por servicio, su estado y su historial de versiones.</p>
      </div>
      <InformesNav />

      <Card>
        <CardContent class="pt-4">
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4" @submit.prevent="go({ page: 1 })">
            <div><Label class="mb-1 block text-xs">Paciente</Label><Input v-model="f.patient" placeholder="Nombre o apellidos" /></div>
            <div><Label class="mb-1 block text-xs">Desde</Label><Input v-model="f.from" type="date" /></div>
            <div><Label class="mb-1 block text-xs">Hasta</Label><Input v-model="f.to" type="date" /></div>
            <div><Label class="mb-1 block text-xs">Descripción del estudio</Label><Input v-model="f.description" placeholder="p. ej. mastografía" /></div>
            <div>
              <Label class="mb-1 block text-xs">Radiólogo asignado</Label>
              <Select v-model="f.radiologist_id"><option value="">Todos</option><option v-for="r in radiologists" :key="r.id" :value="r.id">{{ r.name }}</option></Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Modalidad</Label>
              <Select v-model="f.modality_id"><option value="">Todas</option><option v-for="m in modalities" :key="m.id" :value="m.id">{{ m.code }} · {{ m.name }}</option></Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Sala o equipo</Label>
              <Select v-model="f.equipment_id"><option value="">Todas</option><option v-for="e in equipment" :key="e.id" :value="e.id">{{ e.name }}</option></Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Estado del informe</Label>
              <Select v-model="f.state"><option value="">Todos</option><option v-for="(l, k) in states" :key="k" :value="k">{{ l }}</option></Select>
            </div>
            <div class="flex items-end gap-2 lg:col-span-4">
              <Button type="submit"><Search class="h-4 w-4" /> Filtrar</Button>
              <Button type="button" variant="ghost" @click="clear"><FilterX class="h-4 w-4" /> Limpiar</Button>
              <span class="ml-auto text-xs text-muted-foreground"><span class="font-mono tabular-nums">{{ pagination?.total ?? 0 }}</span> informes</span>
            </div>
          </form>
        </CardContent>
      </Card>

      <Card>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <table class="w-full text-sm">
              <thead class="border-b border-border text-left text-xs text-slate-500">
                <tr>
                  <th class="px-3 py-2 font-medium">Fecha</th><th class="px-3 py-2 font-medium">Paciente</th>
                  <th class="px-3 py-2 font-medium">Estudio</th><th class="px-3 py-2 font-medium">Sala</th>
                  <th class="px-3 py-2 font-medium">Radiólogo</th><th class="px-3 py-2 font-medium">Estado</th>
                  <th class="px-3 py-2 text-right font-medium">Versiones</th><th class="px-3 py-2"></th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="!rows.length"><td colspan="8" class="px-3 py-6 text-center text-muted-foreground">Sin informes con esos filtros.</td></tr>
                <template v-for="r in rows" :key="r.id">
                  <tr class="border-b border-border hover:bg-muted/40">
                    <td class="px-3 py-2 font-mono tabular-nums">{{ r.study_date }}</td>
                    <td class="px-3 py-2">{{ r.patient }}</td>
                    <td class="px-3 py-2">{{ r.service }} <span v-if="r.modality" class="text-xs text-muted-foreground">· {{ r.modality }}</span></td>
                    <td class="px-3 py-2">{{ r.equipment || '' }}</td>
                    <td class="px-3 py-2">{{ r.radiologist || 'Sin asignar' }}</td>
                    <td class="px-3 py-2">
                      <Badge :tone="r.approved ? 'emerald' : 'amber'">{{ r.approved ? 'Firmado' : 'Borrador' }}</Badge>
                      <span v-if="r.approved" class="ml-1 text-xs text-muted-foreground">{{ r.approved_by }}</span>
                    </td>
                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ r.versions }}</td>
                    <td class="px-3 py-2 text-right">
                      <div class="flex justify-end gap-1">
                        <Button size="sm" variant="ghost" :aria-expanded="open === r.id" @click="toggle(r)"><History class="h-3.5 w-3.5" /> Historial</Button>
                        <a :href="`/interpretations/${r.id}/pdf`" target="_blank" rel="noopener" class="inline-flex h-8 items-center gap-1 rounded-md px-2 text-xs text-muted-foreground hover:bg-muted"><FileText class="h-3.5 w-3.5" /> PDF</a>
                      </div>
                    </td>
                  </tr>
                  <tr v-if="open === r.id" class="border-b border-border bg-muted/20">
                    <td colspan="8" class="px-4 py-3">
                      <p v-if="loading" class="text-xs text-muted-foreground">Cargando historial…</p>
                      <ol v-else class="space-y-3">
                        <li v-for="v in versions" :key="v.id" class="rounded-md border border-border bg-card p-3">
                          <div class="mb-1 flex flex-wrap items-center gap-2 text-xs">
                            <span class="font-medium text-foreground">Versión <span class="font-mono tabular-nums">{{ v.version }}</span></span>
                            <Badge :tone="v.approved ? 'emerald' : 'amber'">{{ v.approved ? 'Firmada' : 'Borrador' }}</Badge>
                            <Badge v-if="v.is_current" tone="teal">Vigente</Badge>
                            <span class="text-muted-foreground">{{ v.author }} · {{ fmt(v.created_at) }}</span>
                            <span v-if="v.approved" class="text-muted-foreground">· firmó {{ v.approved_by }} {{ fmt(v.approved_at) }}</span>
                          </div>
                          <p v-if="v.tecnica" class="whitespace-pre-wrap text-xs text-muted-foreground">{{ v.tecnica }}</p>
                          <p class="whitespace-pre-wrap text-sm text-foreground">{{ v.text }}</p>
                          <p v-if="v.impresion" class="mt-1 whitespace-pre-wrap text-sm"><span class="font-medium">Impresión:</span> {{ v.impresion }}</p>
                        </li>
                      </ol>
                    </td>
                  </tr>
                </template>
              </tbody>
            </table>
          </div>
          <div v-if="pagination && pagination.last > 1" class="flex items-center justify-end gap-2 border-t border-border px-3 py-2 text-xs">
            <Button size="sm" variant="ghost" :disabled="pagination.current <= 1" @click="go({ page: pagination.current - 1 })">Anterior</Button>
            <span class="font-mono tabular-nums">{{ pagination.current }} / {{ pagination.last }}</span>
            <Button size="sm" variant="ghost" :disabled="pagination.current >= pagination.last" @click="go({ page: pagination.current + 1 })">Siguiente</Button>
          </div>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
