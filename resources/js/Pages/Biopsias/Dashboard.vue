<script setup>
// Biopsias — tablero de SEGURIDAD: lo que se pierde si nadie lo mira. Resultados que no llegan,
// discordantes sin acción, seguimientos vencidos, pacientes sin notificar y tiempos de respuesta.
// Todo se calcula en el servidor (App\Services\BiopsySafetyBoard); aquí solo se pinta.
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import { ChevronLeft, ShieldAlert, PackageSearch, GitCompareArrows, CalendarClock, BellOff, Timer } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

const props = defineProps({
  board: { type: Object, required: true },
  filters: { type: Object, default: () => ({}) },
});

const dias = ref(props.filters.dias ?? 10);
const apply = () => router.get('/biopsias/tablero', { dias: dias.value }, { preserveState: true, preserveScroll: true });
const open = (row) => router.get(`/biopsias/${row.study_id}`);

// computed: con preserveState las props cambian al aplicar el filtro.
const ind = computed(() => props.board.indicators);
const kpis = [
  { key: 'lost_results', label: 'Sin resultado en plazo', icon: PackageSearch, hint: 'Muestras enviadas sin resultado vigente' },
  { key: 'discordant_no_action', label: 'Discordantes sin acción', icon: GitCompareArrows, hint: 'Rebiopsia o revisión pendiente' },
  { key: 'overdue_followups', label: 'Seguimientos vencidos', icon: CalendarClock, hint: 'Recomendación con fecha vencida' },
  { key: 'unnotified', label: 'Pacientes sin notificar', icon: BellOff, hint: 'Correlación firmada sin notificación' },
];
const fmtDays = (d) => (d === null || d === undefined ? '—' : `${d} d`);
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-7xl space-y-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <ShieldAlert class="h-5 w-5 text-primary" /> Tablero de seguridad de biopsias
          </h1>
          <p class="text-sm text-muted-foreground">Resultados perdidos, discordancias y seguimientos que requieren acción.</p>
        </div>
        <div class="flex items-end gap-2">
          <form class="flex items-end gap-2" @submit.prevent="apply">
            <div class="w-40">
              <Label for="bx-dias">Plazo sin resultado (días)</Label>
              <Input id="bx-dias" v-model="dias" type="number" min="1" max="90" class="font-mono tabular-nums" />
            </div>
            <Button type="submit" variant="secondary">Aplicar</Button>
          </form>
          <Button variant="secondary" @click="router.get('/biopsias')">
            <ChevronLeft class="h-4 w-4" /> Lista de trabajo
          </Button>
        </div>
      </div>

      <!-- KPIs (DESIGN-SYSTEM §7): label arriba, cifra en mono; el color solo marca estado. -->
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <Card v-for="k in kpis" :key="k.key">
          <CardContent class="py-4">
            <div class="flex items-center gap-2 text-xs text-muted-foreground"><component :is="k.icon" class="h-3.5 w-3.5" /> {{ k.label }}</div>
            <div
              class="mt-1 font-mono text-2xl font-semibold tabular-nums"
              :class="ind[k.key].count > 0 ? 'text-rose-600' : 'text-foreground'"
            >{{ ind[k.key].count }}</div>
            <div class="mt-0.5 text-xs text-muted-foreground">{{ k.hint }}</div>
          </CardContent>
        </Card>
        <Card>
          <CardContent class="py-4">
            <div class="flex items-center gap-2 text-xs text-muted-foreground"><Timer class="h-3.5 w-3.5" /> Biopsia → resultado</div>
            <div class="mt-1 font-mono text-2xl font-semibold tabular-nums text-foreground">{{ fmtDays(board.turnaround.median_days) }}</div>
            <div class="mt-0.5 text-xs text-muted-foreground">
              Mediana · promedio {{ fmtDays(board.turnaround.avg_days) }} · {{ board.turnaround.count }} casos ({{ board.turnaround.window_days }} días)
            </div>
          </CardContent>
        </Card>
      </div>

      <!-- Etapas: dónde está cada caso y quién debe moverlo. -->
      <Card>
        <CardContent class="py-4">
          <h2 class="mb-3 text-sm font-semibold text-foreground">Casos por etapa (último año)</h2>
          <div class="flex flex-wrap gap-2">
            <button
              v-for="s in board.stages"
              :key="s.value"
              type="button"
              class="flex items-center gap-2 rounded-md border border-border px-3 py-2 text-left transition-colors duration-150 hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              @click="router.get('/biopsias', { etapa: s.value })"
            >
              <Badge :tone="s.tone">{{ s.label }}</Badge>
              <span class="font-mono text-sm font-semibold tabular-nums">{{ s.count }}</span>
              <span class="text-xs text-muted-foreground">{{ s.responsible }}</span>
            </button>
          </div>
        </CardContent>
      </Card>

      <div class="grid gap-6 lg:grid-cols-2">
        <Card>
          <CardContent class="py-4">
            <h2 class="mb-2 text-sm font-semibold text-foreground">Muestras sin resultado después de {{ board.overdue_days }} días</h2>
            <Table>
              <TableHeader><TableRow>
                <TableHead>Folio</TableHead><TableHead>Paciente</TableHead><TableHead>Laboratorio</TableHead>
                <TableHead class="text-right">Días</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="r in ind.lost_results.rows" :key="r.folio" class="cursor-pointer" tabindex="0" @click="open(r)" @keydown.enter="open(r)">
                  <TableCell class="font-mono text-xs">{{ r.folio }}</TableCell>
                  <TableCell>
                    <div class="font-medium">{{ r.patient }}</div>
                    <div class="text-xs text-muted-foreground">{{ r.procedure }}</div>
                  </TableCell>
                  <TableCell>
                    <div class="text-sm">{{ r.lab }}</div>
                    <Badge :tone="r.received ? 'neutral' : 'amber'">{{ r.received ? 'Recepción confirmada' : 'Sin acuse del laboratorio' }}</Badge>
                  </TableCell>
                  <TableCell class="text-right font-mono tabular-nums text-rose-600">{{ r.days }}</TableCell>
                </TableRow>
                <TableRow v-if="!ind.lost_results.rows.length"><TableCell colspan="4" class="text-center text-muted-foreground">Sin muestras vencidas</TableCell></TableRow>
              </TableBody>
            </Table>
          </CardContent>
        </Card>

        <Card>
          <CardContent class="py-4">
            <h2 class="mb-2 text-sm font-semibold text-foreground">Discordantes o no diagnósticas sin acción</h2>
            <Table>
              <TableHeader><TableRow>
                <TableHead>Folio</TableHead><TableHead>Paciente</TableHead><TableHead>Correlación</TableHead><TableHead>Fecha límite</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="r in ind.discordant_no_action.rows" :key="r.folio" class="cursor-pointer" tabindex="0" @click="open(r)" @keydown.enter="open(r)">
                  <TableCell class="font-mono text-xs">{{ r.folio }}</TableCell>
                  <TableCell class="font-medium">{{ r.patient }}</TableCell>
                  <TableCell>
                    <Badge tone="rose">{{ r.concordance }}</Badge>
                    <div class="text-xs text-muted-foreground">{{ r.recommendation }}</div>
                  </TableCell>
                  <TableCell class="font-mono text-xs tabular-nums">{{ r.due_on ?? '—' }}</TableCell>
                </TableRow>
                <TableRow v-if="!ind.discordant_no_action.rows.length"><TableCell colspan="4" class="text-center text-muted-foreground">Sin discordancias pendientes</TableCell></TableRow>
              </TableBody>
            </Table>
          </CardContent>
        </Card>

        <Card>
          <CardContent class="py-4">
            <h2 class="mb-2 text-sm font-semibold text-foreground">Seguimientos vencidos</h2>
            <Table>
              <TableHeader><TableRow>
                <TableHead>Folio</TableHead><TableHead>Paciente</TableHead><TableHead>Recomendación</TableHead>
                <TableHead class="text-right">Vencido</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="r in ind.overdue_followups.rows" :key="r.folio" class="cursor-pointer" tabindex="0" @click="open(r)" @keydown.enter="open(r)">
                  <TableCell class="font-mono text-xs">{{ r.folio }}</TableCell>
                  <TableCell class="font-medium">{{ r.patient }}</TableCell>
                  <TableCell>
                    <div class="text-sm">{{ r.recommendation }}</div>
                    <div class="font-mono text-xs text-muted-foreground">Vencía {{ r.due_on }}</div>
                  </TableCell>
                  <TableCell class="text-right font-mono tabular-nums text-rose-600">{{ r.days_overdue }} d</TableCell>
                </TableRow>
                <TableRow v-if="!ind.overdue_followups.rows.length"><TableCell colspan="4" class="text-center text-muted-foreground">Sin seguimientos vencidos</TableCell></TableRow>
              </TableBody>
            </Table>
          </CardContent>
        </Card>

        <Card>
          <CardContent class="py-4">
            <h2 class="mb-2 text-sm font-semibold text-foreground">Tiempo de la biopsia al resultado por laboratorio</h2>
            <Table>
              <TableHeader><TableRow>
                <TableHead>Laboratorio</TableHead><TableHead class="text-right">Casos</TableHead>
                <TableHead class="text-right">Promedio</TableHead><TableHead class="text-right">Mediana</TableHead>
              </TableRow></TableHeader>
              <TableBody>
                <TableRow v-for="r in board.turnaround.by_lab" :key="r.lab">
                  <TableCell>{{ r.lab }}</TableCell>
                  <TableCell class="text-right font-mono tabular-nums">{{ r.count }}</TableCell>
                  <TableCell class="text-right font-mono tabular-nums">{{ fmtDays(r.avg_days) }}</TableCell>
                  <TableCell class="text-right font-mono tabular-nums">{{ fmtDays(r.median_days) }}</TableCell>
                </TableRow>
                <TableRow v-if="!board.turnaround.by_lab.length"><TableCell colspan="4" class="text-center text-muted-foreground">Sin resultados en la ventana</TableCell></TableRow>
              </TableBody>
            </Table>
            <p class="mt-2 text-xs text-muted-foreground">Desde la toma de la muestra hasta la llegada del primer resultado.</p>
          </CardContent>
        </Card>
      </div>

      <Card v-if="ind.unnotified.rows.length">
        <CardContent class="py-4">
          <h2 class="mb-2 text-sm font-semibold text-foreground">Pacientes sin notificar</h2>
          <Table>
            <TableHeader><TableRow>
              <TableHead>Folio</TableHead><TableHead>Paciente</TableHead><TableHead>Correlación</TableHead><TableHead>Firmada</TableHead>
            </TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="r in ind.unnotified.rows" :key="r.folio" class="cursor-pointer" tabindex="0" @click="open(r)" @keydown.enter="open(r)">
                <TableCell class="font-mono text-xs">{{ r.folio }}</TableCell>
                <TableCell class="font-medium">{{ r.patient }}</TableCell>
                <TableCell>{{ r.concordance }}</TableCell>
                <TableCell class="font-mono text-xs tabular-nums">{{ r.signed_at }}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
