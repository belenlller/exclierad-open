<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { router } from '@inertiajs/vue3';
import {
  CalendarPlus, Plus, ChevronLeft, ChevronRight, CheckCircle2,
  Search, MapPin, CalendarClock, Scissors, X, UserPlus, Activity, Lock,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useCaps } from '@/composables/useCaps';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import EventCalendar from '@/Components/Calendar/EventCalendar.vue';
import { promptDialog } from '@/composables/useDialogs';

// ── Props (ver AgendaQxController::index) ────────────────────────────────────
const props = defineProps({
  patients: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  payers: { type: Array, default: () => [] },
  services: { type: Array, default: () => [] },
  surgeons: { type: Array, default: () => [] },
  anesthesiologists: { type: Array, default: () => [] },
  nurses: { type: Array, default: () => [] },
  rooms: { type: Array, default: () => [] }, // recursos = quirófanos
  statuses: { type: Array, default: () => [] },
  selectedBranchId: { type: Number, default: null },
  successMessage: { type: String, default: '' },
});

const { can: vcan } = useCaps();

// ── Estado del calendario ────────────────────────────────────────────────────
const VIEWS = [
  { key: 'timeGridDay', label: 'Día' },
  { key: 'timeGridWeek', label: 'Semana' },
  { key: 'dayGridMonth', label: 'Mes' },
  { key: 'resourceTimeGridDay', label: 'Recurso' },
];
const view = ref('resourceTimeGridDay');
const viewDate = ref(new Date());
const colorMode = ref('room'); // 'room' | 'status'
const rawEvents = ref([]);

const isResourceView = computed(() => view.value.startsWith('resource'));
const branchFilter = computed(() => props.selectedBranchId);

// Paleta de respaldo para quirófanos sin color asignado.
const ROOM_PALETTE = ['#0d9488', '#6366f1', '#0891b2', '#d97706', '#db2777', '#65a30d', '#7c3aed', '#0ea5e9'];
const STATUS_COLORS = {
  sky:     { bg: 'rgba(14,165,233,0.12)', border: '#0ea5e9', text: '#0369a1' },
  amber:   { bg: 'rgba(245,158,11,0.14)', border: '#f59e0b', text: '#b45309' },
  emerald: { bg: 'rgba(16,185,129,0.12)', border: '#10b981', text: '#047857' },
  rose:    { bg: 'rgba(244,63,94,0.12)',  border: '#f43f5e', text: '#be123c' },
  neutral: { bg: 'rgba(100,116,139,0.12)', border: '#64748b', text: '#334155' },
};

function hexToTone(hex) {
  return { bg: hex + '20', border: hex, text: hex };
}
const roomColorMap = computed(() => {
  const map = {};
  props.rooms.forEach((r, i) => { map[r.id] = r.color || ROOM_PALETTE[i % ROOM_PALETTE.length]; });
  return map;
});

function toneForStatus(raw) {
  const s = (raw || '').toLowerCase();
  if (s.includes('cancel') || s.includes('reprog')) return 'rose';
  if (s === 'finalizada') return 'emerald';
  if (s.includes('sala') || s.includes('curso') || s.includes('recuper')) return 'amber';
  return 'sky'; // por_confirmar / confirmada / programada
}

function colorFor(ev) {
  if (colorMode.value === 'room') {
    const roomId = ev.resourceIds?.[0];
    const hex = roomColorMap.value[roomId];
    return hex ? hexToTone(hex) : STATUS_COLORS.neutral;
  }
  return STATUS_COLORS[toneForStatus(ev.extendedProps?.statusRaw)];
}

const resources = computed(() =>
  props.rooms.filter((r) => branchFilter.value == null || r.branchId === branchFilter.value),
);

const calendarEvents = computed(() =>
  rawEvents.value
    .filter((e) => branchFilter.value == null || e.extendedProps?.branchId === branchFilter.value)
    .map((e) => {
      const c = colorFor(e);
      return { ...e, backgroundColor: c.bg, borderColor: c.border, textColor: c.text };
    }),
);

