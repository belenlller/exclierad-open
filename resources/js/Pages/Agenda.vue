<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { router, Link } from '@inertiajs/vue3';
import {
  CalendarPlus, Plus, ChevronLeft, ChevronRight, CheckCircle2,
  Search, MapPin, CalendarClock, Activity, X, UserPlus, Lock, History,
} from 'lucide-vue-next';
import { useAutosave } from '@/composables/useAutosave';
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
import PossibleDuplicates from '@/Components/Patients/PossibleDuplicates.vue';
import { requestJson } from '@/lib/http';
import AgendaBatchDialog from '@/Components/Ris/AgendaBatchDialog.vue';
import AgendaDeferredDialog from '@/Components/Ris/AgendaDeferredDialog.vue';
import { CalendarDays, CalendarX, Wand2, ShieldAlert } from 'lucide-vue-next';
import PendingAppointments from '@/Components/Matriz2/PendingAppointments.vue';

// ── Props (ver AgendaController::index) ──────────────────────────────────────
const props = defineProps({
  patients: { type: Array, default: () => [] },
  studyTypes: { type: Array, default: () => [] },
  branches: { type: Array, default: () => [] },
  doctors: { type: Array, default: () => [] },
  equipment: { type: Array, default: () => [] }, // recursos (equipos/salas)
  payers: { type: Array, default: () => [] }, // dependencias (el precio depende de ésta)
  selectedBranchId: { type: Number, default: null }, // unidad activa (selector global)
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
const colorMode = ref('modality'); // 'modality' | 'status'
const rawEvents = ref([]);

const isResourceView = computed(() => view.value.startsWith('resource'));

// Unidad activa = la del selector GLOBAL del layout (prop del backend).
// null = "Todas las unidades" (muestra equipos/eventos de todas).
const branchFilter = computed(() => props.selectedBranchId);

// ── Color por modalidad o por estado (paleta sobria, DESIGN-SYSTEM §3) ───────
// Fondo a baja opacidad + borde y texto del tono. Nada de neón.
// Códigos estándar del catálogo (DemoCatalogSeeder): TC, RM, RX, US, MG, DO.
const MODALITY_COLORS = {
  TC: { bg: 'rgba(13,148,136,0.12)', border: '#0d9488', text: '#0f766e' }, // teal (acento)
  RM: { bg: 'rgba(99,102,241,0.12)', border: '#6366f1', text: '#4338ca' }, // indigo
  RX: { bg: 'rgba(100,116,139,0.14)', border: '#64748b', text: '#334155' }, // slate
  US: { bg: 'rgba(8,145,178,0.12)', border: '#0891b2', text: '#0e7490' },  // cyan
  MG: { bg: 'rgba(225,29,72,0.10)', border: '#e11d48', text: '#be123c' },  // rose
  DO: { bg: 'rgba(217,119,6,0.12)', border: '#d97706', text: '#b45309' },  // amber
};
// Alias de códigos alternos (catálogos capturados con otra convención).
MODALITY_COLORS.TAC = MODALITY_COLORS.TC;
MODALITY_COLORS.CT = MODALITY_COLORS.TC;
MODALITY_COLORS.MR = MODALITY_COLORS.RM;
MODALITY_COLORS.USG = MODALITY_COLORS.US;
const STATUS_COLORS = {
  sky:     { bg: 'rgba(14,165,233,0.12)', border: '#0ea5e9', text: '#0369a1' },
  amber:   { bg: 'rgba(245,158,11,0.14)', border: '#f59e0b', text: '#b45309' },
  emerald: { bg: 'rgba(16,185,129,0.12)', border: '#10b981', text: '#047857' },
  rose:    { bg: 'rgba(244,63,94,0.12)',  border: '#f43f5e', text: '#be123c' },
  neutral: { bg: 'rgba(100,116,139,0.12)', border: '#64748b', text: '#334155' },
};

function toneForStatus(status) {
  const s = (status || '').toLowerCase();
  if (s.includes('cancel')) return 'rose';
  if (s.includes('entreg') || s.includes('aprob')) return 'emerald';
  if (s.includes('retraso') || s.includes('espera') || s.includes('para entrega')) return 'amber';
  if (s.includes('proceso') || s.includes('agend') || s.includes('revis') || s.includes('genera')) return 'sky';
  return 'neutral';
}

function colorFor(ev) {
  if (colorMode.value === 'modality') {
    return MODALITY_COLORS[ev.extendedProps?.modalityCode] ?? STATUS_COLORS.neutral;
  }
  return STATUS_COLORS[toneForStatus(ev.extendedProps?.status)];
}

// ── Recursos y eventos derivados (filtrados por la unidad seleccionada) ─────
const resources = computed(() =>
  props.equipment.filter((e) => branchFilter.value == null || e.branchId === branchFilter.value),
);

const calendarEvents = computed(() =>
  rawEvents.value
    .filter((e) => branchFilter.value == null || e.extendedProps?.branchId === branchFilter.value)
    .map((e) => {
      // Bloqueos (Reservado): fondo tenue propio, sin paleta de modalidad/estado.
      if (e.extendedProps?.isBlock) {
        return { ...e, backgroundColor: 'rgba(100,116,139,0.18)', textColor: '#475569' };
      }
      const c = colorFor(e);
      return { ...e, backgroundColor: c.bg, borderColor: c.border, textColor: c.text };
    }),
);

// ── Leyenda según el modo de color ───────────────────────────────────────────
const legend = computed(() => {
  if (colorMode.value === 'modality') {
    return [
      { key: 'TC', label: 'TC · Tomografía', color: MODALITY_COLORS.TC.border },
      { key: 'RM', label: 'RM · Resonancia', color: MODALITY_COLORS.RM.border },
      { key: 'RX', label: 'RX · Radiografía', color: MODALITY_COLORS.RX.border },
      { key: 'US', label: 'US · Ultrasonido', color: MODALITY_COLORS.US.border },
      { key: 'MG', label: 'MG · Mastografía', color: MODALITY_COLORS.MG.border },
      { key: 'DO', label: 'DO · Densitometría', color: MODALITY_COLORS.DO.border },
    ];
  }
  return [
    { key: 'sky', label: 'En proceso / Agendado', color: STATUS_COLORS.sky.border },
    { key: 'amber', label: 'Pendiente / Retraso / Para entrega', color: STATUS_COLORS.amber.border },
    { key: 'emerald', label: 'Entregado / Aprobado', color: STATUS_COLORS.emerald.border },
    { key: 'rose', label: 'Cancelado', color: STATUS_COLORS.rose.border },
  ];
});

// ── Título del periodo (según vista) ─────────────────────────────────────────
const periodTitle = computed(() => {
  const d = viewDate.value;
  if (view.value === 'dayGridMonth') {
    return d.toLocaleDateString('es-MX', { month: 'long', year: 'numeric' });
  }
  if (view.value === 'timeGridWeek') {
    const start = new Date(d);
    start.setDate(d.getDate() - d.getDay()); // semana domingo-sábado (firstDay=0)
    const end = new Date(start);
    end.setDate(start.getDate() + 6);
    const fmt = (x) => x.toLocaleDateString('es-MX', { day: 'numeric', month: 'short' });
    return `${fmt(start)} – ${fmt(end)} ${end.getFullYear()}`;
  }
  return d.toLocaleDateString('es-MX', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
});

// ── Navegación ───────────────────────────────────────────────────────────────
function shift(dir) {
  const d = new Date(viewDate.value);
  if (view.value === 'timeGridWeek') d.setDate(d.getDate() + 7 * dir);
  else if (view.value === 'dayGridMonth') d.setMonth(d.getMonth() + dir);
  else d.setDate(d.getDate() + dir); // día / recurso
  viewDate.value = d;
}
function goToday() { viewDate.value = new Date(); }
function setView(key) { view.value = key; }

// ── Contenido de cada bloque (legible: paciente · estudio · hora, sin truncar
//    lo esencial). En mes va en una línea compacta. ───────────────────────────
function esc(s) {
  return String(s ?? '').replace(/[&<>"]/g, (c) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]
  ));
}
function eventContent(info) {
  const ep = info.event.extendedProps || {};
  if (ep.isBlock) {
    return { html: `<div class="cr-ev"><span class="cr-ev__study">${esc(info.event.title)}</span></div>` };
  }
  const time = (info.event.start || new Date()).toLocaleTimeString('es-MX', {
    hour: '2-digit', minute: '2-digit', hour12: false,
  });
  const patient = esc(ep.patient || info.event.title);
  const study = esc(ep.study || '');
  const isMonth = (info.view?.type || view.value) === 'dayGridMonth';
  if (isMonth) {
    return { html: `<div class="cr-ev cr-ev--month"><span class="cr-ev__time">${time}</span><span class="cr-ev__patient">${patient}</span></div>` };
  }
  return {
    html: `<div class="cr-ev"><span class="cr-ev__time">${time}</span><span class="cr-ev__patient">${patient}</span><span class="cr-ev__study">${study}</span></div>`,
  };
}

// Opciones passthrough hacia EC (densidad legible + render propio del bloque).
const calendarOptions = computed(() => ({
  // Franjas de 15 min (regla v1/PDF: duración mínima de cita = 15 min).
  slotDuration: '00:15:00',
  slotHeight: 28,
  eventContent,
  // PA-03: arrastrar y redimensionar citas Agendadas (cada evento trae `editable` del servidor).
  editable: false,
  eventDrop: (info) => moveAppointment(info),
  eventResize: (info) => moveAppointment(info),
}));

// ── Matriz 2, renglones 45 y 55: soltar una solicitud sin cita en la agenda ───────────────
const calendarRef = ref(null);
const pendingRef = ref(null);
function onExternalDrop(e) {
  const raw = e.dataTransfer?.getData('application/x-exclie-study');
  if (!raw) return;
  const { id, minutes } = JSON.parse(raw);
  const point = calendarRef.value?.getApi()?.dateFromPoint(e.clientX, e.clientY);
  if (!point?.date) { appointmentError.value = 'Suelta la solicitud sobre un horario de la agenda.'; return; }
  const start = new Date(point.date);
  const payload = { study_date: toLocalInput(start), scheduled_end: toLocalInput(new Date(start.getTime() + (minutes || 30) * 60000)) };
  if (point.resource) payload.equipment_id = Number(point.resource.id);
  appointmentError.value = '';
  router.patch(`/agenda/appointments/${id}`, payload, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => { reloadEvents(); pendingRef.value?.reload(); },
    onError: (errors) => { appointmentError.value = Object.values(errors).flat().join(' '); },
  });
}

// ── Mover / redimensionar / editar / borrar cita (PA-03, paridad con el viejo) ─
const appointmentError = ref('');
function reloadEvents() { onDatesSet({ start: viewDate.value, end: viewDate.value }); }
function moveAppointment(info) {
  const ev = info.event;
  const payload = {
    study_date: toLocalInput(ev.start),
    scheduled_end: toLocalInput(ev.end ?? new Date(ev.start.getTime() + 30 * 60000)),
  };
  // En la vista por recurso, soltar en otra columna cambia el equipo.
  if (info.newResource) payload.equipment_id = Number(info.newResource.id);
  appointmentError.value = '';
  router.patch(`/agenda/appointments/${ev.id}`, payload, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => reloadEvents(),
    onError: (errors) => {
      info.revert();
      appointmentError.value = Object.values(errors).flat().join(' ');
    },
  });
}

const editForm = ref({ study_date: '', scheduled_end: '', equipment_id: null, doctor_id: null, notes: '' });
const editErrors = ref({});
const editSaving = ref(false);
const deleteConfirm = ref(false);
const deleteReason = ref('');
const editEquipment = computed(() => {
  const branchId = selectedEvent.value?.extendedProps?.branchId;
  return props.equipment.filter((e) => e.branchId === branchId);
});
function saveAppointmentEdit() {
  editSaving.value = true;
  editErrors.value = {};
  router.patch(`/agenda/appointments/${selectedEvent.value.id}`, editForm.value, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => { eventDetailModal.value = false; reloadEvents(); },
    onError: (errors) => { editErrors.value = errors; },
    onFinish: () => { editSaving.value = false; },
  });
}
function deleteAppointment() {
  editSaving.value = true;
  editErrors.value = {};
  router.delete(`/agenda/appointments/${selectedEvent.value.id}`, {
    data: { reason: deleteReason.value || null },
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => { eventDetailModal.value = false; reloadEvents(); },
    onError: (errors) => { editErrors.value = errors; },
    onFinish: () => { editSaving.value = false; },
  });
}

