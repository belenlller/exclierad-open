<script setup>
// Hemodiálisis — tablero de turnos. Arriba la ocupación de la semana (sesiones / puestos por turno);
// abajo el día elegido: puestos × turnos con el paciente de cada lugar. Un esquema recurrente genera
// sus sesiones en el servidor (DialysisScheduler); aquí se agenda, se mueve o se cancela una sesión
// suelta sin tocar la serie. Las reglas de cupo y los permisos viven en el servidor.
import { ref, reactive, computed, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  Droplets, ChevronLeft, ChevronRight, CalendarDays, Plus, Repeat, Armchair, MoveRight, XCircle,
  FileText, User, AlertTriangle, Search, Save, CalendarX2,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Dialog } from '@/Components/ui/dialog';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

const props = defineProps({
  day: { type: String, required: true },
  week: { type: Array, default: () => [] },
  shifts: { type: Array, default: () => [] },
  capacity: { type: Number, default: 0 },
  occupancy: { type: Object, default: () => ({}) },
  stations: { type: Array, default: () => [] },
  sessions: { type: Array, default: () => [] },
  schedules: { type: Array, default: () => [] },
  catalogs: { type: Object, required: true },
  can: { type: Object, required: true },
});

const page = usePage();
const err = (k) => {
  const v = page.props.errors?.[k];
  return Array.isArray(v) ? v[0] : v;
};
const errorList = computed(() => Object.values(page.props.errors ?? {}).map((v) => (Array.isArray(v) ? v[0] : v)));
const flashSuccess = computed(() => page.props.flash?.success);
const busy = ref(false);
const send = (method, url, data, onSuccess) => {
  busy.value = true;
  router[method](url, data, {
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => onSuccess?.(),
    onFinish: () => { busy.value = false; },
  });
};

// ── Fechas ───────────────────────────────────────────────────────────────────
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const todayIso = iso(new Date());
const parseIso = (s) => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
const addDays = (s, n) => { const d = parseIso(s); d.setDate(d.getDate() + n); return iso(d); };
const fmtLong = (s) => {
  const t = parseIso(s).toLocaleDateString('es-MX', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });
  return t.charAt(0).toUpperCase() + t.slice(1);
};
const fmtShort = (s) => (s ? parseIso(s.slice(0, 10)).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');

const goDay = (dia) => router.get('/hemodialisis', { dia }, { preserveState: true, preserveScroll: true });
const tab = ref('turnos');

// ── Tablero del día ──────────────────────────────────────────────────────────
const activeSessions = computed(() => props.sessions.filter((s) => !s.cancelled));
const cancelledSessions = computed(() => props.sessions.filter((s) => s.cancelled));
const slot = (stationId, shift) => activeSessions.value.find((s) => s.station_id === stationId && s.shift === shift);
// Puestos del tablero: los activos, más un inactivo si aún tiene sesión ese día.
const boardStations = computed(() => props.stations.filter((st) => st.active || activeSessions.value.some((s) => s.station_id === st.id)));
const unassigned = computed(() => activeSessions.value.filter((s) => !s.station_id));
// Registradas fuera del módulo sin hora capturada: no se sabe el turno (BM-03).
const noShift = computed(() => unassigned.value.filter((s) => !s.shift));
const occ = (date, shift) => props.occupancy?.[date]?.[shift] ?? 0;
const occTone = (n) => (props.capacity && n >= props.capacity ? 'amber' : n > 0 ? 'teal' : 'neutral');
const statusTone = (s) => ({ 8: 'sky', 1: 'sky', 9: 'amber', 11: 'emerald', 6: 'rose' }[s.status] ?? 'neutral');
const noteTone = (state) => ({ cerrada: 'emerald', firmada_enfermeria: 'sky', borrador: 'amber' }[state] ?? 'neutral');

// ── Búsqueda de paciente (autocompletar compartido) ──────────────────────────
const patientQuery = ref('');
const patientResults = ref([]);
let searchTimer = null;
watch(patientQuery, (q) => {
  clearTimeout(searchTimer);
  if (!q || q.length < 2) { patientResults.value = []; return; }
  searchTimer = setTimeout(async () => {
    try {
      const res = await fetch(`/patients/autocomplete?q=${encodeURIComponent(q)}`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin',
      });
      patientResults.value = res.ok ? await res.json() : [];
    } catch (_) { patientResults.value = []; }
  }, 250);
});

