<script setup>
import { reactive, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { ScrollText, Search } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';

// Bitácora de solo lectura (PA-09, NOM-024): lo que quedó en audit_log, por fechas, módulo y usuario.
// Solo el Administrador; nada se edita ni se borra.
const props = defineProps({
  rows: { type: Array, default: () => [] },
  pagination: Object,
  filters: Object,
  modules: { type: Array, default: () => [] },
  users: { type: Array, default: () => [] },
});

const f = reactive({ ...props.filters });
const open = ref(null); // fila con el detalle desplegado

function go(params = {}) {
  const query = Object.fromEntries(Object.entries({ ...f, ...params }).filter(([, v]) => v !== '' && v !== null && v !== undefined));
  router.get('/bitacora', query, { preserveScroll: false });
}
const hasValues = (v) => v && typeof v === 'object' && Object.keys(v).length > 0;
</script>

<template>
  <Head title="Bitácora" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><ScrollText class="h-5 w-5" /> Bitácora</h1>
        <p class="text-sm text-muted-foreground">Registro de acciones del sistema, de solo lectura. No se puede modificar ni borrar.</p>
      </div>

      <Card>
        <CardContent class="pt-4">
          <form class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-6" @submit.prevent="go({ page: 1 })">
            <div>
              <Label class="mb-1 block text-xs">Desde</Label>
              <Input v-model="f.desde" type="date" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Hasta</Label>
              <Input v-model="f.hasta" type="date" />
            </div>
            <div>
              <Label class="mb-1 block text-xs">Módulo</Label>
              <Select v-model="f.modulo">
                <option value="">Todos</option>
                <option v-for="m in modules" :key="m.value" :value="m.value">{{ m.label }}</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Usuario</Label>
              <Select v-model="f.usuario">
                <option value="">Todos</option>
                <option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option>
              </Select>
            </div>
            <div>
              <Label class="mb-1 block text-xs">Acción</Label>
              <Input v-model="f.accion" placeholder="p. ej. LOGIN" class="font-mono" />
            </div>
            <div class="flex items-end">
              <Button type="submit" class="w-full"><Search class="h-4 w-4" /> Filtrar</Button>
            </div>
          </form>
        </CardContent>
      </Card>

      <Card>
        <CardContent class="p-0">
          <div class="overflow-x-auto">
            <table class="w-full border-collapse text-sm">
              <thead>
                <tr class="border-b border-border text-left text-xs font-medium uppercase tracking-wide text-muted-foreground">
                  <th class="px-3 py-2 font-medium">Fecha</th>
                  <th class="px-3 py-2 font-medium">Usuario</th>
                  <th class="px-3 py-2 font-medium">Módulo</th>
                  <th class="px-3 py-2 font-medium">Acción</th>
                  <th class="px-3 py-2 font-medium">Detalle</th>
                  <th class="px-3 py-2 font-medium">Referencia</th>
                </tr>
              </thead>
              <tbody>
                <template v-for="r in rows" :key="r.id">
                  <tr
                    class="cursor-pointer border-b border-border/60 align-top hover:bg-muted/40"
                    @click="open = open === r.id ? null : r.id"
                  >
                    <td class="whitespace-nowrap px-3 py-2 font-mono text-xs tabular-nums text-muted-foreground">{{ r.at }}</td>
                    <td class="px-3 py-2 text-foreground">{{ r.user }}</td>
                    <td class="px-3 py-2"><Badge tone="neutral">{{ r.module }}</Badge></td>
                    <td class="px-3 py-2 font-mono text-xs text-foreground">{{ r.action }}</td>
                    <td class="px-3 py-2 text-muted-foreground">{{ r.description || '—' }}</td>
                    <td class="whitespace-nowrap px-3 py-2 font-mono text-xs tabular-nums text-muted-foreground">
                      <span v-if="r.study_id">Estudio #{{ r.study_id }}</span>
                      <span v-else-if="r.patient_id">Paciente #{{ r.patient_id }}</span>
                      <span v-else-if="r.model">{{ r.model }}</span>
                      <span v-else>—</span>
                    </td>
                  </tr>
                  <tr v-if="open === r.id" class="border-b border-border bg-muted/30">
                    <td colspan="6" class="px-3 py-3 text-xs text-muted-foreground">
                      <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                        <div v-if="hasValues(r.old_values)">
                          <p class="mb-1 font-semibold text-foreground">Antes</p>
                          <pre class="overflow-x-auto whitespace-pre-wrap rounded-md border border-border bg-card p-2 font-mono">{{ JSON.stringify(r.old_values, null, 2) }}</pre>
                        </div>
                        <div v-if="hasValues(r.new_values)">
                          <p class="mb-1 font-semibold text-foreground">Después</p>
                          <pre class="overflow-x-auto whitespace-pre-wrap rounded-md border border-border bg-card p-2 font-mono">{{ JSON.stringify(r.new_values, null, 2) }}</pre>
                        </div>
                      </div>
                      <p class="mt-2">IP: <span class="font-mono">{{ r.ip || '—' }}</span> · Registro <span class="font-mono">#{{ r.id }}</span></p>
                    </td>
                  </tr>
                </template>
                <tr v-if="!rows.length">
                  <td colspan="6" class="px-3 py-8 text-center text-muted-foreground">Sin registros con estos filtros.</td>
                </tr>
              </tbody>
            </table>
          </div>
        </CardContent>
      </Card>

      <div v-if="pagination" class="flex items-center justify-between text-sm text-muted-foreground">
        <span><span class="font-mono tabular-nums">{{ pagination.total }}</span> registros</span>
        <div v-if="pagination.last > 1" class="flex items-center gap-2">
          <Button size="sm" variant="secondary" :disabled="pagination.current <= 1" @click="go({ page: pagination.current - 1 })">Anterior</Button>
          <span class="font-mono tabular-nums">{{ pagination.current }} / {{ pagination.last }}</span>
          <Button size="sm" variant="secondary" :disabled="pagination.current >= pagination.last" @click="go({ page: pagination.current + 1 })">Siguiente</Button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
