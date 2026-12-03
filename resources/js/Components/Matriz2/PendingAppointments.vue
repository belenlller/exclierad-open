<script setup>
// Solicitudes sin cita (matriz 2, renglones 45 y 55): las citas diferidas o recibidas sin fecha se arrastran y se
// sueltan en la agenda para darles día, hora y sala. El servidor revisa horario, festivos, bloqueos, capacidad y
// reglas de conflicto igual que al mover una cita.
import { onMounted, ref } from 'vue';
import { requestJson } from '@/lib/http';
import { GripVertical } from 'lucide-vue-next';

const props = defineProps({ branchId: { type: [Number, String], default: null } });
const items = ref([]);

async function load() {
  const res = await requestJson(`/agenda/diferidas${props.branchId ? `?branch_id=${props.branchId}` : ''}`);
  items.value = res.ok && Array.isArray(res.data) ? res.data : [];
}
onMounted(load);
defineExpose({ reload: load });

function onDragStart(e, s) {
  e.dataTransfer.setData('application/x-exclie-study', JSON.stringify({ id: s.id, minutes: s.minutes || 30 }));
  e.dataTransfer.setData('text/plain', `EST-${s.id}`);
  e.dataTransfer.effectAllowed = 'move';
}
</script>

<template>
  <div data-pending-appointments>
    <h3 class="mb-2 text-xs font-medium uppercase tracking-wider text-muted-foreground">Solicitudes sin cita</h3>
    <p v-if="!items.length" class="text-xs text-muted-foreground">No hay solicitudes esperando fecha.</p>
    <ul v-else class="max-h-64 space-y-1 overflow-y-auto">
      <li
        v-for="s in items"
        :key="s.id"
        draggable="true"
        class="flex cursor-grab items-start gap-1.5 rounded-md border border-border bg-card px-2 py-1.5 text-xs hover:bg-muted active:cursor-grabbing"
        :title="'Arrastra a la agenda para darle fecha y hora'"
        :data-study-id="s.id"
        @dragstart="onDragStart($event, s)"
      >
        <GripVertical class="mt-0.5 h-3.5 w-3.5 shrink-0 text-muted-foreground" />
        <span>
          <span class="font-medium text-foreground">{{ s.patient }}</span>
          <span class="block text-muted-foreground">{{ s.studies }} · #{{ s.id }}</span>
        </span>
      </li>
    </ul>
    <p class="mt-1 text-[11px] text-muted-foreground">Arrastra una solicitud y suéltala en el horario de la agenda.</p>
  </div>
</template>
