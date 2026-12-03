<script setup>
// Citas diferidas (cédula 80): pospuestas sin fecha nueva, fuera del calendario hasta reprogramarlas. Se
// propone la siguiente cita disponible por examen y modalidad y se reprograma con la misma ruta de la
// agenda (AgendaController::update), que vuelve a validar horario, cierres y capacidad.
import { ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { requestJson } from '@/lib/http';
import { CalendarX, Wand2, Loader2 } from 'lucide-vue-next';

const props = defineProps({
  open: { type: Boolean, default: false },
  branchId: { type: Number, default: null },
  canEdit: { type: Boolean, default: false },
});
const emit = defineEmits(['update:open', 'rescheduled']);

const items = ref([]);
const loading = ref(false);
const proposals = ref({});
const messages = ref({});

async function load() {
  loading.value = true;
  const res = await requestJson(`/agenda/diferidas${props.branchId ? `?branch_id=${props.branchId}` : ''}`);
  loading.value = false;
  items.value = res.ok ? res.data : [];
}
watch(() => props.open, (v) => { if (v) { proposals.value = {}; messages.value = {}; load(); } });

const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' }) : '');

async function propose(item) {
  const qs = new URLSearchParams({ branch_id: item.branch_id });
  item.study_type_ids.forEach((id) => qs.append('study_type_ids[]', id));
  const res = await requestJson(`/agenda/siguiente?${qs}`);
  if (res.ok) proposals.value[item.id] = res.data;
  else messages.value[item.id] = res.message;
}

function reschedule(item) {
  const p = proposals.value[item.id];
  router.patch(`/agenda/appointments/${item.id}`, { study_date: p.start, scheduled_end: p.end, equipment_id: p.equipment_id }, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => { emit('rescheduled'); load(); },
    onError: (errors) => { messages.value[item.id] = Object.values(errors).flat().join(' '); },
  });
}
</script>

<template>
  <Dialog :open="open" variant="modal" title="Citas diferidas" content-class="max-w-2xl" @update:open="(v) => emit('update:open', v)">
    <div class="flex min-h-0 flex-col">
      <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
        <h2 class="flex items-center gap-2 text-base font-semibold text-foreground"><CalendarX class="h-[18px] w-[18px] text-amber-600" /> Citas diferidas</h2>
        <p class="text-xs text-muted-foreground">Pospuestas sin fecha nueva. No ocupan la agenda hasta reprogramarlas.</p>
      </div>
      <div class="min-h-0 flex-1 overflow-y-auto px-5 py-4">
        <div v-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Cargando…</div>
        <p v-else-if="!items.length" class="text-sm text-muted-foreground">No hay citas diferidas.</p>
        <ul v-else class="space-y-2">
          <li v-for="it in items" :key="it.id" class="rounded-md border border-border p-3 text-sm">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <div class="font-medium text-foreground">{{ it.patient }} <span class="font-mono text-xs text-muted-foreground">#{{ it.id }}</span></div>
                <div class="text-xs text-muted-foreground">{{ it.studies }} · era el {{ fmt(it.original_date) }} · {{ it.reason }}</div>
              </div>
              <div v-if="canEdit" class="flex gap-2">
                <Button variant="secondary" size="sm" @click="propose(it)"><Wand2 class="h-4 w-4" /> Siguiente disponible</Button>
                <Button v-if="proposals[it.id]" variant="primary" size="sm" @click="reschedule(it)">Reprogramar</Button>
              </div>
            </div>
            <p v-if="proposals[it.id]" class="mt-1 text-xs text-teal-700">Propuesta: {{ fmt(proposals[it.id].start) }} en {{ proposals[it.id].title }}.</p>
            <p v-if="messages[it.id]" class="mt-1 text-xs text-rose-600">{{ messages[it.id] }}</p>
          </li>
        </ul>
      </div>
      <div class="flex shrink-0 justify-end border-t border-border px-5 py-3">
        <Button variant="secondary" @click="emit('update:open', false)">Cerrar</Button>
      </div>
    </div>
  </Dialog>
</template>