// ── Carga de eventos por rango visible (lo dispara EC en datesSet) ───────────
function ymd(d) {
  const x = new Date(d);
  return new Date(x.getTime() - x.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
}
function onDatesSet(info) {
  const start = ymd(info.start);
  const end = ymd(info.end);
  const bq = branchFilter.value != null ? `&branch_id=${branchFilter.value}` : '';
  requestJson(`/agenda/events?start=${start}&end=${end}${bq}`).then((res) => {
    if (res.ok) rawEvents.value = res.data;
    else console.error('Error cargando eventos de agenda:', res.message);
  });
}

// ── Detalle al hover (popover ligero) ────────────────────────────────────────
const hover = ref(null);
function onEventEnter(info) {
  const ep = info.event.extendedProps || {};
  const je = info.jsEvent;
  hover.value = {
    patient: ep.patient || info.event.title,
    study: ep.study || '',
    branch: ep.branch || '',
    status: ep.status || '',
    modalityCode: ep.modalityCode || '',
    time: (info.event.start || new Date()).toLocaleString('es-MX', {
      weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
    }),
    x: je ? je.clientX : 0,
    y: je ? je.clientY : 0,
  };
}
function onEventLeave() { hover.value = null; }

// ── Detalle al clic (modal existente) ────────────────────────────────────────
const eventDetailModal = ref(false);
const selectedEvent = ref(null);
function onEventClick(ev) {
  const ep = ev.extendedProps || {};
  if (ep.isBlock) return;
  selectedEvent.value = {
    id: ev.id,
    title: ev.title,
    start: ev.start,
    extendedProps: ep,
  };
  editForm.value = {
    study_date: toLocalInput(ev.start),
    scheduled_end: toLocalInput(ev.end ?? new Date(ev.start.getTime() + 30 * 60000)),
    equipment_id: ep.equipmentId ?? null,
    doctor_id: ep.doctorId ?? null,
    notes: ep.notes ?? '',
  };
  editErrors.value = {};
  deleteConfirm.value = false;
  deleteReason.value = '';
  hover.value = null;
  eventDetailModal.value = true;
}
function formatDateTime(value) {
  if (!value) return '';
  return new Date(value).toLocaleString('es-MX', {
    weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit',
  });
}

// ── Crear cita — paridad v1: inicio/fin, equipo, dependencia, paciente con
//    edad/teléfonos, alta rápida (REGISTRAR), buscador de estudios con precio,
//    Reservar (bloqueo sin paciente). Autoguardado transversal (useAutosave). ──
const scheduleModal = ref(false);
const successVisible = ref(!!props.successMessage);
const patientSearchQuery = ref('');
const patientAutocompleteList = ref([]);
const selectedPatient = ref(null); // objeto completo (edad, nacimiento, teléfonos)

const scheduleForm = ref({
  patient_id: null,
  branch_id: null,
  equipment_id: null,
  payer_id: null,
  study_date: '',
  scheduled_end: '',
  study_type_ids: [],
  doctor_id: null,
  notes: '',
  is_reserve: false,       // true = bloquear horario sin paciente (v1 "Reservar")
  reserve_reason: '',
  selected_studies: [],    // [{id, name, price}] para chips + total (UI)
});

// Autoguardado: borrador server + localStorage; se ofrece restaurar al abrir.
const draft = useAutosave('agenda.cita', scheduleForm);

// Equipos de la unidad del formulario (para el select de equipo).
const formBranchEquipment = computed(() =>
  props.equipment.filter((e) => e.branchId === scheduleForm.value.branch_id),
);

// ── Salas por tipo de estudio y siguiente cita disponible (cédula 89, 93 y 95) ──
const batchOpen = ref(false);
const deferredOpen = ref(false);
const roomsForStudies = ref(null); // null = sin estudios elegidos: se listan todas las salas de la unidad
const nextSlotHint = ref('');
const roomOptions = computed(() => {
  if (scheduleForm.value.is_reserve || roomsForStudies.value === null) return formBranchEquipment.value;
  const counts = Object.fromEntries(roomsForStudies.value.map((r) => [r.equipment_id, r.slots.length]));
  return formBranchEquipment.value.filter((e) => e.id in counts)
    .map((e) => ({ ...e, title: `${e.title} (${counts[e.id]} huecos ese día)` }));
});
async function loadRoomsForStudies() {
  const f = scheduleForm.value;
  if (!f.study_type_ids?.length || !f.branch_id || !f.study_date) { roomsForStudies.value = null; return; }
  const qs = new URLSearchParams({ branch_id: f.branch_id, date: f.study_date.substring(0, 10) });
  f.study_type_ids.forEach((id) => qs.append('study_type_ids[]', id));
  const res = await requestJson(`/agenda/disponibilidad?${qs}`);
  roomsForStudies.value = res.ok ? res.data.rooms : null;
  if (roomsForStudies.value && f.equipment_id && !roomsForStudies.value.some((r) => r.equipment_id === f.equipment_id)) {
    f.equipment_id = null;
  }
}
watch(() => [scheduleForm.value.branch_id, scheduleForm.value.study_type_ids?.length, (scheduleForm.value.study_date || '').substring(0, 10)],
  loadRoomsForStudies);
async function proposeNextSlot() {
  const f = scheduleForm.value;
  const qs = new URLSearchParams({ branch_id: f.branch_id, from: f.study_date || toLocalInput(new Date()) });
  f.study_type_ids.forEach((id) => qs.append('study_type_ids[]', id));
  if (f.equipment_id) qs.append('equipment_id', f.equipment_id);
  const res = await requestJson(`/agenda/siguiente?${qs}`);
  if (!res.ok) { nextSlotHint.value = res.message; return; }
  f.study_date = toLocalInput(new Date(res.data.start));
  f.scheduled_end = toLocalInput(new Date(res.data.end));
  f.equipment_id = res.data.equipment_id;
  nextSlotHint.value = `Propuesta: ${new Date(res.data.start).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' })} en ${res.data.title}.`;
}

watch(patientSearchQuery, async (val) => {
  if (val && val.length >= 2) {
    const res = await requestJson(`/patients/autocomplete?q=${encodeURIComponent(val)}`);
    if (res.ok) patientAutocompleteList.value = res.data;
  } else {
    patientAutocompleteList.value = [...props.patients];
  }
});

function pickPatient(p) {
  scheduleForm.value.patient_id = p.id;
  selectedPatient.value = p;
  patientSearchQuery.value = '';
}

// ── Alta rápida de paciente ──────────────────────────────────────────────────
const showQuickRegister = ref(false);
const quickSaving = ref(false);
const quickError = ref('');      // mensaje general (red, permisos, sesión)
const quickErrors = ref({});     // errores de validación por campo (422 del servidor)
const emptyQuickForm = () => ({
  first_name: '', paternal_last_name: '', maternal_last_name: '',
  phone_primary: '', birth_date: '', gender: 'O', curp: '',
});
const quickForm = ref(emptyQuickForm());

// CURP opcional con validación RENAPO (misma ruta que Pacientes). La verificación la sella el servidor.
const quickCurp = ref({ validating: false, status: '', message: '' });
async function validateQuickCurp() {
  const curp = (quickForm.value.curp || '').toUpperCase().trim();
  if (curp.length !== 18) return;
  quickCurp.value = { validating: true, status: '', message: '' };
  const res = await requestJson('/identity/validate-curp', { method: 'POST', body: { curp } });
  quickCurp.value = {
    validating: false,
    status: res.ok ? (res.data?.status ?? 'error') : 'error',
    message: res.ok ? (res.data?.message ?? '') : (res.message || 'No se pudo validar la CURP.'),
  };
}

// Aviso de posibles duplicados (misma lógica del servidor que el alta completa).
const quickDup = ref({ visible: false, candidates: [], high: 75 });

async function fetchDuplicates() {
  const res = await requestJson('/patients/duplicates', {
    method: 'POST',
    body: { ...quickForm.value, birth_date: quickForm.value.birth_date || null },
  });
  if (!res.ok) return [];
  quickDup.value.high = res.data?.high ?? 75;
  return res.data?.candidates || [];
}

async function showDuplicates() {
  const candidates = await fetchDuplicates();
  if (candidates.length) quickDup.value = { ...quickDup.value, visible: true, candidates };
  return candidates.length > 0;
}

async function quickRegister(duplicateConfirmed = null) {
  quickError.value = '';
  quickErrors.value = {};
  quickSaving.value = true;
  try {
    // Antes de guardar: posibles duplicados (solo la primera vez; "Registrar de todos modos" los salta).
    if (duplicateConfirmed === null && await showDuplicates()) return;

    const res = await requestJson('/patients/quick', {
      method: 'POST',
      body: { ...quickForm.value, duplicate_confirmed: !!duplicateConfirmed },
    });
    if (!res.ok) {
      // Duplicado de puntaje alto sin confirmar (p. ej. alguien lo registró mientras tanto): aviso.
      if (res.errors.duplicate_confirmed && await showDuplicates()) return;
      quickErrors.value = res.errors;
      // Los errores por campo van junto a cada campo; el mensaje general, solo si no hay campos.
      if (!Object.keys(res.errors).length || res.errors.duplicate_confirmed) quickError.value = res.errors.duplicate_confirmed || res.message;
      return;
    }
    pickPatient(res.data);
    showQuickRegister.value = false;
    quickDup.value = { visible: false, candidates: [], high: quickDup.value.high };
    quickForm.value = emptyQuickForm();
  } finally {
    quickSaving.value = false;
  }
}

// Usar un expediente existente en lugar de registrar otro.
function useExistingPatient(candidate) {
  pickPatient(candidate);
  showQuickRegister.value = false;
  quickDup.value = { visible: false, candidates: [], high: quickDup.value.high };
}

// ── Buscador de estudios con precio (paridad v1 Select2; motor Scout/Meili) ──
const studyQuery = ref('');
const studyResults = ref([]);
let studySearchTimer = null;

watch(studyQuery, (val) => {
  clearTimeout(studySearchTimer);
  if (!val || val.length < 2) { studyResults.value = []; return; }
  studySearchTimer = setTimeout(async () => {
    const payer = scheduleForm.value.payer_id ?? '';
    // La unidad de la cita filtra los servicios que ofrece (catálogo por unidad).
    const branch = scheduleForm.value.branch_id ?? '';
    const res = await requestJson(`/agenda/study-types?q=${encodeURIComponent(val)}&payer_id=${payer}&branch_id=${branch}`);
    studyResults.value = res.ok ? res.data : [];
  }, 250);
});

// Si cambia la dependencia (precios) o la unidad (servicios que ofrece), relanzar búsqueda.
watch(() => [scheduleForm.value.payer_id, scheduleForm.value.branch_id], () => {
  if (studyQuery.value.length >= 2) {
    const q = studyQuery.value;
    studyQuery.value = '';
    studyQuery.value = q;
  }
});

// Fin propuesto = inicio + suma de las duraciones capturadas en Catálogos (si ninguno la tiene, se
// deja el fin como está). Recepción puede corregirlo; el servidor valida horario y empalmes.
function applyDuration() {
  const mins = scheduleForm.value.selected_studies.reduce((sum, st) => sum + (Number(st.durationMinutes) || 0), 0);
  if (!mins || !scheduleForm.value.study_date) return;
  const start = new Date(scheduleForm.value.study_date);
  scheduleForm.value.scheduled_end = toLocalInput(new Date(start.getTime() + mins * 60000));
}

function addStudy(st) {
  if (!scheduleForm.value.study_type_ids.includes(st.id)) {
    scheduleForm.value.study_type_ids.push(st.id);
    scheduleForm.value.selected_studies.push(st);
    applyDuration();
  }
  studyQuery.value = '';
  studyResults.value = [];
}

function removeStudy(id) {
  scheduleForm.value.study_type_ids = scheduleForm.value.study_type_ids.filter((x) => x !== id);
  scheduleForm.value.selected_studies = scheduleForm.value.selected_studies.filter((x) => x.id !== id);
  applyDuration();
}

const estimatedTotal = computed(() =>
  scheduleForm.value.selected_studies.reduce((sum, s) => sum + (Number(s.price) || 0), 0),
);

// ── Apertura del modal ───────────────────────────────────────────────────────
function toLocalInput(date) {
  return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().substring(0, 16);
}

// Unidad por omisión de una cita: la del filtro si se puede agendar ahí (activa y a su alcance); si el
// filtro es una sede histórica o «todas», la primera unidad donde sí se agenda.
function formDefaultBranch() {
  const ids = props.branches.map((b) => b.id);
  return ids.includes(branchFilter.value) ? branchFilter.value : (ids[0] ?? null);
}

// PV-03: la cita nace sin convenio, como paciente particular («Público en General»), no con el
// primer convenio alfabético; sin ese convenio en el catálogo, vacío (el servidor pone el particular).
function publicPayerId() {
  const norm = (t) => String(t ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
  const hit = props.payers.find((p) => ['publico en general', 'publico general', 'particular'].includes(norm(p.name)));
  return hit?.id ?? null;
}

function resetScheduleForm(startDate = new Date(), equipmentId = null) {
  const end = new Date(startDate.getTime() + 30 * 60000); // fin default +30 min
  scheduleForm.value = {
    patient_id: null,
    branch_id: formDefaultBranch(),
    equipment_id: equipmentId,
    payer_id: publicPayerId(),
    study_date: toLocalInput(startDate),
    scheduled_end: toLocalInput(end),
    study_type_ids: [],
    doctor_id: null,
    notes: '',
    is_reserve: false,
    reserve_reason: '',
    selected_studies: [],
  };
  selectedPatient.value = null;
  patientSearchQuery.value = '';
  studyQuery.value = '';
  nextSlotHint.value = '';
}

async function openModalWithDraftCheck() {
  scheduleErrors.value = {};
  scheduleModal.value = true;
  await draft.check();   // ofrece restaurar si hay borrador (banner en el modal)
  draft.start();         // empieza a vigilar/autoguardar
}

function openScheduleModal() {
  resetScheduleForm();
  openModalWithDraftCheck();
}

// Click en slot vacío del calendario → cita prellenada (fecha/hora y, en vista
// por recurso, el equipo de la columna clicada). Punto 4 del PDF.
function onDateClick(info) {
  // PA-13: quien solo consulta la agenda (el radiólogo) no abre el alta de cita.
  if (!vcan('menu.agenda', 'crear')) return;
  const equipmentId = info.resource ? Number(info.resource.id) : null;
  resetScheduleForm(info.date, equipmentId);
  openModalWithDraftCheck();
}

// Duración mínima 15 min (validación amable en cliente; el server la repite).
const durationError = computed(() => {
  const { study_date, scheduled_end } = scheduleForm.value;
  if (!study_date || !scheduled_end) return '';
  const diff = (new Date(scheduled_end) - new Date(study_date)) / 60000;
  if (diff < 15) return 'La duración mínima de una cita es de 15 minutos.';
  return '';
});

// Errores del servidor al agendar o reservar (se limpian al abrir el modal).
const scheduleErrors = ref({});
const scheduleErrorList = computed(() => Object.values(scheduleErrors.value).flat());

function saveAppointment() {
  if (durationError.value) return;
  scheduleErrors.value = {};

  if (scheduleForm.value.is_reserve) {
    // Reservar = bloqueo sin paciente (v1 "Reservar"). equipment_id null = toda la unidad.
    router.post('/agenda/blocks', {
      branch_id: scheduleForm.value.branch_id,
      equipment_id: scheduleForm.value.equipment_id,
      starts_at: scheduleForm.value.study_date,
      ends_at: scheduleForm.value.scheduled_end,
      reason: scheduleForm.value.reserve_reason || null,
    }, {
      onSuccess: () => {
        draft.clear();
        scheduleModal.value = false;
        onDatesSet({ start: viewDate.value, end: viewDate.value });
      },
      onError: (errors) => { scheduleErrors.value = errors; },
    });
    return;
  }

  router.post('/agenda/appointments', scheduleForm.value, {
    onSuccess: () => {
      draft.clear();
      scheduleModal.value = false;
      onDatesSet({ start: viewDate.value, end: viewDate.value });
    },
    onError: (errors) => { scheduleErrors.value = errors; },
  });
}

onMounted(() => {
  scheduleForm.value.branch_id = formDefaultBranch();
  patientAutocompleteList.value = [...props.patients];
});
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1500px] space-y-6">
      <!-- Aviso de éxito -->
      <div
        v-if="successVisible && successMessage"
        class="cr-rise flex items-center justify-between gap-3 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
      >
        <span class="flex items-center gap-2">
          <CheckCircle2 class="h-4 w-4 shrink-0" />
          {{ successMessage }}
        </span>
        <button
          type="button"
          class="rounded-md p-1 text-emerald-600 transition-colors hover:bg-emerald-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-400"
          @click="successVisible = false"
        >
          <X class="h-4 w-4" />
        </button>
      </div>

      <!-- Error al mover o redimensionar una cita (la cita regresa a su lugar) -->
      <div
        v-if="appointmentError"
        class="flex items-center justify-between gap-3 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
      >
        <span>{{ appointmentError }}</span>
        <button type="button" class="rounded-md p-1 text-rose-600 hover:bg-rose-100" @click="appointmentError = ''">
          <X class="h-4 w-4" />
        </button>
      </div>

      <div class="grid grid-cols-1 gap-6 lg:grid-cols-5">
        <!-- Panel lateral: programación + leyenda -->
        <Card class="cr-rise lg:col-span-1">
          <CardContent class="space-y-5">
            <div>
              <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground">
                <CalendarPlus class="h-[18px] w-[18px] text-primary" />
                Programación
              </h2>
              <p class="mt-2 text-xs text-muted-foreground">
                Elija la vista y la unidad arriba, o registre una cita con el botón rápido.
              </p>
            </div>

            <Button v-if="vcan('menu.agenda', 'crear')" variant="primary" class="w-full" @click="openScheduleModal">
              <Plus class="h-4 w-4" />
              Agendar Cita Rápida
            </Button>
            <!-- Cédula 86 y 88: varias citas o una serie desde una ventana; 80: diferidas por reprogramar. -->
            <Button v-if="vcan('menu.agenda', 'crear')" variant="secondary" class="w-full" @click="batchOpen = true">
              <CalendarDays class="h-4 w-4" />
              Varias citas o serie
            </Button>
            <Button variant="secondary" class="w-full" @click="deferredOpen = true">
              <CalendarX class="h-4 w-4" />
              Citas diferidas
            </Button>
            <!-- Matriz 2, renglones 52 y 54: reglas de conflicto, festivos y bloqueos por modalidad. -->
            <Link href="/agenda/reglas" class="inline-flex w-full items-center justify-center gap-2 rounded-md border border-border px-3 py-2 text-sm font-medium hover:bg-muted">
              <ShieldAlert class="h-4 w-4" /> Reglas y festivos
            </Link>
            <!-- Matriz 2, renglones 45 y 55: solicitudes sin cita que se arrastran a la agenda. -->
            <PendingAppointments v-if="vcan('menu.agenda', 'editar')" ref="pendingRef" :branch-id="branchFilter" />

            <div class="h-px bg-border"></div>

            <!-- Modo de color -->
            <div>
              <h3 class="mb-2 text-xs font-medium uppercase tracking-wider text-muted-foreground">
                Color por
              </h3>
              <div class="inline-flex rounded-md border border-border p-0.5">
                <button
                  type="button"
                  :class="[
                    'rounded px-2.5 py-1 text-xs font-medium transition-colors',
                    colorMode === 'modality' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                  ]"
                  @click="colorMode = 'modality'"
                >
                  Modalidad
                </button>
                <button
                  type="button"
                  :class="[
                    'rounded px-2.5 py-1 text-xs font-medium transition-colors',
                    colorMode === 'status' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                  ]"
                  @click="colorMode = 'status'"
                >
                  Estado
                </button>
              </div>
            </div>

            <!-- Leyenda -->
            <div>
              <h3 class="mb-3 text-xs font-medium uppercase tracking-wider text-muted-foreground">
                {{ colorMode === 'modality' ? 'Modalidades' : 'Estatus de Franjas' }}
              </h3>
              <ul class="space-y-2">
                <li
                  v-for="item in legend"
                  :key="item.key"
                  class="flex items-center gap-2.5 text-xs text-foreground"
                >
                  <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: item.color }"></span>
                  {{ item.label }}
                </li>
              </ul>
            </div>
          </CardContent>
        </Card>

        <!-- Calendario -->
        <Card class="cr-rise lg:col-span-4">
          <CardContent class="space-y-4">
            <!-- Toolbar: selector de vista (arriba-izquierda) + navegación + unidad -->
            <div class="flex flex-wrap items-center justify-between gap-3">
              <div class="flex flex-wrap items-center gap-3">
                <!-- Selector de vista -->
                <div class="inline-flex rounded-md border border-border p-0.5">
                  <button
                    v-for="v in VIEWS"
                    :key="v.key"
                    type="button"
                    :class="[
                      'rounded px-3 py-1.5 text-xs font-medium transition-colors',
                      view === v.key ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                    ]"
                    @click="setView(v.key)"
                  >
                    {{ v.label }}
                  </button>
                </div>

                <!-- Navegación -->
                <div class="flex items-center gap-1">
                  <Button variant="secondary" size="icon" aria-label="Anterior" @click="shift(-1)">
                    <ChevronLeft class="h-[18px] w-[18px]" />
                  </Button>
                  <Button variant="secondary" size="icon" aria-label="Siguiente" @click="shift(1)">
                    <ChevronRight class="h-[18px] w-[18px]" />
                  </Button>
                  <Button variant="secondary" size="sm" @click="goToday">Hoy</Button>
                </div>

                <h2 class="text-base font-semibold capitalize text-foreground">{{ periodTitle }}</h2>
              </div>
            </div>

            <!-- Render del calendario -->
            <div
              :class="[
                'cr-agenda h-[calc(100vh-13rem)] min-h-[640px] overflow-hidden rounded-lg border border-border',
                isResourceView ? 'cr-agenda--resource' : '',
              ]"
              @dragover.prevent
              @drop.prevent="onExternalDrop"
            >
              <EventCalendar
                ref="calendarRef"
                :view="view"
                :date="viewDate"
                :events="calendarEvents"
                :resources="resources"
                :options="calendarOptions"
                @dates-set="onDatesSet"
                @event-click="onEventClick"
                @event-mouse-enter="onEventEnter"
                @event-mouse-leave="onEventLeave"
                @date-click="onDateClick"
              />
            </div>
            <p v-if="isResourceView && !resources.length" class="text-xs text-muted-foreground">
              Esta unidad no tiene equipos registrados. Agréguelos en Catálogos para usar la vista por recurso.
            </p>
          </CardContent>
        </Card>
      </div>
    </div>

    <!-- Popover de detalle al hover -->
    <Teleport to="body">
      <div
        v-if="hover"
        class="pointer-events-none fixed z-50 w-64 rounded-lg border border-border bg-popover p-3 text-popover-foreground shadow-[0_8px_24px_rgba(15,23,42,0.12)]"
        :style="{ left: Math.min(hover.x + 14, 99999) + 'px', top: (hover.y + 14) + 'px' }"
      >
        <p class="text-sm font-semibold text-foreground">{{ hover.patient }}</p>
        <p class="mt-0.5 text-xs text-muted-foreground">{{ hover.study }}</p>
        <div class="mt-2 space-y-1 text-xs">
          <p class="flex items-center gap-1.5 font-mono tabular-nums text-foreground">
            <CalendarClock class="h-3.5 w-3.5 text-muted-foreground" /> {{ hover.time }}
          </p>
          <p class="flex items-center gap-1.5 text-foreground">
            <MapPin class="h-3.5 w-3.5 text-muted-foreground" /> {{ hover.branch }}
          </p>
          <p class="flex items-center gap-1.5 text-foreground">
            <Activity class="h-3.5 w-3.5 text-muted-foreground" /> {{ hover.status }}
            <span v-if="hover.modalityCode" class="text-muted-foreground">· {{ hover.modalityCode }}</span>
          </p>
        </div>
      </div>
    </Teleport>

    <!-- ── DIÁLOGO: AGENDAR NUEVA CITA ─────────────────────────────────────── -->
    <Dialog v-model:open="scheduleModal" variant="modal" title="Agendar Nueva Cita" content-class="max-w-xl">
      <template #default="{ close }">
        <div class="flex max-h-[90vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
              <CalendarPlus class="h-[18px] w-[18px] text-primary" />
              Agendar Nueva Cita
            </h2>
          </div>

          <div class="flex-1 space-y-4 overflow-y-auto px-6 py-5">
            <!-- Borrador recuperable (autoguardado) -->
            <div
              v-if="draft.restoreAvailable.value"
              class="flex items-center justify-between gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-700"
            >
              <span class="flex items-center gap-1.5"><History class="h-3.5 w-3.5" /> Hay una captura sin terminar.</span>
              <span class="flex gap-2">
                <button type="button" class="font-medium underline" @click="draft.restore()">Recuperar</button>
                <button type="button" class="text-amber-600/80" @click="draft.discard()">Descartar</button>
              </span>
            </div>

            <!-- Reservar (bloqueo sin paciente, paridad v1) -->
            <label class="flex items-center gap-2.5 text-sm text-foreground">
              <input v-model="scheduleForm.is_reserve" type="checkbox" class="cr-check" />
              <Lock class="h-4 w-4 text-muted-foreground" />
              Reservar horario (sin paciente): mantenimiento, ausencia, bloqueo
            </label>

            <!-- Paciente (solo citas) -->
            <div v-if="!scheduleForm.is_reserve" class="space-y-1.5">
              <div class="flex items-center justify-between">
                <Label>Paciente</Label>
                <button
                  type="button"
                  class="flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                  @click="showQuickRegister = !showQuickRegister"
                >
                  <UserPlus class="h-3.5 w-3.5" /> Registrar nuevo
                </button>
              </div>

              <!-- Alta rápida -->
              <div v-if="showQuickRegister && quickDup.visible" class="rounded-md border border-border bg-muted/40 p-3">
                <PossibleDuplicates
                  :candidates="quickDup.candidates"
                  :high="quickDup.high"
                  :busy="quickSaving"
                  compact
                  choose-label="Usar este paciente"
                  @choose="useExistingPatient"
                  @continue="(high) => { quickDup.visible = false; quickRegister(!!high); }"
                  @back="quickDup.visible = false"
                />
              </div>
              <div v-else-if="showQuickRegister" class="space-y-2 rounded-md border border-border bg-muted/40 p-3">
                <!-- Cada error de validación del servidor va junto a su campo. -->
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                  <div class="space-y-1">
                    <Input v-model="quickForm.first_name" placeholder="Nombre *" aria-label="Nombre" :aria-invalid="!!quickErrors.first_name" :invalid="!!quickErrors.first_name" />
                    <p v-if="quickErrors.first_name" class="text-xs text-rose-600">{{ quickErrors.first_name }}</p>
                  </div>
                  <div class="space-y-1">
                    <Input v-model="quickForm.paternal_last_name" placeholder="Apellido paterno *" aria-label="Apellido paterno" :aria-invalid="!!quickErrors.paternal_last_name" :invalid="!!quickErrors.paternal_last_name" />
                    <p v-if="quickErrors.paternal_last_name" class="text-xs text-rose-600">{{ quickErrors.paternal_last_name }}</p>
                  </div>
                  <div class="space-y-1">
                    <Input v-model="quickForm.maternal_last_name" placeholder="Apellido materno" aria-label="Apellido materno" :aria-invalid="!!quickErrors.maternal_last_name" :invalid="!!quickErrors.maternal_last_name" />
                    <p v-if="quickErrors.maternal_last_name" class="text-xs text-rose-600">{{ quickErrors.maternal_last_name }}</p>
                  </div>
                </div>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                  <div class="space-y-1">
                    <Input v-model="quickForm.phone_primary" placeholder="Teléfono *" aria-label="Teléfono" :aria-invalid="!!quickErrors.phone_primary" :invalid="!!quickErrors.phone_primary" />
                    <p v-if="quickErrors.phone_primary" class="text-xs text-rose-600">{{ quickErrors.phone_primary }}</p>
                  </div>
                  <div class="space-y-1">
                    <Input v-model="quickForm.birth_date" type="date" aria-label="Fecha de nacimiento (obligatoria)" title="Fecha de nacimiento *" :aria-invalid="!!quickErrors.birth_date" :invalid="!!quickErrors.birth_date" />
                    <p v-if="quickErrors.birth_date" class="text-xs text-rose-600">{{ quickErrors.birth_date }}</p>
                  </div>
                  <Select v-model="quickForm.gender">
                    <option value="O">Género…</option>
                    <option value="F">Femenino</option>
                    <option value="M">Masculino</option>
                  </Select>
                </div>
                <!-- CURP opcional: la verificada evita expedientes duplicados entre sedes. -->
                <div class="space-y-1">
                  <div class="flex gap-2">
                    <Input
                      v-model="quickForm.curp"
                      maxlength="18"
                      class="font-mono uppercase"
                      placeholder="CURP (opcional)"
                      aria-label="CURP (opcional)"
                      :aria-invalid="!!quickErrors.curp"
                      :invalid="!!quickErrors.curp"
                      @input="quickCurp = { validating: false, status: '', message: '' }"
                    />
                    <Button variant="secondary" size="sm" type="button" :disabled="(quickForm.curp || '').length !== 18 || quickCurp.validating" @click="validateQuickCurp">
                      {{ quickCurp.validating ? 'Validando…' : (quickCurp.status === 'valid' ? 'Verificada' : 'Validar') }}
                    </Button>
                  </div>
                  <p v-if="quickErrors.curp" class="text-xs text-rose-600">{{ quickErrors.curp }}</p>
                  <p v-else-if="quickCurp.message" class="text-xs" :class="quickCurp.status === 'valid' ? 'text-emerald-700' : 'text-amber-700'">{{ quickCurp.message }}</p>
                  <p v-if="$page.props.demoRed?.curp_simulada" class="text-xs text-amber-700">Validación de CURP con RENAPO simulada en esta demostración.</p>
                </div>
                <p v-if="quickError" class="text-xs text-rose-600">{{ quickError }}</p>
                <div class="flex justify-end">
                  <Button variant="primary" size="sm" :disabled="quickSaving" @click="quickRegister()">
                    <UserPlus class="h-3.5 w-3.5" />
                    {{ quickSaving ? 'Registrando…' : 'Registrar paciente' }}
                  </Button>
                </div>
              </div>

              <div class="relative">
                <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
                <Input v-model="patientSearchQuery" class="pl-9" placeholder="Escriba nombre o teléfono para buscar..." />
              </div>

              <!-- Datos del paciente seleccionado (edad · nacimiento · teléfonos) -->
              <div
                v-if="selectedPatient"
                class="flex flex-wrap items-center gap-x-3 gap-y-1 rounded-md border border-teal-100 bg-teal-50/60 px-3 py-2 text-xs text-teal-800"
              >
                <span class="text-sm font-semibold">{{ selectedPatient.full_name ?? selectedPatient.fullName ?? selectedPatient.label }}</span>
                <span v-if="selectedPatient.age != null">{{ selectedPatient.age }} años</span>
                <span v-if="selectedPatient.birth_date" class="font-mono tabular-nums">{{ selectedPatient.birth_date }}</span>
                <span v-if="selectedPatient.phone_primary" class="font-mono tabular-nums">{{ selectedPatient.phone_primary }}</span>
                <span v-if="selectedPatient.studies_count != null">{{ selectedPatient.studies_count }} estudios previos</span>
              </div>

              <div v-if="patientSearchQuery.length >= 2" class="max-h-44 overflow-y-auto rounded-md border border-border">
                <button
                  v-for="p in patientAutocompleteList"
                  :key="p.id"
                  type="button"
                  class="block w-full px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                  :class="scheduleForm.patient_id === p.id ? 'bg-teal-50 text-teal-700' : ''"
                  @click="pickPatient(p)"
                >
                  {{ p.label ?? p.fullName }}
                </button>
                <p v-if="!patientAutocompleteList.length" class="px-3 py-2 text-xs text-muted-foreground">
                  Sin coincidencias.
                </p>
              </div>
              <p v-else-if="!selectedPatient" class="text-xs text-muted-foreground">Escriba al menos 2 caracteres para buscar.</p>
            </div>

            <!-- Unidad · Equipo · Dependencia -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
              <div class="space-y-1.5">
                <Label>Unidad</Label>
                <Select v-model="scheduleForm.branch_id">
                  <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </Select>
              </div>
              <div class="space-y-1.5">
                <Label>Equipo / Sala</Label>
                <Select v-model="scheduleForm.equipment_id">
                  <option :value="null">{{ scheduleForm.is_reserve ? 'Todos (unidad completa)' : 'Sin asignar' }}</option>
                  <option v-for="e in roomOptions" :key="e.id" :value="e.id">{{ e.title }}</option>
                </Select>
                <p v-if="!scheduleForm.is_reserve && roomsForStudies" class="text-[11px] text-muted-foreground">
                  {{ roomsForStudies.length ? 'Solo las salas que hacen estos estudios.' : 'Ninguna sala de la unidad hace estos estudios.' }}
                </p>
              </div>
              <div v-if="!scheduleForm.is_reserve" class="space-y-1.5">
                <Label>Dependencia / Convenio</Label>
                <Select v-model="scheduleForm.payer_id">
                  <option v-if="scheduleForm.payer_id === null" :value="null">Particular (sin convenio)</option>
                  <option v-for="py in payers" :key="py.id" :value="py.id">{{ py.name }}</option>
                </Select>
              </div>
            </div>

            <!-- Inicio · Fin (mínimo 15 min) -->
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <div class="space-y-1.5">
                <Label>Inicio</Label>
                <Input v-model="scheduleForm.study_date" type="datetime-local" />
              </div>
              <div class="space-y-1.5">
                <Label>Fin</Label>
                <Input v-model="scheduleForm.scheduled_end" type="datetime-local" />
              </div>
            </div>
            <p v-if="durationError" class="text-xs text-rose-600">{{ durationError }}</p>
            <div v-if="!scheduleForm.is_reserve" class="flex flex-wrap items-center gap-2">
              <Button variant="secondary" size="sm" type="button" :disabled="!scheduleForm.study_type_ids.length" @click="proposeNextSlot">
                <Wand2 class="h-4 w-4" /> Siguiente disponible
              </Button>
              <span v-if="nextSlotHint" class="text-xs text-muted-foreground">{{ nextSlotHint }}</span>
            </div>

            <!-- Motivo de la reserva -->
            <div v-if="scheduleForm.is_reserve" class="space-y-1.5">
              <Label>Motivo de la reserva</Label>
              <Input v-model="scheduleForm.reserve_reason" placeholder="ej. Mantenimiento del TAC" />
            </div>

            <!-- Estudios: buscador con precio (escribir → filtrar; paridad v1) -->
            <div v-if="!scheduleForm.is_reserve" class="space-y-1.5">
              <Label>Estudios / Servicios Requeridos</Label>
              <div class="relative">
                <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" />
                <Input v-model="studyQuery" class="pl-9" placeholder="Escriba para buscar estudios (ej. tomografía)..." />
              </div>
              <div v-if="studyResults.length" class="max-h-44 overflow-y-auto rounded-md border border-border">
                <button
                  v-for="st in studyResults"
                  :key="st.id"
                  type="button"
                  class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-muted focus-visible:bg-muted focus-visible:outline-none"
                  @click="addStudy(st)"
                >
                  <span>{{ st.name }} <span class="text-xs text-muted-foreground">{{ st.modalityCode }}</span></span>
                  <span class="font-mono text-xs tabular-nums text-muted-foreground">
                    {{ st.price != null ? '$ ' + Number(st.price).toLocaleString('es-MX', { minimumFractionDigits: 2 }) : 's/precio' }}
                  </span>
                </button>
              </div>
              <p v-else-if="studyQuery.length >= 2" class="text-xs text-muted-foreground">Sin coincidencias.</p>

              <!-- Seleccionados + total estimado -->
              <div v-if="scheduleForm.selected_studies.length" class="space-y-1.5 pt-1">
                <div
                  v-for="st in scheduleForm.selected_studies"
                  :key="st.id"
                  class="flex items-center justify-between gap-2 rounded-md border border-teal-100 bg-teal-50/60 px-3 py-1.5 text-sm text-teal-800"
                >
                  <span>{{ st.name }}</span>
                  <span class="flex items-center gap-2">
                    <span class="font-mono text-xs tabular-nums">
                      {{ st.price != null ? '$ ' + Number(st.price).toLocaleString('es-MX', { minimumFractionDigits: 2 }) : '—' }}
                    </span>
                    <button type="button" class="rounded p-0.5 text-teal-600 hover:bg-teal-100" @click="removeStudy(st.id)">
                      <X class="h-3.5 w-3.5" />
                    </button>
                  </span>
                </div>
                <p class="text-right text-xs text-muted-foreground">
                  Subtotal estimado (s/IVA):
                  <span class="font-mono font-semibold tabular-nums text-foreground">
                    $ {{ estimatedTotal.toLocaleString('es-MX', { minimumFractionDigits: 2 }) }}
                  </span>
                </p>
              </div>
            </div>

            <div v-if="!scheduleForm.is_reserve" class="space-y-1.5">
              <Label>Médico Tratante / Enviado por</Label>
              <Select v-model="scheduleForm.doctor_id">
                <option :value="null">Sin asignar</option>
                <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
              </Select>
            </div>

            <div v-if="!scheduleForm.is_reserve" class="space-y-1.5">
              <Label>Notas / Indicaciones Preparatorias</Label>
              <Textarea v-model="scheduleForm.notes" rows="3" />
            </div>

            <!-- Lo que el servidor rechazó (horario de la unidad, reserva, equipo ocupado, unidad ajena…) -->
            <div v-if="scheduleErrorList.length" role="alert" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
              <p v-for="(msg, i) in scheduleErrorList" :key="i">{{ msg }}</p>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-between gap-2 border-t border-border px-6 py-4">
            <span v-if="draft.lastSavedAt.value" class="text-[11px] text-muted-foreground">
              Borrador guardado {{ draft.lastSavedAt.value.toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) }}
            </span>
            <span v-else></span>
            <span class="flex gap-2">
              <Button variant="secondary" @click="close">Cancelar</Button>
              <Button variant="primary" :disabled="!!durationError" @click="saveAppointment">
                <component :is="scheduleForm.is_reserve ? Lock : CalendarPlus" class="h-4 w-4" />
                {{ scheduleForm.is_reserve ? 'Reservar Horario' : 'Agendar Cita' }}
              </Button>
            </span>
          </div>
        </div>
      </template>
    </Dialog>

    <!-- ── DIÁLOGO: DETALLES DE CITA ───────────────────────────────────────── -->
    <Dialog v-model:open="eventDetailModal" variant="modal" title="Detalles de Cita" content-class="max-w-md">
      <template #default="{ close }">
        <!-- BX-09: cabecera y pie fijos, cuerpo desplazable; el diálogo nunca pasa de 90vh -->
        <div v-if="selectedEvent" class="flex max-h-[90vh] flex-col">
          <div class="shrink-0 border-b border-border px-6 py-4">
            <h2 class="text-base font-semibold text-foreground">Detalles de Cita</h2>
          </div>

          <div class="min-h-0 flex-1 overflow-y-auto">
            <div class="space-y-4 px-6 py-5">
              <div>
                <span class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Paciente</span>
                <p class="mt-0.5 text-sm font-semibold text-foreground">
                  {{ selectedEvent.extendedProps.patient ?? selectedEvent.title }}
                </p>
              </div>

              <div>
                <span class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Estudios</span>
                <div class="mt-1">
                  <Badge tone="teal">{{ selectedEvent.extendedProps.study }}</Badge>
                </div>
              </div>

              <div class="grid grid-cols-2 gap-4">
                <div>
                  <span class="flex items-center gap-1 text-xs font-medium uppercase tracking-wider text-muted-foreground">
                    <CalendarClock class="h-3.5 w-3.5" /> Fecha / Hora
                  </span>
                  <p class="mt-0.5 font-mono text-sm font-medium tabular-nums text-foreground">
                    {{ formatDateTime(selectedEvent.start) }}
                  </p>
                </div>
                <div>
                  <span class="flex items-center gap-1 text-xs font-medium uppercase tracking-wider text-muted-foreground">
                    <MapPin class="h-3.5 w-3.5" /> Unidad
                  </span>
                  <p class="mt-0.5 text-sm font-medium text-foreground">
                    {{ selectedEvent.extendedProps.branch }}
                  </p>
                </div>
              </div>

              <div class="border-t border-border pt-4">
                <span class="flex items-center gap-1 text-xs font-medium uppercase tracking-wider text-muted-foreground">
                  <Activity class="h-3.5 w-3.5" /> Estado Clínico
                </span>
                <div class="mt-1.5">
                  <Badge :tone="toneForStatus(selectedEvent.extendedProps.status)">
                    {{ selectedEvent.extendedProps.status }}
                  </Badge>
                </div>
              </div>
            </div>

            <!-- PA-03: editar o borrar la cita Agendada (Recepción y Admin, como en el viejo) -->
            <div v-if="selectedEvent.extendedProps.editable" class="space-y-3 border-t border-border px-6 py-4">
              <p class="text-xs font-medium uppercase tracking-wider text-muted-foreground">Reprogramar cita</p>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div>
                  <Label class="mb-1 block text-xs">Inicio</Label>
                  <Input v-model="editForm.study_date" type="datetime-local" />
                </div>
                <div>
                  <Label class="mb-1 block text-xs">Fin</Label>
                  <Input v-model="editForm.scheduled_end" type="datetime-local" />
                </div>
              </div>
              <div>
                <Label class="mb-1 block text-xs">Equipo / sala</Label>
                <Select v-model="editForm.equipment_id">
                  <option :value="null">Sin equipo</option>
                  <option v-for="e in editEquipment" :key="e.id" :value="e.id">{{ e.title ?? e.name }}</option>
                </Select>
              </div>
              <div>
                <Label class="mb-1 block text-xs">Médico que envía</Label>
                <Select v-model="editForm.doctor_id">
                  <option :value="null">Sin asignar</option>
                  <option v-for="d in doctors" :key="d.id" :value="d.id">{{ d.name }}</option>
                </Select>
              </div>
              <div>
                <Label class="mb-1 block text-xs">Notas</Label>
                <Textarea v-model="editForm.notes" rows="2" />
              </div>
              <p class="text-[11px] text-muted-foreground">Servicios y convenio se corrigen en la Lista de trabajo.</p>
              <div v-if="Object.keys(editErrors).length" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                {{ Object.values(editErrors).flat().join(' ') }}
              </div>
            </div>
          </div>

          <!-- BX-09: la confirmación de borrado va en el pie fijo, siempre a la vista -->
          <div v-if="selectedEvent.extendedProps.editable && deleteConfirm" class="shrink-0 space-y-2 border-t border-rose-200 bg-rose-50/60 px-6 py-3">
            <Label class="block text-xs text-rose-800">Motivo (opcional)</Label>
            <Input v-model="deleteReason" placeholder="p. ej. el paciente canceló por teléfono" />
            <div class="flex justify-end gap-2">
              <Button variant="secondary" size="sm" @click="deleteConfirm = false">No borrar</Button>
              <Button variant="destructive" size="sm" :disabled="editSaving" @click="deleteAppointment">Sí, borrar la cita</Button>
            </div>
          </div>

          <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
            <Button
              v-if="selectedEvent.extendedProps.editable && !deleteConfirm"
              variant="ghost"
              class="mr-auto text-rose-600 hover:bg-rose-50 hover:text-rose-700"
              @click="deleteConfirm = true"
            >
              Borrar cita
            </Button>
            <Button variant="secondary" @click="close">Cerrar</Button>
            <Button v-if="selectedEvent.extendedProps.editable" variant="primary" :disabled="editSaving" @click="saveAppointmentEdit">
              {{ editSaving ? 'Guardando…' : 'Guardar cambios' }}
            </Button>
          </div>
        </div>
      </template>
    </Dialog>
    <AgendaBatchDialog
      v-model:open="batchOpen"
      :branches="branches"
      :payers="payers"
      :default-branch-id="formDefaultBranch()"
      :default-payer-id="publicPayerId()"
      @saved="reloadEvents"
    />
    <AgendaDeferredDialog
      v-model:open="deferredOpen"
      :branch-id="branchFilter"
      :can-edit="vcan('menu.agenda', 'editar')"
      @rescheduled="reloadEvents"
    />
  </AppLayout>