const legend = computed(() => {
  if (colorMode.value === 'room') {
    return resources.value.map((r, i) => ({ key: r.id, label: r.name, color: r.color || ROOM_PALETTE[i % ROOM_PALETTE.length] }));
  }
  return [
    { key: 'sky', label: 'Por confirmar / Programada', color: STATUS_COLORS.sky.border },
    { key: 'amber', label: 'En sala / En curso / Recuperación', color: STATUS_COLORS.amber.border },
    { key: 'emerald', label: 'Finalizada', color: STATUS_COLORS.emerald.border },
    { key: 'rose', label: 'Cancelada / Reprogramada', color: STATUS_COLORS.rose.border },
  ];
});

// ── Título del periodo ───────────────────────────────────────────────────────
const periodTitle = computed(() => {
  const d = viewDate.value;
  if (view.value === 'dayGridMonth') return d.toLocaleDateString('es-MX', { month: 'long', year: 'numeric' });
  if (view.value === 'timeGridWeek') {
    const start = new Date(d); start.setDate(d.getDate() - d.getDay());
    const end = new Date(start); end.setDate(start.getDate() + 6);
    const fmt = (x) => x.toLocaleDateString('es-MX', { day: 'numeric', month: 'short' });
    return `${fmt(start)} – ${fmt(end)} ${end.getFullYear()}`;
  }
  return d.toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
});

function shift(dir) {
  const d = new Date(viewDate.value);
  if (view.value === 'timeGridWeek') d.setDate(d.getDate() + 7 * dir);
  else if (view.value === 'dayGridMonth') d.setMonth(d.getMonth() + dir);
  else d.setDate(d.getDate() + dir);
  viewDate.value = d;
}
function goToday() { viewDate.value = new Date(); }
function setView(key) { view.value = key; }

