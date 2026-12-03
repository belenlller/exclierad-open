<script setup>
// Varias citas o una serie para el mismo paciente desde una sola ventana (cédula 86, 88, 89, 93 y 95):
// cada cita con sus estudios, su fecha y su sala (elegida, automática o la siguiente disponible). El
// servidor (AgendaPlanningController::storeBatch) valida todo junto: si una no cabe, no se crea ninguna.
import { computed, ref, watch } from 'vue';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { requestJson } from '@/lib/http';
import { AlertTriangle, CalendarPlus, Plus, Trash2, Wand2, X, Repeat } from 'lucide-vue-next';

const props = defineProps({
  open: { type: Boolean, default: false },
  branches: { type: Array, default: () => [] },
  payers: { type: Array, default: () => [] },
  defaultBranchId: { type: Number, default: null },
  defaultPayerId: { type: Number, default: null },
});
const emit = defineEmits(['update:open', 'saved']);

const toLocalInput = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().substring(0, 16);
const nextHour = () => { const d = new Date(); d.setMinutes(0, 0, 0); d.setHours(d.getHours() + 1); return d; };

const emptyRow = () => ({ studies: [], study_date: toLocalInput(nextHour()), equipment_id: null, auto_room: true, rooms: [], query: '', results: [], hint: '' });
const form = ref({});
const errors = ref({});
const saving = ref(false);

function reset() {
  form.value = {
    patient: null, patientQuery: '', patientResults: [],
    branch_id: props.defaultBranchId ?? props.branches[0]?.id ?? null,
    payer_id: props.defaultPayerId, priority: 'normal', notes: '',
    rows: [emptyRow()],
    series: false, every_days: 7, count: 4,
  };
  errors.value = {};
}
watch(() => props.open, (v) => { if (v) reset(); }, { immediate: true });

// Paciente
let pTimer = null;
watch(() => form.value.patientQuery, (val) => {
  clearTimeout(pTimer);
  if (!val || val.length < 2) { form.value.patientResults = []; return; }
  pTimer = setTimeout(async () => {
    const res = await requestJson(`/patients/autocomplete?q=${encodeURIComponent(val)}`);
    form.value.patientResults = res.ok ? res.data : [];
  }, 250);
});
const pickPatient = (p) => { form.value.patient = p; form.value.patientQuery = ''; form.value.patientResults = []; };

// Estudios por cita
const timers = new WeakMap();
function searchStudies(row) {
  clearTimeout(timers.get(row));
  if (!row.query || row.query.length < 2) { row.results = []; return; }
  timers.set(row, setTimeout(async () => {
    const res = await requestJson(`/agenda/study-types?q=${encodeURIComponent(row.query)}&branch_id=${form.value.branch_id ?? ''}&payer_id=${form.value.payer_id ?? ''}`);
    row.results = res.ok ? res.data : [];
  }, 250));
}
function addStudy(row, st) {
  if (!row.studies.some((x) => x.id === st.id)) row.studies.push(st);
  row.query = ''; row.results = [];
  loadRooms(row);
}
function removeStudy(row, id) { row.studies = row.studies.filter((x) => x.id !== id); loadRooms(row); }

// Salas que hacen esos estudios y sus huecos ese día (cédula 89)
async function loadRooms(row) {
  row.hint = '';
  if (!row.studies.length || !form.value.branch_id || !row.study_date) { row.rooms = []; return; }
  const qs = new URLSearchParams({ branch_id: form.value.branch_id, date: row.study_date.substring(0, 10) });
  row.studies.forEach((s) => qs.append('study_type_ids[]', s.id));
  const res = await requestJson(`/agenda/disponibilidad?${qs}`);
  row.rooms = res.ok ? res.data.rooms : [];
  if (row.equipment_id && !row.rooms.some((r) => r.equipment_id === row.equipment_id)) row.equipment_id = null;
  if (res.ok && !row.rooms.length) row.hint = 'Ninguna sala de la unidad hace estos estudios.';
}
watch(() => form.value.branch_id, () => (form.value.rows || []).forEach(loadRooms));

