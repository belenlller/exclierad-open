<script setup>
// Segunda matriz, renglón 10: indicador de la actualización automática de una lista de estudios.
import { computed } from 'vue';
import { RefreshCw } from 'lucide-vue-next';

const props = defineProps({
  state: { type: Object, required: true }, // lo que regresa useListAutoRefresh
});

const time = computed(() => props.state.lastSync.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', second: '2-digit' }));
const seconds = computed(() => Math.round(props.state.intervalMs / 1000));
</script>

<template>
  <div class="flex flex-wrap items-center gap-2 text-xs text-muted-foreground" data-auto-refresh>
    <button
      type="button"
      class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
      title="Actualizar la lista (F5)"
      @click="state.refresh(true)"
    >
      <RefreshCw :class="['h-3.5 w-3.5', state.busy.value ? 'animate-spin' : '']" />
      Actualizada {{ time }}
    </button>
    <label class="inline-flex cursor-pointer items-center gap-1.5">
      <input type="checkbox" class="h-3.5 w-3.5 accent-[var(--primary)]" :checked="state.enabled.value" @change="state.setEnabled($event.target.checked)" />
      Automática cada {{ seconds }} s
    </label>
  </div>
</template>