</template>

<style scoped>
/* Checkbox sobrio con acento teal (DESIGN-SYSTEM §3), igual que en Pacientes. */
.cr-check {
  height: 1rem;
  width: 1rem;
  border-radius: 4px;
  accent-color: var(--primary);
  cursor: pointer;
}
</style>

<style>
/* ── Tematización de @event-calendar a los tokens del DESIGN-SYSTEM ──────────
   Mapeo de variables --ec-* a slate/teal, Geist, bordes finos y densidad.
   Global (no scoped) porque EC monta su propio DOM fuera del scope del SFC.
   Acotado a .cr-agenda para no afectar otros calendarios. */
.cr-agenda .ec {
  --ec-bg-color: var(--card);
  --ec-border-color: var(--border);
  --ec-text-color: var(--foreground);
  --ec-day-bg-color: var(--card);
  --ec-today-bg-color: color-mix(in srgb, var(--primary) 6%, var(--card));
  --ec-highlight-color: color-mix(in srgb, var(--primary) 12%, transparent);
  --ec-now-indicator-color: var(--primary);
  --ec-popup-bg-color: var(--popover);
  font-family: var(--font-sans);
  font-size: 0.8125rem; /* 13px, densidad clínica */
  color: var(--foreground);
  background: var(--card);
}
/* Vista por recurso: columnas con ancho cómodo (mín. 12rem) que llenan el espacio;
   con muchos equipos aparece scroll horizontal en vez de apretarse. */