// Siguiente cita disponible por examen y modalidad (cédula 93)
async function nextSlot(row) {
  if (!row.studies.length) { row.hint = 'Primero elige los estudios.'; return; }
  const qs = new URLSearchParams({ branch_id: form.value.branch_id, from: row.study_date || toLocalInput(new Date()) });
  row.studies.forEach((s) => qs.append('study_type_ids[]', s.id));
  if (!row.auto_room && row.equipment_id) qs.append('equipment_id', row.equipment_id);
  const res = await requestJson(`/agenda/siguiente?${qs}`);
  if (!res.ok) { row.hint = res.message; return; }
  row.study_date = toLocalInput(new Date(res.data.start));
  row.equipment_id = res.data.equipment_id;
  row.auto_room = false;
  await loadRooms(row);
  row.hint = `Propuesta: ${new Date(res.data.start).toLocaleString('es-MX', { dateStyle: 'medium', timeStyle: 'short' })} en ${res.data.title}.`;
}

const roomLabel = (r) => `${r.title}${r.modality ? ' · ' + r.modality : ''} (${r.slots.length} huecos ese día)`;
const total = computed(() => (form.value.rows?.length || 0) * (form.value.series ? Number(form.value.count) || 1 : 1));
const canSave = computed(() => form.value.patient && form.value.rows?.every((r) => r.studies.length && r.study_date));

async function save() {
  saving.value = true;
  errors.value = {};
  const body = {
    patient_id: form.value.patient.id, branch_id: form.value.branch_id, payer_id: form.value.payer_id,
    priority: form.value.priority, notes: form.value.notes || null,
    appointments: form.value.rows.map((r) => ({
      study_type_ids: r.studies.map((s) => s.id), study_date: r.study_date,
      equipment_id: r.auto_room ? null : r.equipment_id, auto_room: r.auto_room,
    })),
    ...(form.value.series ? { series: { every_days: Number(form.value.every_days), count: Number(form.value.count) } } : {}),
  };
  const res = await requestJson('/agenda/citas-multiples', { method: 'POST', body });
  saving.value = false;
  if (!res.ok) { errors.value = Object.keys(res.errors).length ? res.errors : { error: res.message }; return; }
  emit('saved', res.data);
  emit('update:open', false);
}
const errorList = computed(() => Object.values(errors.value));
</script>