// ── Alta: esquema recurrente o sesión suelta ─────────────────────────────────
const blank = () => ({
  patient: null,
  weekdays: [],
  shift: props.shifts[0]?.number ?? 1,
  // '' = sin elegir (un <select> nativo no puede mostrar null); se manda como null.
  station_id: '',
  study_type_id: props.catalogs.sessionTypes[0]?.id ?? '',
  payer_id: '',
  physician_id: '',
  starts_on: addDays(todayIso, 1),
  ends_on: addDays(todayIso, 28),
  session_date: props.day,
  notes: '',
});
const form = reactive(blank());
const formMode = ref(null); // 'esquema' | 'sesion'
const openForm = (mode, preset = {}) => {
  Object.assign(form, blank(), preset);
  patientQuery.value = '';
  patientResults.value = [];
  formMode.value = mode;
};
const pickPatient = (p) => { form.patient = p; patientQuery.value = ''; patientResults.value = []; };
const toggleDay = (d) => {
  const n = Number(d);
  form.weekdays = form.weekdays.includes(n) ? form.weekdays.filter((x) => x !== n) : [...form.weekdays, n].sort();
};
// Vista previa del número de sesiones (el servidor genera las reales).
const preview = computed(() => {
  if (formMode.value !== 'esquema' || !form.starts_on || !form.ends_on || form.ends_on < form.starts_on) return 0;
  let n = 0;
  for (let d = form.starts_on; d <= form.ends_on; d = addDays(d, 1)) {
    const wd = parseIso(d).getDay() || 7;
    if (form.weekdays.includes(wd)) n += 1;
  }
  return n;
});
const submitForm = () => {
  const common = {
    patient_id: form.patient?.id ?? null,
    shift: form.shift,
    station_id: form.station_id || null,
    study_type_id: form.study_type_id,
    payer_id: form.payer_id || null,
    physician_id: form.physician_id || null,
  };
  if (formMode.value === 'esquema') {
    send('post', '/hemodialisis/esquemas', { ...common, weekdays: form.weekdays, starts_on: form.starts_on, ends_on: form.ends_on, notes: form.notes || null },
      () => { formMode.value = null; });
  } else {
    send('post', '/hemodialisis/sesiones', { ...common, session_date: form.session_date }, () => { formMode.value = null; });
  }
};

// ── Sesión: abrir nota, mover o cancelar ─────────────────────────────────────
const current = ref(null);
const action = ref(null); // null | 'mover' | 'cancelar'
const move = reactive({ session_date: '', shift: 1, station_id: '', reason: '' });
const cancelReason = ref('');
const openSession = (s) => {
  current.value = s;
  action.value = null;
  Object.assign(move, { session_date: s.date, shift: s.shift, station_id: s.station_id ?? '', reason: '' });
  cancelReason.value = '';
};
const submitMove = () => send('put', `/hemodialisis/sesiones/${current.value.id}/mover`, { ...move, station_id: move.station_id || null },
  () => { current.value = null; });
const submitCancel = () => send('post', `/hemodialisis/sesiones/${current.value.id}/cancelar`, { reason: cancelReason.value },
  () => { current.value = null; });
// Las registradas fuera del módulo se leen; no se mueven ni cancelan desde el tablero (BM-03).
const canMoveCurrent = computed(() => props.can.editar && current.value && !current.value.imported && [8, 7].includes(current.value.status));
const canCancelCurrent = computed(() => props.can.editar && current.value && !current.value.imported && ![4, 6].includes(current.value.status)
  && !['firmada_enfermeria', 'cerrada'].includes(current.value.note_state));

// ── Terminar esquema ─────────────────────────────────────────────────────────
const ending = ref(null);
const endForm = reactive({ from: todayIso, reason: '' });
const openEnd = (sc) => { ending.value = sc; Object.assign(endForm, { from: todayIso, reason: '' }); };
const submitEnd = () => send('post', `/hemodialisis/esquemas/${ending.value.id}/terminar`, { ...endForm }, () => { ending.value = null; });

// ── Puestos ──────────────────────────────────────────────────────────────────
const stationsOpen = ref(false);
const stationEdits = reactive({});
const newStation = reactive({ name: '', kind: 'sillon', machine: '', branch_id: props.catalogs.branches[0]?.id ?? null });
const openStations = () => {
  props.stations.forEach((s) => { stationEdits[s.id] = { name: s.name, kind: s.kind, machine: s.machine ?? '', active: s.active, sort_order: s.sort_order }; });
  stationsOpen.value = true;
};
const saveStation = (s) => send('put', `/hemodialisis/puestos/${s.id}`, { ...stationEdits[s.id], machine: stationEdits[s.id].machine || null });
const addStation = () => send('post', '/hemodialisis/puestos', { ...newStation, machine: newStation.machine || null, sort_order: props.stations.length + 1 },
  () => { Object.assign(newStation, { name: '', machine: '' }); });
