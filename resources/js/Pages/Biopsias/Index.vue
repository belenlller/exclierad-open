<script setup>
// Biopsias — lista de trabajo de procedimientos intervencionistas guiados por imagen.
// Cada caso muestra su etapa (derivada en el servidor), quién debe moverlo y sus alertas de
// seguridad (resultado perdido, discordante sin acción, seguimiento vencido).
import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import { Microscope, ShieldAlert, Search, AlertTriangle } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

const props = defineProps({
  rows: { type: Array, default: () => [] },
  filters: { type: Object, default: () => ({}) },
  stages: { type: Array, default: () => [] },
});

const f = reactive({ etapa: props.filters.etapa ?? 'abiertas', q: props.filters.q ?? '' });

const apply = () => router.get('/biopsias', { ...f }, { preserveState: true, preserveScroll: true });
const open = (row) => router.get(`/biopsias/${row.study_id}`);

const fmtDate = (d) => (d ? new Date(d).toLocaleString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-7xl space-y-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <Microscope class="h-5 w-5 text-primary" /> Biopsias
          </h1>
          <p class="text-sm text-muted-foreground">
            Procedimientos intervencionistas guiados por imagen: del preprocedimiento a la correlación radio-patológica.
          </p>
        </div>
        <Button variant="secondary" size="sm" @click="router.get('/biopsias/tablero')">
          <ShieldAlert class="h-4 w-4" /> Tablero de seguridad
        </Button>
      </div>

      <Card>
        <CardContent class="flex flex-wrap items-end gap-3 py-4">
          <div class="w-56">
            <Label>Etapa</Label>
            <Select v-model="f.etapa" aria-label="Etapa" @update:model-value="apply">
              <option value="abiertas">Casos abiertos</option>
              <option value="todas">Todos (último año)</option>
              <option v-for="s in stages" :key="s.value" :value="s.value">{{ s.label }}</option>
            </Select>
          </div>
          <form class="flex items-end gap-2" @submit.prevent="apply">
            <div class="w-72">
              <Label for="bx-q">Paciente o folio</Label>
              <Input id="bx-q" v-model="f.q" placeholder="Nombre, apellido o BX-…" />
            </div>
            <Button type="submit" size="default"><Search class="h-4 w-4" /> Buscar</Button>
          </form>
        </CardContent>
      </Card>

      <p v-if="filters.only_mine" class="text-xs text-muted-foreground">
        Mostrando solo los casos donde eres el radiólogo asignado.
      </p>

      <Card>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>Fecha</TableHead>
              <TableHead>Folio</TableHead>
              <TableHead>Paciente</TableHead>
              <TableHead>Procedimiento</TableHead>
              <TableHead>Lesión</TableHead>
              <TableHead>Etapa</TableHead>
              <TableHead>Responsable</TableHead>
              <TableHead>Alertas</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            <TableRow
              v-for="r in rows"
              :key="r.study_id"
              class="cursor-pointer"
              tabindex="0"
              @click="open(r)"
              @keydown.enter="open(r)"
            >
              <TableCell class="whitespace-nowrap font-mono text-xs tabular-nums text-muted-foreground">{{ fmtDate(r.study_date) }}</TableCell>
              <TableCell class="whitespace-nowrap font-mono text-xs tabular-nums">{{ r.folio ?? 'Sin abrir' }}</TableCell>
              <TableCell class="font-medium">{{ r.patient }}</TableCell>
              <TableCell>
                <div class="text-sm">{{ r.procedure }}</div>
                <div v-if="r.guidance" class="text-xs text-muted-foreground">Guía: {{ r.guidance }}</div>
              </TableCell>
              <TableCell class="text-sm text-muted-foreground">{{ r.target || '—' }}</TableCell>
              <TableCell><Badge :tone="r.stage.tone">{{ r.stage.label }}</Badge></TableCell>
              <TableCell class="text-sm text-muted-foreground">
                <div>{{ r.stage.responsible }}</div>
                <div class="text-xs">{{ r.stage.next }}</div>
              </TableCell>
              <TableCell>
                <div class="flex flex-wrap gap-1">
                  <Badge v-for="a in r.alerts" :key="a.key" tone="rose" class="gap-1">
                    <AlertTriangle class="h-3 w-3" /> {{ a.label }}
                  </Badge>
                </div>
              </TableCell>
            </TableRow>
            <TableRow v-if="!rows.length">
              <TableCell colspan="8" class="py-8 text-center text-sm text-muted-foreground">
                No hay biopsias con este filtro. Se agendan como cualquier estudio con un tipo marcado como intervencionista.
              </TableCell>
            </TableRow>
          </TableBody>
        </Table>
      </Card>
    </div>
  </AppLayout>
</template>
