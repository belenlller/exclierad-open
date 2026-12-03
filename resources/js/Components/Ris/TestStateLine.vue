<script setup>
// Línea de pasos del estudio (matriz 2, renglones 40 y 44): los siete estados obligatorios en una sola línea
// (solicitado, citado, admitido, comenzado, finalizado, dictado, aprobado). Marca lo hecho, el paso actual y
// los pasos que le tocan a quien mira (TestState::stepsFor en el servidor), con el siguiente que le toca.
import { computed } from 'vue';
import StageIcon from '@/Components/Ris/StageIcon.vue';

const props = defineProps({
  states: { type: Array, default: () => [] },
  current: { type: Object, default: null },
  mine: { type: Array, default: () => [] },
});

const flow = computed(() => props.states.filter((s) => s.value !== 'cancelado'));
const currentPos = computed(() => props.current?.position ?? -1);
const cancelled = computed(() => props.current?.value === 'cancelado');
// Siguiente paso que le toca a esta persona: el primero suyo después del actual.
const nextMine = computed(() => flow.value.find((s) => props.mine.includes(s.value) && s.position > currentPos.value) || null);
</script>

<template>
  <div>
    <ol class="flex flex-wrap items-stretch gap-1" aria-label="Pasos de la prueba">
      <li v-for="s in flow" :key="s.value" class="flex min-w-[5.5rem] flex-1">
        <span
          :data-step="s.value"
          :class="['flex flex-1 items-center justify-center gap-1 rounded-md border px-1.5 py-1 text-[11px] font-medium',
            cancelled ? 'border-border text-muted-foreground'
            : s.position < currentPos ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
            : s.position === currentPos ? 'border-primary bg-teal-50 text-teal-700'
            : 'border-border text-muted-foreground',
            mine.includes(s.value) ? 'ring-1 ring-amber-400 ring-offset-1' : '']"
          :aria-current="s.position === currentPos ? 'step' : undefined"
          :title="mine.includes(s.value) ? 'Paso que te toca' : undefined"
        >
          <StageIcon :name="s.icon" class="h-3 w-3" /> {{ s.label }}
        </span>
      </li>
    </ol>
    <p class="mt-1 text-[11px] text-muted-foreground">
      <span v-if="cancelled">Prueba cancelada.</span>
      <template v-else-if="mine.length">
        <span class="inline-block h-2 w-2 rounded-sm ring-1 ring-amber-400" aria-hidden="true" /> Tus pasos.
        <span v-if="nextMine"> Siguiente que te toca: <span class="font-medium text-foreground">{{ nextMine.label }}</span>.</span>
        <span v-else> Ya no te toca ningún paso en esta prueba.</span>
      </template>
    </p>
  </div>
</template>
