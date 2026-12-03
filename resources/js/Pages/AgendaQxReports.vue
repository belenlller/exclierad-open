<script setup>
import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import {
  ChevronLeft, Activity, Scissors, XCircle, Clock, Stethoscope,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Label } from '@/Components/ui/label';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

// ── Props (ver AgendaQxController::reports) ──────────────────────────────────
const props = defineProps({
  filters: { type: Object, default: () => ({}) },
  branches: { type: Array, default: () => [] },
  kpis: { type: Object, default: () => ({}) },
  bySurgeon: { type: Array, default: () => [] },
  byRoom: { type: Array, default: () => [] },
  byProcedure: { type: Array, default: () => [] },
  bySpecialty: { type: Array, default: () => [] },
  cancellations: { type: Array, default: () => [] },
});

const f = reactive({
  start: props.filters.start ?? '',
  end: props.filters.end ?? '',
  branch_id: props.filters.branch_id ?? '',
});

function apply() {
  router.get('/agenda-qx/reportes', { ...f }, { preserveState: true, preserveScroll: true });
}

function fmtMin(min) {
  const h = Math.floor((min || 0) / 60);
  const m = (min || 0) % 60;
  return h ? `${h}h ${m}m` : `${m}m`;
}
</script>

<template>
  <AppLayout title="Reportes quirúrgicos">
    <div class="mx-auto max-w-7xl space-y-6 px-4 py-6">
      <!-- Encabezado -->
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <Activity class="h-5 w-5 text-primary" /> Reportes quirúrgicos
          </h1>
          <p class="text-sm text-muted-foreground">Productividad, utilización de quirófano y estadísticas.</p>
        </div>
        <Button variant="secondary" size="sm" @click="router.get('/agenda-qx')">
          <ChevronLeft class="h-4 w-4" /> Volver a la agenda
        </Button>
      </div>

      <!-- Filtros -->
      <Card>
        <CardContent class="flex flex-wrap items-end gap-3 py-4">
          <div><Label>Desde</Label><Input type="date" v-model="f.start" class="w-40" /></div>
          <div><Label>Hasta</Label><Input type="date" v-model="f.end" class="w-40" /></div>
          <div>
            <Label>Unidad</Label>
            <Select v-model="f.branch_id" class="w-48">
              <option value="">Todas</option>
              <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
            </Select>
          </div>
          <Button size="sm" @click="apply">Aplicar</Button>
        </CardContent>
      </Card>

      <!-- KPIs -->
      <div class="grid grid-cols-2 gap-3 md:grid-cols-5">
        <Card><CardContent class="py-4">
          <div class="flex items-center gap-2 text-xs text-muted-foreground"><Scissors class="h-3.5 w-3.5" /> Cirugías</div>
          <div class="mt-1 text-2xl font-semibold text-foreground">{{ kpis.total ?? 0 }}</div>
        </CardContent></Card>
        <Card><CardContent class="py-4">
          <div class="flex items-center gap-2 text-xs text-muted-foreground"><Stethoscope class="h-3.5 w-3.5" /> Finalizadas</div>
          <div class="mt-1 text-2xl font-semibold text-foreground">{{ kpis.finalizadas ?? 0 }}</div>
        </CardContent></Card>
        <Card><CardContent class="py-4">
          <div class="flex items-center gap-2 text-xs text-muted-foreground"><XCircle class="h-3.5 w-3.5" /> Canceladas</div>
          <div class="mt-1 text-2xl font-semibold text-foreground">{{ kpis.canceladas ?? 0 }}</div>
        </CardContent></Card>
        <Card><CardContent class="py-4">
          <div class="text-xs text-muted-foreground">% Cancelación</div>
          <div class="mt-1 text-2xl font-semibold text-foreground">{{ kpis.cancel_rate ?? 0 }}%</div>
        </CardContent></Card>
        <Card><CardContent class="py-4">
          <div class="flex items-center gap-2 text-xs text-muted-foreground"><Clock class="h-3.5 w-3.5" /> Tiempo quirúrgico</div>
          <div class="mt-1 text-2xl font-semibold text-foreground">{{ fmtMin(kpis.minutes) }}</div>
        </CardContent></Card>
      </div>

      <div class="grid gap-6 lg:grid-cols-2">
        <!-- Productividad por cirujano -->
        <Card><CardContent class="py-4">
          <h2 class="mb-2 text-sm font-semibold text-foreground">Productividad por cirujano</h2>
          <Table>
            <TableHeader><TableRow>
              <TableHead>Cirujano</TableHead><TableHead class="text-right">Cirugías</TableHead>
              <TableHead class="text-right">Tiempo</TableHead><TableHead class="text-right">Promedio</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="r in bySurgeon" :key="r.name">
                <TableCell>{{ r.name }}</TableCell>
                <TableCell class="text-right">{{ r.count }}</TableCell>
                <TableCell class="text-right">{{ fmtMin(r.minutes) }}</TableCell>
                <TableCell class="text-right">{{ fmtMin(r.avg) }}</TableCell>
              </TableRow>
              <TableRow v-if="!bySurgeon.length"><TableCell colspan="4" class="text-center text-muted-foreground">Sin datos</TableCell></TableRow>
            </TableBody>
          </Table>
        </CardContent></Card>

        <!-- Utilización por quirófano -->
        <Card><CardContent class="py-4">
          <h2 class="mb-2 text-sm font-semibold text-foreground">Utilización por quirófano</h2>
          <Table>
            <TableHeader><TableRow>
              <TableHead>Quirófano</TableHead><TableHead class="text-right">Cirugías</TableHead>
              <TableHead class="text-right">Ocupación</TableHead><TableHead class="text-right">% Uso</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="r in byRoom" :key="r.name">
                <TableCell>{{ r.name }}</TableCell>
                <TableCell class="text-right">{{ r.count }}</TableCell>
                <TableCell class="text-right">{{ fmtMin(r.minutes) }}</TableCell>
                <TableCell class="text-right"><Badge variant="secondary">{{ r.utilization }}%</Badge></TableCell>
              </TableRow>
              <TableRow v-if="!byRoom.length"><TableCell colspan="4" class="text-center text-muted-foreground">Sin datos</TableCell></TableRow>
            </TableBody>
          </Table>
          <p class="mt-2 text-[11px] text-muted-foreground">% sobre jornada estimada de 12h por quirófano en el rango.</p>
        </CardContent></Card>

        <!-- Por procedimiento -->
        <Card><CardContent class="py-4">
          <h2 class="mb-2 text-sm font-semibold text-foreground">Estadísticas por procedimiento</h2>
          <Table>
            <TableHeader><TableRow><TableHead>Procedimiento</TableHead><TableHead class="text-right">Cirugías</TableHead></TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="r in byProcedure" :key="r.name"><TableCell>{{ r.name }}</TableCell><TableCell class="text-right">{{ r.count }}</TableCell></TableRow>
              <TableRow v-if="!byProcedure.length"><TableCell colspan="2" class="text-center text-muted-foreground">Sin datos</TableCell></TableRow>
            </TableBody>
          </Table>
        </CardContent></Card>

        <!-- Por especialidad + cancelaciones -->
        <Card><CardContent class="py-4">
          <h2 class="mb-2 text-sm font-semibold text-foreground">Estadísticas por especialidad</h2>
          <Table>
            <TableHeader><TableRow><TableHead>Especialidad</TableHead><TableHead class="text-right">Cirugías</TableHead></TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="r in bySpecialty" :key="r.name"><TableCell>{{ r.name }}</TableCell><TableCell class="text-right">{{ r.count }}</TableCell></TableRow>
              <TableRow v-if="!bySpecialty.length"><TableCell colspan="2" class="text-center text-muted-foreground">Sin datos</TableCell></TableRow>
            </TableBody>
          </Table>
          <template v-if="cancellations.length">
            <h2 class="mb-2 mt-4 text-sm font-semibold text-foreground">Cancelaciones por motivo</h2>
            <Table>
              <TableBody>
                <TableRow v-for="r in cancellations" :key="r.reason"><TableCell>{{ r.reason }}</TableCell><TableCell class="text-right">{{ r.count }}</TableCell></TableRow>
              </TableBody>
            </Table>
          </template>
        </CardContent></Card>
      </div>
    </div>
  </AppLayout>
</template>
