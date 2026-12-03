<script setup>
// Wrapper de @event-calendar (vkurko, MIT) para Vue 3 + Inertia.
// El paquete expone una API JS imperativa (createCalendar/setOption/destroyCalendar);
// aquí la envolvemos en un SFC presentacional y hacemos de puente con la reactividad
// de Vue vía watchers → setOption. La toolbar nativa va oculta: la barra de control
// (vistas, navegación, leyenda) se construye fuera, con shadcn-vue (DESIGN-SYSTEM).
import { ref, onMounted, onBeforeUnmount, watch } from 'vue';
import {
  createCalendar, destroyCalendar,
  TimeGrid, DayGrid, ResourceTimeGrid, ResourceTimeline, List, Interaction,
} from '@event-calendar/core';
import '@event-calendar/core/index.css';

const props = defineProps({
  view: { type: String, default: 'resourceTimeGridDay' },
  date: { type: [Date, String], default: () => new Date() },
  events: { type: Array, default: () => [] },
  resources: { type: Array, default: () => [] },
  // Passthrough para sobreescribir cualquier opción de EC sin tocar el wrapper.
  options: { type: Object, default: () => ({}) },
});

const emit = defineEmits([
  'event-click', 'dates-set', 'event-mouse-enter', 'event-mouse-leave', 'date-click',
]);

const el = ref(null);
let ec = null;

// Todos los plugins de vista que usa la agenda (día/semana/mes/recurso).
// Interaction: habilita dateClick (clic en slot vacío) + select/drag de la librería;
// sin él, el callback dateClick se define pero NUNCA se dispara.
const plugins = [TimeGrid, DayGrid, ResourceTimeGrid, ResourceTimeline, List, Interaction];

function buildOptions() {
  return {
    view: props.view,
    date: props.date,
    events: props.events,
    resources: props.resources,
    headerToolbar: { start: '', center: '', end: '' }, // toolbar propia (shadcn)
    allDaySlot: false,
    nowIndicator: true,
    slotMinTime: '07:00:00',
    slotMaxTime: '20:00:00',
    slotDuration: '00:30:00',
    slotHeight: 28,
    firstDay: 0,
    locale: 'es-MX',
    height: '100%',
    dayMaxEvents: true,
    eventClick: (info) => emit('event-click', info.event),
    eventMouseEnter: (info) => emit('event-mouse-enter', info),
    eventMouseLeave: (info) => emit('event-mouse-leave', info),
    datesSet: (info) => emit('dates-set', info),
    // Click en slot vacío: crear cita con fecha/hora (y equipo, en vista recurso).
    dateClick: (info) => emit('date-click', info),
    ...props.options,
  };
}

onMounted(() => {
  ec = createCalendar(el.value, plugins, buildOptions());
});

onBeforeUnmount(() => {
  if (ec) { destroyCalendar(ec); ec = null; }
});

// Puente de reactividad: EC no observa Vue; sincronizamos opción por opción.
watch(() => props.events, (v) => ec && ec.setOption('events', v));
watch(() => props.resources, (v) => ec && ec.setOption('resources', v));
watch(() => props.view, (v) => ec && ec.setOption('view', v));
watch(() => props.date, (v) => ec && ec.setOption('date', v));

// Acceso imperativo para casos puntuales (no usado aún; útil en fase de drag/crear).
defineExpose({
  getApi: () => ec,
  setOption: (name, value) => ec && ec.setOption(name, value),
});
</script>

<template>
  <div ref="el" class="cr-ec h-full w-full"></div>
</template>