watch(() => props.stations, () => { if (stationsOpen.value) openStations(); });

const shiftLabel = (n) => (n ? props.shifts.find((s) => s.number === n)?.label ?? `Turno ${n}` : 'Sin turno');
const stationName = (id) => props.stations.find((s) => s.id === id)?.name ?? 'Sin puesto';
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-7xl space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-xl font-semibold text-foreground">
            <Droplets class="h-5 w-5 text-primary" /> Hemodiálisis
          </h1>
          <p class="text-sm text-muted-foreground">
            Agenda por turnos: {{ shifts.map((s) => `${s.label} ${s.start}–${s.end}`).join(' · ') }}.
          </p>
        </div>
        <div v-if="can.agendar" class="flex flex-wrap gap-2">
          <Button variant="secondary" size="sm" @click="openStations"><Armchair class="h-4 w-4" /> Puestos</Button>
          <Button variant="secondary" size="sm" @click="openForm('sesion')"><Plus class="h-4 w-4" /> Sesión suelta</Button>
          <Button size="sm" @click="openForm('esquema')"><Repeat class="h-4 w-4" /> Nuevo esquema</Button>
        </div>
      </div>

      <div v-if="flashSuccess" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ flashSuccess }}</div>
      <div v-if="errorList.length && !formMode && !current && !ending && !stationsOpen" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700" role="alert">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <span>{{ errorList.join(' ') }}</span>
      </div>
      <div v-if="!capacity" class="rounded-md border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-700" role="status">
        No hay puestos activos. Da de alta los sillones o camas en «Puestos» para ver la ocupación.
      </div>

      <Tabs v-model="tab">
        <TabsList>
          <TabsTrigger value="turnos"><CalendarDays class="h-4 w-4" /> Turnos</TabsTrigger>
          <TabsTrigger value="esquemas"><Repeat class="h-4 w-4" /> Esquemas vigentes ({{ schedules.length }})</TabsTrigger>
        </TabsList>

        <!-- ════ TURNOS ════ -->
        <TabsContent value="turnos" class="space-y-4">
          <!-- Ocupación de la semana -->
          <Card>
            <CardContent class="space-y-3 py-4">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="text-sm font-medium text-foreground">Ocupación de la semana <span class="text-xs font-normal text-muted-foreground">(sesiones / {{ capacity }} puestos)</span></div>
                <div class="flex items-center gap-1">
                  <Button variant="ghost" size="sm" aria-label="Semana anterior" @click="goDay(addDays(day, -7))"><ChevronLeft class="h-4 w-4" /></Button>
                  <Button variant="secondary" size="sm" @click="goDay(todayIso)">Hoy</Button>
                  <Button variant="ghost" size="sm" aria-label="Semana siguiente" @click="goDay(addDays(day, 7))"><ChevronRight class="h-4 w-4" /></Button>
                  <Input type="date" class="h-8 w-40" :model-value="day" aria-label="Ir a la fecha" @change="(e) => e.target.value && goDay(e.target.value)" />
                </div>
              </div>
              <div class="overflow-x-auto">
                <table class="w-full border-collapse text-sm">
                  <thead>
                    <tr>
                      <th class="w-28 px-2 py-1.5 text-left text-xs font-medium text-muted-foreground">Turno</th>
                      <th v-for="d in week" :key="d.date" class="px-1 py-1.5 text-center text-xs font-medium">
                        <button
                          type="button"
                          :class="['w-full rounded-md px-2 py-1 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                   d.date === day ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted']"
                          :aria-current="d.date === day ? 'date' : undefined"
                          @click="goDay(d.date)"
                        >
                          {{ d.label }}<span v-if="d.date === todayIso" class="ml-1">· hoy</span>
                        </button>
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="s in shifts" :key="s.number" class="border-t border-border">
                      <td class="px-2 py-1.5 text-xs text-muted-foreground">{{ s.label }}<br><span class="font-mono tabular-nums">{{ s.start }}</span></td>
                      <td v-for="d in week" :key="d.date" class="px-1 py-1.5 text-center">
                        <Badge :tone="occTone(occ(d.date, s.number))" class="font-mono tabular-nums">
                          {{ occ(d.date, s.number) }}/{{ capacity }}<span v-if="capacity && occ(d.date, s.number) >= capacity" class="ml-1 font-sans">lleno</span>
                        </Badge>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </CardContent>
          </Card>

          <!-- Tablero del día -->
          <Card>
            <CardContent class="space-y-3 py-4">
              <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold text-foreground">{{ fmtLong(day) }}</h2>
                <span class="text-xs text-muted-foreground">{{ activeSessions.length }} sesiones</span>
              </div>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead class="w-40">Puesto</TableHead>
                    <TableHead v-for="s in shifts" :key="s.number">{{ s.label }} <span class="font-mono tabular-nums">{{ s.start }}–{{ s.end }}</span></TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  <TableRow v-for="st in boardStations" :key="st.id">
                    <TableCell class="align-top">
                      <div class="font-medium text-foreground">{{ st.name }}</div>
                      <div class="text-xs text-muted-foreground">{{ st.kind_label }}<span v-if="st.machine"> · {{ st.machine }}</span><span v-if="!st.active"> · inactivo</span></div>
                    </TableCell>
                    <TableCell v-for="sh in shifts" :key="sh.number" class="align-top">
                      <button
                        v-if="slot(st.id, sh.number)"
                        type="button"
                        class="w-full rounded-md border border-border bg-card px-2.5 py-1.5 text-left transition-colors duration-150 hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        @click="openSession(slot(st.id, sh.number))"
                      >
                        <div class="truncate text-sm font-medium text-foreground">{{ slot(st.id, sh.number).patient.name }}</div>
                        <div class="mt-1 flex flex-wrap gap-1">
                          <Badge :tone="statusTone(slot(st.id, sh.number))">{{ slot(st.id, sh.number).status_label }}</Badge>
                          <Badge v-if="slot(st.id, sh.number).note_state" :tone="noteTone(slot(st.id, sh.number).note_state)">{{ slot(st.id, sh.number).note_label }}</Badge>
                          <Badge v-if="slot(st.id, sh.number).moved" tone="neutral">Movida</Badge>
                          <Badge v-if="slot(st.id, sh.number).schedule" tone="neutral">{{ slot(st.id, sh.number).schedule }}</Badge>
                        </div>
                      </button>
                      <Button
                        v-else-if="can.agendar && st.active"
                        variant="ghost" size="sm" class="w-full justify-start text-xs"
                        :aria-label="`Agendar en ${st.name}, ${sh.label}`"
                        @click="openForm('sesion', { station_id: st.id, shift: sh.number, session_date: day })"
                      >
                        <Plus class="h-3.5 w-3.5" /> Libre
                      </Button>
                      <span v-else class="text-xs text-muted-foreground">Libre</span>
                    </TableCell>
                  </TableRow>
                  <TableRow v-if="unassigned.length">
                    <TableCell class="align-top"><div class="font-medium text-foreground">Sin puesto</div><div class="text-xs text-muted-foreground">Asignar al mover</div></TableCell>
                    <TableCell v-for="sh in shifts" :key="sh.number" class="space-y-1 align-top">
                      <button
                        v-for="s in unassigned.filter((u) => u.shift === sh.number)"
                        :key="s.id"
                        type="button"
                        class="w-full rounded-md border border-dashed border-border px-2.5 py-1.5 text-left text-sm hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        @click="openSession(s)"
                      >
                        {{ s.patient.name }} <Badge :tone="statusTone(s)">{{ s.status_label }}</Badge>
                        <Badge v-if="s.imported" tone="neutral">Fuera del módulo</Badge>
                      </button>
                    </TableCell>
                  </TableRow>
                  <TableRow v-if="noShift.length">
                    <TableCell class="align-top"><div class="font-medium text-foreground">Sin turno</div><div class="text-xs text-muted-foreground">Fuera del módulo, sin hora</div></TableCell>
                    <TableCell :colspan="shifts.length" class="align-top">
                      <div class="flex flex-wrap gap-1">
                        <button
                          v-for="s in noShift"
                          :key="s.id"
                          type="button"
                          class="rounded-md border border-dashed border-border px-2.5 py-1.5 text-left text-sm hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                          @click="openSession(s)"
                        >
                          {{ s.patient.name }} <Badge :tone="statusTone(s)">{{ s.status_label }}</Badge>
                        </button>
                      </div>
                    </TableCell>
                  </TableRow>
                </TableBody>
              </Table>

              <div v-if="cancelledSessions.length" class="space-y-1 border-t border-border pt-3">
                <div class="text-xs font-medium text-muted-foreground">Canceladas este día</div>
                <div v-for="s in cancelledSessions" :key="s.id" class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                  <XCircle class="h-3.5 w-3.5 text-rose-600" />
                  <span class="text-foreground">{{ s.patient.name }}</span> · {{ shiftLabel(s.shift) }} · {{ stationName(s.station_id) }}
                  <span v-if="s.cancel_reason">· {{ s.cancel_reason }}</span>
                </div>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ════ ESQUEMAS ════ -->
        <TabsContent value="esquemas">
          <Card>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Paciente</TableHead>
                  <TableHead>Días y turno</TableHead>
                  <TableHead>Puesto</TableHead>
                  <TableHead>Servicio / convenio</TableHead>
                  <TableHead>Periodo</TableHead>
                  <TableHead class="text-right">Pendientes</TableHead>
                  <TableHead />
                </TableRow>
              </TableHeader>
              <TableBody>
                <TableRow v-for="sc in schedules" :key="sc.id">
                  <TableCell>
                    <a :href="`/patients/${sc.patient.id}/expediente`" class="font-medium text-foreground hover:underline">{{ sc.patient.name }}</a>
                    <div v-if="sc.physician" class="text-xs text-muted-foreground">{{ sc.physician }}</div>
                  </TableCell>
                  <TableCell><span class="font-mono">{{ sc.weekdays }}</span> · {{ shiftLabel(sc.shift) }}</TableCell>
                  <TableCell>{{ sc.station ?? 'Sin puesto' }}</TableCell>
                  <TableCell>{{ sc.study_type }}<div class="text-xs text-muted-foreground">{{ sc.payer }}</div></TableCell>
                  <TableCell class="font-mono text-xs tabular-nums">{{ fmtShort(sc.starts_on) }} – {{ fmtShort(sc.ends_on) }}</TableCell>
                  <TableCell class="text-right font-mono tabular-nums">{{ sc.pending }}</TableCell>
                  <TableCell class="text-right">
                    <Button v-if="can.editar" variant="ghost" size="sm" @click="openEnd(sc)"><CalendarX2 class="h-4 w-4" /> Terminar</Button>
                  </TableCell>
                </TableRow>
                <TableRow v-if="!schedules.length">
                  <TableCell colspan="7" class="py-6 text-center text-xs text-muted-foreground">Sin esquemas vigentes.</TableCell>
                </TableRow>
              </TableBody>
            </Table>
          </Card>
        </TabsContent>
      </Tabs>
    </div>

    <!-- ════ Alta de esquema o de sesión suelta ════ -->
    <Dialog :open="!!formMode" variant="drawer" :title="formMode === 'esquema' ? 'Nuevo esquema' : 'Sesión suelta'" @update:open="(v) => { if (!v) formMode = null; }">
      <div class="border-b border-nav-2 bg-nav px-5 py-4 text-white">
        <div class="text-base font-semibold">{{ formMode === 'esquema' ? 'Nuevo esquema recurrente' : 'Sesión suelta' }}</div>
        <div class="text-xs text-slate-300">{{ formMode === 'esquema' ? 'Genera todas las sesiones del periodo.' : 'Una sola sesión, fuera de un esquema.' }}</div>
      </div>
      <form class="flex-1 space-y-4 overflow-y-auto px-5 py-4" @submit.prevent="submitForm">
        <div class="space-y-1.5">
          <Label for="hd-patient">Paciente</Label>
          <div v-if="form.patient" class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm">
            <span><User class="mr-1 inline h-4 w-4 text-muted-foreground" />{{ form.patient.full_name }} <span class="text-xs text-muted-foreground">#{{ form.patient.id }} · {{ form.patient.age ?? '—' }} años</span></span>
            <Button type="button" variant="ghost" size="sm" @click="form.patient = null">Cambiar</Button>
          </div>
          <div v-else class="relative">
            <Search class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input id="hd-patient" v-model="patientQuery" class="pl-8" placeholder="Nombre, apellido o número" autocomplete="off" :invalid="!!err('patient_id')" />
            <div v-if="patientResults.length" class="absolute z-10 mt-1 max-h-60 w-full overflow-y-auto rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
              <button v-for="p in patientResults" :key="p.id" type="button" class="block w-full px-3 py-2 text-left text-sm hover:bg-muted focus-visible:bg-muted focus-visible:outline-none" @click="pickPatient(p)">
                {{ p.full_name }} <span class="text-xs text-muted-foreground">#{{ p.id }} · {{ p.age ?? '—' }} años</span>
              </button>
            </div>
          </div>
          <p v-if="err('patient_id')" class="text-xs text-rose-600">{{ err('patient_id') }}</p>
        </div>

        <div v-if="formMode === 'esquema'" class="space-y-1.5">
          <Label>Días de la semana</Label>
          <div class="flex flex-wrap gap-1.5" role="group" aria-label="Días de la semana">
            <button
              v-for="(letter, d) in catalogs.weekdays"
              :key="d"
              type="button"
              :aria-pressed="form.weekdays.includes(Number(d))"
              :class="['h-9 w-10 rounded-md border text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                       form.weekdays.includes(Number(d)) ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card text-foreground hover:bg-muted']"
              @click="toggleDay(d)"
            >{{ letter }}</button>
          </div>
          <div class="flex gap-2 text-xs">
            <button type="button" class="text-primary hover:underline" @click="form.weekdays = [1, 3, 5]">L-Mi-V</button>
            <button type="button" class="text-primary hover:underline" @click="form.weekdays = [2, 4, 6]">M-J-S</button>
          </div>
          <p v-if="err('weekdays')" class="text-xs text-rose-600">{{ err('weekdays') }}</p>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div v-if="formMode === 'sesion'" class="col-span-2 space-y-1.5">
            <Label for="hd-date">Fecha</Label>
            <Input id="hd-date" v-model="form.session_date" type="date" :invalid="!!err('session_date')" />
            <p v-if="err('session_date')" class="text-xs text-rose-600">{{ err('session_date') }}</p>
          </div>
          <div class="space-y-1.5">
            <Label>Turno</Label>
            <Select v-model="form.shift" aria-label="Turno">
              <option v-for="s in shifts" :key="s.number" :value="s.number">{{ s.label }} ({{ s.start }})</option>
            </Select>
          </div>
          <div class="space-y-1.5">
            <Label>Puesto</Label>
            <Select v-model="form.station_id" aria-label="Puesto">
              <option value="">Sin puesto</option>
              <option v-for="s in stations.filter((x) => x.active)" :key="s.id" :value="s.id">{{ s.name }}</option>
            </Select>
            <p v-if="err('station_id')" class="text-xs text-rose-600">{{ err('station_id') }}</p>
          </div>
        </div>

        <div class="space-y-1.5">
          <Label>Servicio</Label>
          <Select v-model="form.study_type_id" aria-label="Servicio">
            <option v-for="t in catalogs.sessionTypes" :key="t.id" :value="t.id">{{ t.name }}</option>
          </Select>
          <p v-if="!catalogs.sessionTypes.length" class="text-xs text-amber-700">No hay servicios de hemodiálisis activos en el catálogo.</p>
          <p v-if="err('study_type_id')" class="text-xs text-rose-600">{{ err('study_type_id') }}</p>
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div class="space-y-1.5">
            <Label>Convenio</Label>
            <Select v-model="form.payer_id" aria-label="Convenio">
              <option value="" disabled>Elige…</option>
              <option v-for="p in catalogs.payers" :key="p.id" :value="p.id">{{ p.name }}</option>
            </Select>
            <p v-if="err('payer_id')" class="text-xs text-rose-600">{{ err('payer_id') }}</p>
          </div>
          <div class="space-y-1.5">
            <Label>Médico asignado</Label>
            <Select v-model="form.physician_id" aria-label="Médico asignado">
              <option value="">Sin asignar</option>
              <option v-for="m in catalogs.physicians" :key="m.id" :value="m.id">{{ m.name }}</option>
            </Select>
          </div>
        </div>

        <template v-if="formMode === 'esquema'">
          <div class="grid grid-cols-2 gap-3">
            <div class="space-y-1.5">
              <Label for="hd-from">Desde</Label>
              <Input id="hd-from" v-model="form.starts_on" type="date" :invalid="!!err('starts_on')" />
              <p v-if="err('starts_on')" class="text-xs text-rose-600">{{ err('starts_on') }}</p>
            </div>
            <div class="space-y-1.5">
              <Label for="hd-to">Hasta</Label>
              <Input id="hd-to" v-model="form.ends_on" type="date" :invalid="!!err('ends_on')" />
              <p v-if="err('ends_on')" class="text-xs text-rose-600">{{ err('ends_on') }}</p>
            </div>
          </div>
          <p class="text-xs text-muted-foreground">Máximo {{ catalogs.maxDays }} días por esquema. Se generarán <span class="font-mono font-medium tabular-nums text-foreground">{{ preview }}</span> sesiones.</p>
          <div class="space-y-1.5">
            <Label for="hd-notes">Notas</Label>
            <Textarea id="hd-notes" v-model="form.notes" rows="2" />
          </div>
        </template>

        <div class="flex justify-end gap-2 border-t border-border pt-4">
          <Button type="button" variant="secondary" @click="formMode = null">Cerrar</Button>
          <Button type="submit" :disabled="busy || !form.patient || !form.payer_id || (formMode === 'esquema' && !preview)">
            <Save class="h-4 w-4" /> {{ formMode === 'esquema' ? `Generar ${preview} sesiones` : 'Agendar' }}
          </Button>
        </div>
      </form>
    </Dialog>

    <!-- ════ Sesión: nota, mover, cancelar ════ -->
    <Dialog :open="!!current" title="Sesión" @update:open="(v) => { if (!v) current = null; }">
      <div v-if="current" class="space-y-4 p-5">
        <div>
          <div class="text-base font-semibold text-foreground">{{ current.patient.name }}</div>
          <div class="text-sm text-muted-foreground">{{ fmtShort(current.date) }} · {{ shiftLabel(current.shift) }} · {{ stationName(current.station_id) }}</div>
          <div class="mt-2 flex flex-wrap gap-1">
            <Badge :tone="statusTone(current)">{{ current.status_label }}</Badge>
            <Badge :tone="noteTone(current.note_state)">{{ current.note_label }}</Badge>
            <Badge v-if="current.schedule" tone="neutral">Esquema {{ current.schedule }}</Badge>
            <Badge v-if="current.moved" tone="neutral">Movida{{ current.move_reason ? `: ${current.move_reason}` : '' }}</Badge>
            <Badge v-if="current.imported" tone="neutral">Fuera del módulo</Badge>
          </div>
          <div v-if="current.payer" class="mt-1 text-xs text-muted-foreground">{{ current.payer }}</div>
          <p v-if="current.imported" class="mt-2 text-xs text-muted-foreground">Sesión registrada fuera del módulo: sin puesto ni esquema. Se consulta aquí; se opera desde la Lista de trabajo.</p>
        </div>

        <div v-if="!action" class="flex flex-wrap gap-2">
          <Button size="sm" @click="router.get(`/hemodialisis/sesion/${current.study_id}`)"><FileText class="h-4 w-4" /> Nota de sesión</Button>
          <Button variant="secondary" size="sm" as="a" :href="`/patients/${current.patient.id}/expediente`"><User class="h-4 w-4" /> Expediente</Button>
          <Button v-if="canMoveCurrent" variant="secondary" size="sm" @click="action = 'mover'"><MoveRight class="h-4 w-4" /> Mover</Button>
          <Button v-if="canCancelCurrent" variant="secondary" size="sm" @click="action = 'cancelar'"><XCircle class="h-4 w-4" /> Cancelar</Button>
        </div>

        <form v-if="action === 'mover'" class="space-y-3" @submit.prevent="submitMove">
          <p class="text-xs text-muted-foreground">Solo esta sesión cambia; el resto del esquema sigue igual.</p>
          <div class="grid grid-cols-3 gap-2">
            <div class="space-y-1.5"><Label for="mv-date">Fecha</Label><Input id="mv-date" v-model="move.session_date" type="date" /></div>
            <div class="space-y-1.5">
              <Label>Turno</Label>
              <Select v-model="move.shift" aria-label="Turno"><option v-for="s in shifts" :key="s.number" :value="s.number">{{ s.label }}</option></Select>
            </div>
            <div class="space-y-1.5">
              <Label>Puesto</Label>
              <Select v-model="move.station_id" aria-label="Puesto">
                <option value="">Sin puesto</option>
                <option v-for="s in stations.filter((x) => x.active)" :key="s.id" :value="s.id">{{ s.name }}</option>
              </Select>
            </div>
          </div>
          <div class="space-y-1.5"><Label for="mv-reason">Motivo</Label><Input id="mv-reason" v-model="move.reason" maxlength="255" /></div>
          <p v-for="k in ['station_id', 'patient_id', 'session', 'session_date']" v-show="err(k)" :key="k" class="text-xs text-rose-600">{{ err(k) }}</p>
          <div class="flex justify-end gap-2">
            <Button type="button" variant="secondary" size="sm" @click="action = null">Atrás</Button>
            <Button type="submit" size="sm" :disabled="busy">Mover sesión</Button>
          </div>
        </form>

        <form v-if="action === 'cancelar'" class="space-y-3" @submit.prevent="submitCancel">
          <p class="text-xs text-muted-foreground">Se cancela solo esta sesión y se libera el lugar.</p>
          <div class="space-y-1.5"><Label for="cx-reason">Motivo</Label><Input id="cx-reason" v-model="cancelReason" maxlength="255" :invalid="!!err('reason')" /></div>
          <p v-for="k in ['reason', 'session']" v-show="err(k)" :key="k" class="text-xs text-rose-600">{{ err(k) }}</p>
          <div class="flex justify-end gap-2">
            <Button type="button" variant="secondary" size="sm" @click="action = null">Atrás</Button>
            <Button type="submit" variant="destructive" size="sm" :disabled="busy || !cancelReason.trim()">Cancelar sesión</Button>
          </div>
        </form>
      </div>
    </Dialog>

    <!-- ════ Terminar esquema ════ -->
    <Dialog :open="!!ending" title="Terminar esquema" @update:open="(v) => { if (!v) ending = null; }">
      <form v-if="ending" class="space-y-3 p-5" @submit.prevent="submitEnd">
        <div class="text-base font-semibold text-foreground">Terminar esquema</div>
        <p class="text-sm text-muted-foreground">{{ ending.patient.name }} · {{ ending.label }}. Se cancelan las sesiones pendientes desde la fecha; las ya dadas no cambian.</p>
        <div class="space-y-1.5"><Label for="end-from">A partir de</Label><Input id="end-from" v-model="endForm.from" type="date" /></div>
        <div class="space-y-1.5"><Label for="end-reason">Motivo</Label><Input id="end-reason" v-model="endForm.reason" maxlength="255" :invalid="!!err('reason')" /></div>
        <p v-for="k in ['from', 'reason', 'schedule']" v-show="err(k)" :key="k" class="text-xs text-rose-600">{{ err(k) }}</p>
        <div class="flex justify-end gap-2">
          <Button type="button" variant="secondary" size="sm" @click="ending = null">Cerrar</Button>
          <Button type="submit" variant="destructive" size="sm" :disabled="busy || !endForm.reason.trim()">Terminar</Button>
        </div>
      </form>
    </Dialog>

    <!-- ════ Puestos ════ -->
    <Dialog :open="stationsOpen" variant="drawer" title="Puestos" @update:open="(v) => { stationsOpen = v; }">
      <div class="border-b border-nav-2 bg-nav px-5 py-4 text-white">
        <div class="text-base font-semibold">Puestos</div>
        <div class="text-xs text-slate-300">Sillones o camas con su máquina. No se borran: se desactivan.<template v-if="!can.puestos"> Solo el Administrador los da de alta o modifica.</template></div>
      </div>
      <div class="flex-1 space-y-3 overflow-y-auto px-5 py-4">
        <div v-for="s in stations" :key="s.id" class="space-y-2 rounded-md border border-border p-3">
          <div class="grid grid-cols-2 gap-2">
            <Input v-model="stationEdits[s.id].name" aria-label="Nombre" maxlength="60" :disabled="!can.puestos" />
            <Select v-model="stationEdits[s.id].kind" aria-label="Tipo" :disabled="!can.puestos">
              <option v-for="(lbl, k) in catalogs.kinds" :key="k" :value="k">{{ lbl }}</option>
            </Select>
            <Input v-model="stationEdits[s.id].machine" class="col-span-2" placeholder="Máquina (marca, modelo o serie)" aria-label="Máquina" maxlength="120" :disabled="!can.puestos" />
          </div>
          <div class="flex items-center justify-between">
            <label class="flex items-center gap-2 text-sm text-foreground">
              <input v-model="stationEdits[s.id].active" type="checkbox" class="h-4 w-4 rounded border-border accent-[var(--primary)]" :disabled="!can.puestos" /> Activo
            </label>
            <Button v-if="can.puestos" size="sm" variant="secondary" :disabled="busy" @click="saveStation(s)">Guardar</Button>
          </div>
        </div>
        <form v-if="can.puestos" class="space-y-2 rounded-md border border-dashed border-border p-3" @submit.prevent="addStation">
          <div class="text-sm font-medium text-foreground">Agregar puesto</div>
          <div class="grid grid-cols-2 gap-2">
            <Input v-model="newStation.name" placeholder="Sillón 1" aria-label="Nombre del puesto" maxlength="60" :invalid="!!err('name')" />
            <Select v-model="newStation.kind" aria-label="Tipo"><option v-for="(lbl, k) in catalogs.kinds" :key="k" :value="k">{{ lbl }}</option></Select>
            <Input v-model="newStation.machine" class="col-span-2" placeholder="Máquina (opcional)" aria-label="Máquina" maxlength="120" />
            <Select v-if="catalogs.branches.length > 1" v-model="newStation.branch_id" class="col-span-2" aria-label="Unidad">
              <option v-for="b in catalogs.branches" :key="b.id" :value="b.id">{{ b.name }}</option>
            </Select>
          </div>
          <p v-if="err('name')" class="text-xs text-rose-600">{{ err('name') }}</p>
          <div class="flex justify-end"><Button type="submit" size="sm" :disabled="busy || !newStation.name.trim()"><Plus class="h-4 w-4" /> Agregar</Button></div>
        </form>
      </div>
    </Dialog>
  </AppLayout>
</template>