<template>
  <Dialog :open="open" variant="modal" title="Varias citas o serie" content-class="max-w-3xl" @update:open="(v) => emit('update:open', v)">
    <div class="flex min-h-0 flex-col">
      <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
        <h2 class="flex items-center gap-2 text-base font-semibold text-foreground"><CalendarPlus class="h-[18px] w-[18px] text-primary" /> Varias citas o serie</h2>
        <p class="text-xs text-muted-foreground">Uno o varios estudios del mismo paciente en días y horarios distintos. Si una cita no cabe, no se guarda ninguna.</p>
      </div>

      <div class="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
        <!-- Paciente -->
        <div class="space-y-1.5">
          <Label for="batch-patient">Paciente*</Label>
          <div v-if="form.patient" class="flex items-center justify-between rounded-md border border-border px-3 py-2 text-sm">
            <span>{{ form.patient.label || form.patient.full_name }}</span>
            <button type="button" aria-label="Cambiar paciente" class="text-muted-foreground" @click="form.patient = null"><X class="h-4 w-4" /></button>
          </div>
          <div v-else class="relative">
            <Input id="batch-patient" v-model="form.patientQuery" placeholder="Nombre o teléfono…" autocomplete="off" />
            <ul v-if="form.patientResults.length" class="absolute z-20 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
              <li v-for="p in form.patientResults" :key="p.id"><button type="button" class="w-full px-3 py-1.5 text-left text-sm hover:bg-muted" @click="pickPatient(p)">{{ p.label }}</button></li>
            </ul>
          </div>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <div class="space-y-1.5">
            <Label>Unidad</Label>
            <Select v-model="form.branch_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></Select>
          </div>
          <div class="space-y-1.5">
            <Label>Dependencia / Convenio</Label>
            <Select v-model="form.payer_id">
              <option :value="null">Particular (sin convenio)</option>
              <option v-for="py in payers" :key="py.id" :value="py.id">{{ py.name }}</option>
            </Select>
          </div>
          <div class="space-y-1.5">
            <Label>Prioridad</Label>
            <Select v-model="form.priority"><option value="normal">Normal</option><option value="urgente">Urgente</option></Select>
          </div>
        </div>

        <!-- Citas -->
        <div v-for="(row, i) in form.rows" :key="i" class="space-y-2 rounded-md border border-border p-3">
          <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wide text-muted-foreground">Cita {{ i + 1 }}</span>
            <button v-if="form.rows.length > 1" type="button" class="text-muted-foreground hover:text-rose-600" :aria-label="`Quitar cita ${i + 1}`" @click="form.rows.splice(i, 1)"><Trash2 class="h-4 w-4" /></button>
          </div>
          <div class="relative">
            <Label :for="`batch-q-${i}`" class="sr-only">Estudios</Label>
            <Input :id="`batch-q-${i}`" v-model="row.query" placeholder="Agregar estudio…" autocomplete="off" @input="searchStudies(row)" />
            <ul v-if="row.results.length" class="absolute z-20 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
              <li v-for="st in row.results" :key="st.id"><button type="button" class="w-full px-3 py-1.5 text-left text-sm hover:bg-muted" @click="addStudy(row, st)">{{ st.name }} <span class="text-xs text-muted-foreground">{{ st.modalityCode }}</span></button></li>
            </ul>
          </div>
          <div v-if="row.studies.length" class="flex flex-wrap gap-1">
            <span v-for="st in row.studies" :key="st.id" class="inline-flex items-center gap-1 rounded-md border border-border px-1.5 py-0.5 text-xs">
              {{ st.name }} <button type="button" :aria-label="`Quitar ${st.name}`" @click="removeStudy(row, st.id)"><X class="h-3 w-3" /></button>
            </span>
          </div>
          <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
            <div class="space-y-1">
              <Label :for="`batch-d-${i}`" class="text-xs">Inicio</Label>
              <Input :id="`batch-d-${i}`" v-model="row.study_date" type="datetime-local" @change="loadRooms(row)" />
            </div>
            <div class="space-y-1">
              <Label class="text-xs">Sala</Label>
              <Select :model-value="row.auto_room ? 'auto' : row.equipment_id" @update:model-value="(v) => { row.auto_room = v === 'auto'; row.equipment_id = v === 'auto' ? null : v; }">
                <option value="auto">Automática (primera libre)</option>
                <option v-for="r in row.rooms" :key="r.equipment_id" :value="r.equipment_id">{{ roomLabel(r) }}</option>
              </Select>
            </div>
            <div class="flex items-end">
              <Button variant="secondary" size="sm" class="w-full" @click="nextSlot(row)"><Wand2 class="h-4 w-4" /> Siguiente disponible</Button>
            </div>
          </div>
          <p v-if="row.hint" class="text-xs text-muted-foreground">{{ row.hint }}</p>
          <p v-if="errors[`appointments.${i}.study_date`] || errors[`appointments.${i}.equipment_id`] || errors[`appointments.${i}.study_type_ids`]" class="text-xs text-rose-600">
            {{ errors[`appointments.${i}.study_date`] || errors[`appointments.${i}.equipment_id`] || errors[`appointments.${i}.study_type_ids`] }}
          </p>
        </div>
        <Button variant="secondary" size="sm" @click="form.rows.push(emptyRow())"><Plus class="h-4 w-4" /> Agregar otra cita</Button>

        <!-- Serie (cédula 88) -->
        <div class="rounded-md border border-border p-3">
          <label class="flex cursor-pointer items-center gap-2 text-sm font-medium">
            <input v-model="form.series" type="checkbox" class="h-4 w-4 accent-teal-600" /> <Repeat class="h-4 w-4 text-primary" /> Repetir como serie
          </label>
          <div v-if="form.series" class="mt-2 grid grid-cols-2 gap-3">
            <div class="space-y-1"><Label for="batch-every" class="text-xs">Cada cuántos días</Label><Input id="batch-every" v-model="form.every_days" type="number" min="1" max="90" /></div>
            <div class="space-y-1"><Label for="batch-count" class="text-xs">Sesiones</Label><Input id="batch-count" v-model="form.count" type="number" min="2" max="30" /></div>
          </div>
        </div>

        <div class="space-y-1.5">
          <Label for="batch-notes">Notas / indicaciones de la cita</Label>
          <Textarea id="batch-notes" v-model="form.notes" rows="2" />
        </div>

        <div v-if="errorList.length" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700" role="alert">
          <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
          <ul><li v-for="(e, k) in errorList" :key="k">{{ e }}</li></ul>
        </div>
      </div>

      <div class="flex shrink-0 items-center justify-between gap-2 border-t border-border px-5 py-3">
        <span class="text-xs text-muted-foreground">{{ total }} {{ total === 1 ? 'cita' : 'citas' }} en total</span>
        <div class="flex gap-2">
          <Button variant="secondary" @click="emit('update:open', false)">Cancelar</Button>
          <Button variant="primary" :disabled="!canSave || saving" @click="save">{{ saving ? 'Agendando…' : 'Agendar' }}</Button>
        </div>
      </div>
    </div>
  </Dialog>
</template>