function esc(s) {
  return String(s ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}
function eventContent(info) {
  const ep = info.event.extendedProps || {};
  const time = (info.event.start || new Date()).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit', hour12: false });
  const patient = esc(ep.patient || info.event.title);
  const proc = esc(ep.procedure || '');
  const isMonth = (info.view?.type || view.value) === 'dayGridMonth';
  if (isMonth) {
    return { html: `<div class="cr-ev cr-ev--month"><span class="cr-ev__time">${time}</span><span class="cr-ev__patient">${patient}</span></div>` };
  }
  return { html: `<div class="cr-ev"><span class="cr-ev__time">${time}</span><span class="cr-ev__patient">${patient}</span><span class="cr-ev__study">${proc}</span></div>` };
}

const calendarOptions = computed(() => ({ slotDuration: '00:15:00', slotHeight: 28, eventContent }));

function ymd(d) {
  const x = new Date(d);
  return new Date(x.getTime() - x.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}
function onDatesSet(info) {
  fetch(`/agenda-qx/events?start=${ymd(info.start)}&end=${ymd(info.end)}${branchFilter.value != null ? `&branch_id=${branchFilter.value}` : ''}`)
    .then((res) => res.json())
    .then((data) => { rawEvents.value = data; })
    .catch((e) => console.error('Error cargando cirugías', e));
}

// ── Hover + detalle ──────────────────────────────────────────────────────────
const hover = ref(null);
function onEventEnter(info) {
  const ep = info.event.extendedProps || {};
  const je = info.jsEvent;
  hover.value = {
    patient: ep.patient || info.event.title,
    procedure: ep.procedure || '', surgeon: ep.surgeon || '', room: ep.room || '',
    branch: ep.branch || '', status: ep.status || '',
    time: (info.event.start || new Date()).toLocaleString('es-MX', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
    x: je ? je.clientX : 0, y: je ? je.clientY : 0,
  };
}
function onEventLeave() { hover.value = null; }

const eventDetailModal = ref(false);
const selectedEvent = ref(null);
function onEventClick(ev) {
  selectedEvent.value = { id: ev.id, title: ev.title, start: ev.start, extendedProps: ev.extendedProps || {} };
  hover.value = null;
  eventDetailModal.value = true;
}

// ── Control transoperatorio (confirmación, tiempos, estatus) ─────────────────
function refreshAfterAction() {
  eventDetailModal.value = false;
  onDatesSet({ start: viewDate.value, end: viewDate.value });
}
function confirmSurgery() {
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/confirm`, { fasting_confirmed: true, financial_ok: true, patient_arrived: true }, { preserveScroll: true, onSuccess: refreshAfterAction });
}
const TIME_MARKS = [
  { mark: 'entered_room', label: 'Ingreso a sala' },
  { mark: 'anesthesia', label: 'Inicio anestesia' },
  { mark: 'incision', label: 'Incisión' },
  { mark: 'closure', label: 'Cierre' },
  { mark: 'exit', label: 'Salida de sala' },
];
function markTime(mark) {
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/times`, { mark }, { preserveScroll: true, onSuccess: refreshAfterAction });
}
async function setStatus(status) {
  let reason = null;
  if (status === 'cancelada' || status === 'reprogramada') {
    const r = await promptDialog({
      title: status === 'cancelada' ? 'Cancelar cirugía' : 'Reprogramar cirugía',
      label: 'Motivo (paciente / administrativo / médico)', confirmText: 'Aceptar',
    });
    if (r === null) return;
    reason = r.trim() || null;
  }
  router.post(`/agenda-qx/surgeries/${selectedEvent.value.id}/status`, { status, cancellation_reason: reason }, { preserveScroll: true, onSuccess: refreshAfterAction });
}
function formatDateTime(value) {
  if (!value) return '';
  return new Date(value).toLocaleString('es-MX', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

// ── Programar cirugía ────────────────────────────────────────────────────────
const scheduleModal = ref(false);
const successVisible = ref(!!props.successMessage);
const patientSearchQuery = ref('');
const patientAutocompleteList = ref([]);
const selectedPatient = ref(null);

const form = ref({
  patient_id: null, branch_id: null, operating_room_id: null,
  study_type_id: null,
  surgeon_id: null, assistant_surgeon_id: null, anesthesiologist_id: null, instrumentista_id: null, circulante_id: null,
  payer_id: null,
  scheduled_start: '', scheduled_end: '', estimated_minutes: 60,
  priority: 'electiva', asa: '', diagnosis_pre: '', procedure_planned: '',
  laterality: '', anesthesia_type: '', notes: '',
});

const formBranchRooms = computed(() => props.rooms.filter((r) => r.branchId === form.value.branch_id));

watch(patientSearchQuery, async (val) => {
  if (val && val.length >= 2) {
    try {
      const response = await fetch(`/patients/autocomplete?q=${encodeURIComponent(val)}`);
      patientAutocompleteList.value = await response.json();
    } catch (e) { console.error(e); }
  } else {
    patientAutocompleteList.value = [...props.patients];
  }
});

function pickPatient(p) {
  form.value.patient_id = p.id;
  selectedPatient.value = p;
  patientSearchQuery.value = '';
}

// Alta rápida de paciente
const showQuickRegister = ref(false);
const quickSaving = ref(false);
const quickError = ref('');
const quickForm = ref({ first_name: '', paternal_last_name: '', maternal_last_name: '', phone_primary: '', birth_date: '', gender: 'O' });

function xsrf() {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return m ? decodeURIComponent(m[1]) : '';
}
async function quickRegister() {
  quickError.value = '';
  quickSaving.value = true;
  try {
    const res = await fetch('/patients/quick', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
      body: JSON.stringify(quickForm.value),
    });
    if (!res.ok) {
      const err = await res.json().catch(() => ({}));
      quickError.value = err.message || 'No se pudo registrar el paciente.';
      return;
    }
    pickPatient(await res.json());
    showQuickRegister.value = false;
    quickForm.value = { first_name: '', paternal_last_name: '', maternal_last_name: '', phone_primary: '', birth_date: '', gender: 'O' };
  } catch {
    quickError.value = 'Error de red al registrar.';
  } finally {
    quickSaving.value = false;
  }
}

function toLocalInput(date) {
  return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().substring(0, 16);
}
function resetForm(startDate = new Date(), roomId = null) {
  const end = new Date(startDate.getTime() + 60 * 60000); // default +60 min
  form.value = {
    patient_id: null,
    branch_id: branchFilter.value ?? props.branches[0]?.id ?? null,
    operating_room_id: roomId,
    study_type_id: null,
    surgeon_id: null, assistant_surgeon_id: null, anesthesiologist_id: null, instrumentista_id: null, circulante_id: null,
    payer_id: props.payers[0]?.id ?? null,
    scheduled_start: toLocalInput(startDate),
    scheduled_end: toLocalInput(end),
    estimated_minutes: 60,
    priority: 'electiva', asa: '', diagnosis_pre: '', procedure_planned: '',
    laterality: '', anesthesia_type: '', notes: '',
  };
  selectedPatient.value = null;
  patientSearchQuery.value = '';
}
function openScheduleModal() { resetForm(); scheduleModal.value = true; }
function onDateClick(info) {
  const roomId = info.resource ? Number(info.resource.id) : null;
  resetForm(info.date, roomId);
  scheduleModal.value = true;
}

const durationError = computed(() => {
  const { scheduled_start, scheduled_end } = form.value;
  if (!scheduled_start || !scheduled_end) return '';
  const diff = (new Date(scheduled_end) - new Date(scheduled_start)) / 60000;
  return diff < 15 ? 'La duración mínima de una cirugía es de 15 minutos.' : '';
});

function saveSurgery() {
  if (durationError.value) return;
  router.post('/agenda-qx/surgeries', form.value, {
    onSuccess: () => {
      scheduleModal.value = false;
      onDatesSet({ start: viewDate.value, end: viewDate.value });
    },
  });
}

onMounted(() => {
  form.value.branch_id = branchFilter.value ?? props.branches[0]?.id ?? null;
  patientAutocompleteList.value = [...props.patients];
});
</script>

<template>
  <AppLayout>
    <div v-if="successVisible && successMessage" class="mb-4 flex items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">
      <span class="flex items-center gap-2"><CheckCircle2 class="h-4 w-4" /> {{ successMessage }}</span>
      <button @click="successVisible = false"><X class="h-4 w-4" /></button>
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-[280px_1fr]">
      <!-- Panel -->
      <Card class="cr-rise h-fit">
        <CardContent class="space-y-4 p-4">
          <div class="flex items-center gap-2">
            <Scissors class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-sm font-semibold text-foreground">Programación quirúrgica</h2>
          </div>
          <p class="text-xs text-muted-foreground">Elija vista y quirófano arriba, o registre una cirugía con el botón.</p>
          <Button v-if="vcan('menu.agenda_qx', 'crear')" variant="primary" class="w-full" @click="openScheduleModal">
            <Plus class="h-4 w-4" /> Programar Cirugía
          </Button>
          <Button variant="secondary" size="sm" class="w-full" @click="router.get('/agenda-qx/reportes')">
            <Activity class="h-4 w-4" /> Reportes quirúrgicos
          </Button>

          <div class="space-y-2">
            <Label class="text-xs">Color por</Label>
            <div class="flex rounded-md border border-border p-0.5 text-xs">
              <button class="flex-1 rounded px-2 py-1 transition-colors" :class="colorMode === 'room' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'" @click="colorMode = 'room'">Quirófano</button>
              <button class="flex-1 rounded px-2 py-1 transition-colors" :class="colorMode === 'status' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'" @click="colorMode = 'status'">Estatus</button>
            </div>
          </div>

          <div class="space-y-1.5">
            <div class="text-[11px] font-medium uppercase tracking-wide text-muted-foreground">{{ colorMode === 'room' ? 'Quirófanos' : 'Estatus' }}</div>
            <div v-for="l in legend" :key="l.key" class="flex items-center gap-2 text-xs text-foreground">
              <span class="inline-block h-2.5 w-2.5 rounded-full" :style="{ background: l.color }"></span>{{ l.label }}
            </div>
          </div>
        </CardContent>
      </Card>

      <!-- Calendario -->
      <Card class="cr-rise overflow-hidden">
        <CardContent class="space-y-3 p-3">
          <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex rounded-md border border-border p-0.5 text-xs">
              <button v-for="v in VIEWS" :key="v.key" class="rounded px-3 py-1.5 transition-colors" :class="view === v.key ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground'" @click="setView(v.key)">{{ v.label }}</button>
            </div>
            <div class="flex items-center gap-2">
              <Button variant="secondary" size="sm" @click="shift(-1)"><ChevronLeft class="h-4 w-4" /></Button>
              <Button variant="secondary" size="sm" @click="goToday">Hoy</Button>
              <Button variant="secondary" size="sm" @click="shift(1)"><ChevronRight class="h-4 w-4" /></Button>
              <span class="ml-1 text-sm font-medium capitalize text-foreground">{{ periodTitle }}</span>
            </div>
          </div>

          <div :class="['cr-agenda h-[calc(100vh-13rem)] min-h-[640px] overflow-hidden rounded-lg border border-border', isResourceView ? 'cr-agenda--resource' : '']">
            <EventCalendar
              :view="view" :date="viewDate" :events="calendarEvents" :resources="resources" :options="calendarOptions"
              @dates-set="onDatesSet" @event-click="onEventClick" @event-mouse-enter="onEventEnter" @event-mouse-leave="onEventLeave" @date-click="onDateClick"
            />
          </div>
          <p v-if="isResourceView && !resources.length" class="text-xs text-muted-foreground">
            Esta unidad no tiene quirófanos registrados. Agréguelos en <strong>Catálogos → Quirófanos</strong> para usar la vista por recurso.
          </p>
        </CardContent>
      </Card>
    </div>

    <!-- Popover hover -->
    <div v-if="hover" class="pointer-events-none fixed z-50 w-64 rounded-lg border border-border bg-popover p-3 text-xs shadow-lg" :style="{ left: hover.x + 12 + 'px', top: hover.y + 12 + 'px' }">
      <div class="mb-1 font-semibold text-foreground">{{ hover.patient }}</div>
      <div v-if="hover.procedure" class="text-muted-foreground">{{ hover.procedure }}</div>
      <div class="mt-1 flex items-center gap-1 text-muted-foreground"><CalendarClock class="h-3.5 w-3.5" /> {{ hover.time }}</div>
      <div v-if="hover.room" class="flex items-center gap-1 text-muted-foreground"><MapPin class="h-3.5 w-3.5" /> {{ hover.room }}</div>
      <div v-if="hover.surgeon" class="text-muted-foreground">Cirujano: {{ hover.surgeon }}</div>
      <div v-if="hover.status" class="mt-1"><Badge variant="secondary">{{ hover.status }}</Badge></div>
    </div>

    <!-- Modal: Programar cirugía -->
    <Dialog v-model:open="scheduleModal" variant="modal" title="Programar Cirugía" content-class="max-w-2xl">
      <template #default="{ close }">
        <div class="flex max-h-[85vh] flex-col">
          <div class="flex shrink-0 items-center gap-2 border-b border-border px-6 py-4">
            <Scissors class="h-[18px] w-[18px] text-primary" />
            <h2 class="text-base font-semibold text-foreground">Programar Cirugía</h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <!-- Paciente -->
            <div class="space-y-1.5">
              <Label>Paciente</Label>
              <div v-if="selectedPatient" class="flex items-center justify-between rounded-md border border-border bg-muted/30 px-3 py-2 text-sm">
                <span class="font-medium text-foreground">{{ selectedPatient.full_name || selectedPatient.fullName }}<span class="ml-2 text-xs text-muted-foreground">{{ selectedPatient.phone_primary || '' }}</span></span>
                <button class="text-xs text-muted-foreground hover:text-foreground" @click="selectedPatient = null; form.patient_id = null">Cambiar</button>
              </div>
              <template v-else>
                <div class="relative">
                  <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
                  <Input v-model="patientSearchQuery" class="pl-9" placeholder="Buscar por nombre o teléfono…" />
                </div>
                <div v-if="patientAutocompleteList.length" class="max-h-40 overflow-y-auto rounded-md border border-border">
                  <button v-for="p in patientAutocompleteList" :key="p.id" class="block w-full px-3 py-2 text-left text-sm hover:bg-muted" @click="pickPatient(p)">{{ p.label || p.full_name }}</button>
                </div>
                <button class="inline-flex items-center gap-1 text-xs text-primary" @click="showQuickRegister = !showQuickRegister"><UserPlus class="h-3.5 w-3.5" /> Registrar nuevo</button>
                <div v-if="showQuickRegister" class="space-y-2 rounded-md border border-border bg-muted/20 p-3">
                  <div class="grid grid-cols-2 gap-2">
                    <Input v-model="quickForm.first_name" placeholder="Nombre(s)*" />
                    <Input v-model="quickForm.paternal_last_name" placeholder="Apellido paterno*" />
                    <Input v-model="quickForm.maternal_last_name" placeholder="Apellido materno" />
                    <Input v-model="quickForm.phone_primary" placeholder="Teléfono*" />
                    <Input v-model="quickForm.birth_date" type="date" />
                    <Select v-model="quickForm.gender"><option value="M">Masculino</option><option value="F">Femenino</option><option value="O">Otro</option></Select>
                  </div>
                  <p v-if="quickError" class="text-xs text-rose-600">{{ quickError }}</p>
                  <Button variant="primary" size="sm" :disabled="quickSaving" @click="quickRegister">Guardar paciente</Button>
                </div>
              </template>
            </div>

            <!-- Servicio (study_type): liga la cirugía al estudio para cobro + insumos + interpretación -->
            <div class="space-y-1.5">
              <Label>Servicio quirúrgico <span class="text-rose-600">*</span></Label>
              <Select v-model="form.study_type_id">
                <option :value="null">Selecciona el servicio del catálogo</option>
                <option v-for="s in services" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
              <p class="text-[11px] text-muted-foreground">Define el precio (cobro), los insumos (BOM) y la interpretación. La cirugía aparecerá en Lista de Trabajo.</p>
            </div>

            <!-- Quirófano / Cirujano / Dependencia -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div class="space-y-1.5">
                <Label>Unidad</Label>
                <Select v-model="form.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>Quirófano</Label>
                <Select v-model="form.operating_room_id"><option :value="null">Selecciona</option><option v-for="r in formBranchRooms" :key="r.id" :value="r.id">{{ r.name }}</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>Dependencia <span class="text-rose-600">*</span></Label>
                <Select v-model="form.payer_id"><option :value="null">—</option><option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}</option></Select>
              </div>
            </div>

            <!-- Equipo quirúrgico (catálogos separados) -->
            <div class="rounded-md border border-border bg-muted/20 p-3">
              <div class="mb-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Equipo quirúrgico</div>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div class="space-y-1.5">
                  <Label>Cirujano principal</Label>
                  <Select v-model="form.surgeon_id"><option :value="null">—</option><option v-for="s in surgeons" :key="s.id" :value="s.id">{{ s.name }}<template v-if="s.professional_id"> · Céd. {{ s.professional_id }}</template></option></Select>
                </div>
                <div class="space-y-1.5">
                  <Label>Ayudante</Label>
                  <Select v-model="form.assistant_surgeon_id"><option :value="null">—</option><option v-for="s in surgeons" :key="s.id" :value="s.id">{{ s.name }}</option></Select>
                </div>
                <div class="space-y-1.5">
                  <Label>Anestesiólogo</Label>
                  <Select v-model="form.anesthesiologist_id"><option :value="null">—</option><option v-for="s in anesthesiologists" :key="s.id" :value="s.id">{{ s.name }}</option></Select>
                </div>
                <div class="grid grid-cols-2 gap-3">
                  <div class="space-y-1.5">
                    <Label>Instrumentista</Label>
                    <Select v-model="form.instrumentista_id"><option :value="null">—</option><option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option></Select>
                  </div>
                  <div class="space-y-1.5">
                    <Label>Circulante</Label>
                    <Select v-model="form.circulante_id"><option :value="null">—</option><option v-for="n in nurses" :key="n.id" :value="n.id">{{ n.name }}</option></Select>
                  </div>
                </div>
              </div>
            </div>

            <div class="grid grid-cols-2 gap-3 sm:max-w-xs">
              <div class="space-y-1.5">
                <Label>Prioridad</Label>
                <Select v-model="form.priority"><option value="electiva">Electiva</option><option value="urgente">Urgente</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>ASA</Label>
                <Select v-model="form.asa"><option value="">—</option><option v-for="a in ['I','II','III','IV','V','VI','I-E','II-E','III-E']" :key="a" :value="a">{{ a }}</option></Select>
              </div>
            </div>

            <!-- Horario -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
              <div class="space-y-1.5"><Label>Inicio</Label><Input v-model="form.scheduled_start" type="datetime-local" /></div>
              <div class="space-y-1.5"><Label>Fin</Label><Input v-model="form.scheduled_end" type="datetime-local" /></div>
              <div class="space-y-1.5"><Label>Duración estimada (min)</Label><Input v-model.number="form.estimated_minutes" type="number" min="5" /></div>
            </div>
            <p v-if="durationError" class="text-xs text-rose-600">{{ durationError }}</p>

            <!-- Clínico -->
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <div class="space-y-1.5"><Label>Diagnóstico preoperatorio</Label><Input v-model="form.diagnosis_pre" placeholder="ej. Colelitiasis" /></div>
              <div class="space-y-1.5"><Label>Procedimiento planeado</Label><Input v-model="form.procedure_planned" placeholder="ej. Colecistectomía laparoscópica" /></div>
              <div class="space-y-1.5">
                <Label>Lateralidad</Label>
                <Select v-model="form.laterality"><option value="">N/A</option><option value="izquierda">Izquierda</option><option value="derecha">Derecha</option><option value="bilateral">Bilateral</option></Select>
              </div>
              <div class="space-y-1.5">
                <Label>Tipo de anestesia</Label>
                <Select v-model="form.anesthesia_type"><option value="">—</option><option value="general">General</option><option value="regional">Regional</option><option value="local">Local</option><option value="sedacion">Sedación</option></Select>
              </div>
            </div>
            <div class="space-y-1.5"><Label>Notas / requerimientos especiales</Label><Textarea v-model="form.notes" rows="2" placeholder="ej. Arco en C, hemoderivados, equipo específico…" /></div>
          </div>

          <div class="flex shrink-0 items-center justify-between gap-2 border-t border-border px-6 py-4">
            <span class="text-xs text-muted-foreground">Estado inicial: <strong>Por confirmar</strong></span>
            <div class="flex gap-2">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="!form.patient_id || !form.study_type_id || !form.payer_id || !!durationError" @click="saveSurgery">
                <Scissors class="h-4 w-4" /> Programar
              </Button>
            </div>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- Modal: detalle de cirugía -->
    <Dialog v-model:open="eventDetailModal" variant="modal" title="Detalle de cirugía" content-class="max-w-md">
      <template #default="{ close }">
        <div class="flex flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4"><h2 class="text-base font-semibold text-foreground">Detalle de cirugía</h2></div>
          <div v-if="selectedEvent" class="flex-1 space-y-2 overflow-y-auto px-6 py-5 text-sm">
            <div><span class="text-muted-foreground">Paciente:</span> <span class="font-medium text-foreground">{{ selectedEvent.extendedProps.patient }}</span></div>
            <div><span class="text-muted-foreground">Procedimiento:</span> {{ selectedEvent.extendedProps.procedure || '—' }}</div>
            <div class="flex items-center gap-1"><CalendarClock class="h-3.5 w-3.5 text-muted-foreground" /> {{ formatDateTime(selectedEvent.start) }}</div>
            <div v-if="selectedEvent.extendedProps.room"><span class="text-muted-foreground">Quirófano:</span> {{ selectedEvent.extendedProps.room }}</div>
            <div v-if="selectedEvent.extendedProps.surgeon"><span class="text-muted-foreground">Cirujano:</span> {{ selectedEvent.extendedProps.surgeon }}</div>
            <div v-if="selectedEvent.extendedProps.anesthesiologist"><span class="text-muted-foreground">Anestesiólogo:</span> {{ selectedEvent.extendedProps.anesthesiologist }}</div>
            <div><span class="text-muted-foreground">Unidad:</span> {{ selectedEvent.extendedProps.branch }}</div>
            <div class="flex flex-wrap items-center gap-2">
              <Badge variant="secondary">{{ selectedEvent.extendedProps.status }}</Badge>
              <Badge v-if="selectedEvent.extendedProps.priority === 'urgente'" variant="destructive">Urgente</Badge>
              <Badge v-if="selectedEvent.extendedProps.confirmed" variant="success">Confirmada</Badge>
            </div>

            <!-- Control transoperatorio -->
            <div class="mt-3 rounded-md border border-border bg-muted/20 p-3">
              <div class="mb-2 text-[11px] font-medium uppercase tracking-wide text-muted-foreground">Control transoperatorio</div>
              <Button v-if="!selectedEvent.extendedProps.confirmed" variant="secondary" size="sm" class="mb-2 w-full" @click="confirmSurgery">
                <CheckCircle2 class="h-3.5 w-3.5" /> Confirmar paciente (ayuno + financiero)
              </Button>
              <div class="grid grid-cols-2 gap-1.5">
                <Button
                  v-for="t in TIME_MARKS" :key="t.mark" variant="secondary" size="sm"
                  :disabled="t.mark === 'incision' && !selectedEvent.extendedProps.timeOutReady"
                  :title="t.mark === 'incision' && !selectedEvent.extendedProps.timeOutReady ? 'Bloqueado: valida la pausa quirúrgica (Time Out) en el checklist de cirugía segura' : ''"
                  @click="markTime(t.mark)"
                >{{ t.label }}</Button>
              </div>
              <p v-if="!selectedEvent.extendedProps.timeOutReady" class="mt-1 flex items-center gap-1 text-[11px] text-amber-600">
                <Lock class="h-3 w-3" /> Incisión bloqueada hasta validar el Time Out (checklist de cirugía segura).
              </p>
              <div class="mt-2 flex gap-1.5">
                <Button variant="primary" size="sm" class="flex-1" @click="setStatus('finalizada')">Finalizar</Button>
                <Button variant="destructive" size="sm" class="flex-1" @click="setStatus('cancelada')">Cancelar</Button>
              </div>
            </div>
          </div>
          <div class="flex shrink-0 justify-end border-t border-border px-6 py-4"><Button variant="secondary" @click="close">Cerrar</Button></div>
        </div>
      </template>
    </Dialog>
  </AppLayout>
</template>