.cr-agenda--resource .ec {
  --ec-col-width: minmax(12rem, 1fr);
}
/* Cabeceras de día y de recurso: estilo de tabla del DESIGN-SYSTEM. */
.cr-agenda .ec-header,
.cr-agenda .ec-col-head {
  color: var(--muted-foreground);
  font-weight: 500;
  text-transform: capitalize;
}
/* Horas del eje en Geist Mono con cifras tabulares. */
.cr-agenda .ec-time,
.cr-agenda .ec-sidebar,
.cr-agenda .ec-days .ec-day-head {
  font-family: var(--font-mono);
  font-variant-numeric: tabular-nums;
}
/* Bloques de evento: radio contenido, borde fino izquierdo de acento, legibles. */
.cr-agenda .ec-event {
  border: 1px solid var(--ec-event-border-color, transparent);
  border-left-width: 3px;
  border-radius: 6px;
  padding: 2px 6px;
  box-shadow: none;
}
.cr-agenda .cr-ev {
  display: flex;
  flex-direction: column;
  line-height: 1.25;
  overflow: hidden;
}
.cr-agenda .cr-ev--month {
  flex-direction: row;
  align-items: center;
  gap: 4px;
}
.cr-agenda .cr-ev__time {
  font-family: var(--font-mono);
  font-variant-numeric: tabular-nums;
  font-size: 0.6875rem; /* 11px */
  font-weight: 600;
  opacity: 0.9;
}
.cr-agenda .cr-ev__patient {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.cr-agenda .cr-ev__study {
  font-size: 0.6875rem;
  opacity: 0.78;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
/* Respetar reducción de movimiento. */
@media (prefers-reduced-motion: reduce) {
  .cr-agenda .ec * { transition: none !important; }
}
</style>
