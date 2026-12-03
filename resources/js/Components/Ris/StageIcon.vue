<script setup>
// Ícono de etapa del estudio por nombre (WorkflowStage::icon() y TestState::icon() en el servidor). Solo los de la lista: un
// nombre desconocido no pinta nada en vez de traer toda la librería.
import { computed } from 'vue';
import { CalendarClock, UserCheck, ScanLine, CircleCheck, CircleX, CalendarX, FilePlus, Mic, BadgeCheck } from 'lucide-vue-next';

const props = defineProps({ name: { type: String, default: '' } });
const icons = { CalendarClock, UserCheck, ScanLine, CircleCheck, CircleX, CalendarX, FilePlus, Mic, BadgeCheck };
const icon = computed(() => icons[props.name] || null);
</script>

<template>
  <component :is="icon" v-if="icon" aria-hidden="true" />
</template>
