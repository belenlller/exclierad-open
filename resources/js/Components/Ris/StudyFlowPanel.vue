<script setup>
// Panel «Sala» del estudio (cédula 80, 98, 105, 108, 110, 116, 132, 134 y 140): etapa con sus tiempos,
// banderas, estado de las imágenes, acciones del técnico, protocolo con consentimiento y pasos, impresos de
// admisión, notas por etapa y agregar procedimientos. Todo por JSON (/studies/{id}/flujo); el servidor
// decide qué procede y lo explica cuando no.
import { computed, ref, watch } from 'vue';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Input } from '@/Components/ui/input';
import { requestJson } from '@/lib/http';
import { promptDialog } from '@/composables/useDialogs';
import StageIcon from '@/Components/Ris/StageIcon.vue';
import TestStateLine from '@/Components/Ris/TestStateLine.vue';
import StudyPresenceAlert from '@/Components/Matriz2/StudyPresenceAlert.vue';
import StudyAccessGrants from '@/Components/Matriz2/StudyAccessGrants.vue';
import AcquisitionPanel from '@/Components/Matriz2/AcquisitionPanel.vue';
import StudyProcedureCodes from '@/Components/Matriz2/StudyProcedureCodes.vue';
import {
  AlertTriangle, Images, ImageOff, ShieldAlert, Play, CircleCheck, Pause, CalendarX, Siren, Printer,
  FileSignature, StickyNote, ListPlus, Loader2, Flag, X,
} from 'lucide-vue-next';

const props = defineProps({
  studyId: { type: Number, required: true },
  readOnly: { type: Boolean, default: false },
});
const emit = defineEmits(['changed']);

const panel = ref(null);
const loading = ref(false);
const busy = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  const res = await requestJson(`/studies/${props.studyId}/flujo`);
  loading.value = false;
  if (res.ok) panel.value = res.data;
  else error.value = res.message;
}
watch(() => props.studyId, load, { immediate: true });

async function act(path, body = {}) {
  busy.value = true;
  error.value = '';
  const res = await requestJson(`/studies/${props.studyId}/flujo/${path}`, { method: 'POST', body });
  busy.value = false;
  if (!res.ok) {
    error.value = res.message || Object.values(res.errors)[0] || 'No se pudo completar la acción.';
    return false;
  }
  panel.value = res.data;
  emit('changed');
  return true;
}

const flow = ['citado', 'admitido', 'en_proceso', 'terminado'];
const stageIndex = computed(() => flow.indexOf(panel.value?.stage?.value));
const stageOf = (value) => panel.value?.stages?.find((s) => s.value === value);
const offFlow = computed(() => ['cancelado', 'diferido'].includes(panel.value?.stage?.value));

const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');

// Acciones con motivo.
async function discontinue() {
  const reason = await promptDialog({ title: 'Interrumpir adquisición', label: 'Motivo', required: true, multiline: true });
  if (reason) act('interrumpir', { reason });
}
async function defer() {
  const reason = await promptDialog({ title: 'Diferir cita', message: 'La cita deja libre su horario y queda en «Diferidas» de la agenda para reprogramarla.', label: 'Motivo', required: true });
  if (reason) act('diferir', { reason });
}
const togglePriority = () => act('prioridad', { priority: panel.value.priority === 'urgente' ? 'normal' : 'urgente' });

// Protocolo: pasos y consentimiento.
const checksFor = (p) => new Set(p.checked);
function toggleStep(p, i) {
  const set = checksFor(p);
  set.has(i) ? set.delete(i) : set.add(i);
  const checks = Object.fromEntries(panel.value.protocols.map((x) => [x.id, x.id === p.id ? [...set].sort() : x.checked]));
  act('pasos', { checks });
}
async function signConsent(p) {
  const witness = await promptDialog({ title: `Consentimiento firmado: ${p.consent_label}`, message: 'Confirma que el paciente o su representante firmó el consentimiento impreso.', label: 'Testigo (opcional)', confirmText: 'Registrar firma' });
  if (witness !== null) act('consentimiento', { type: p.consent_type, witness: witness || null });
}
const open = (url) => window.open(url, '_blank');

// Notas por etapa.
const note = ref({ stage: 'ejecucion', body: '' });
async function addNote() {
  if (!note.value.body.trim()) return;
  if (await act('notas', note.value)) note.value.body = '';
}

// Agregar procedimientos al estudio en curso (cédula 110).
const query = ref('');
const results = ref([]);
const toAdd = ref([]);
let timer = null;
watch(query, (val) => {
  clearTimeout(timer);
  if (!val || val.length < 2) { results.value = []; return; }
  timer = setTimeout(async () => {
    const res = await requestJson(`/agenda/study-types?q=${encodeURIComponent(val)}`);
    results.value = res.ok ? res.data : [];
  }, 250);
});
function pick(st) {
  if (!toAdd.value.some((x) => x.id === st.id)) toAdd.value.push(st);
  query.value = '';
  results.value = [];
}
async function addServices() {
  if (await act('servicios', { study_type_ids: toAdd.value.map((x) => x.id) })) toAdd.value = [];
}

const imageIcon = computed(() => ({ none: ImageOff, received: Images, mismatch: ShieldAlert }[panel.value?.images?.state] || ImageOff));
</script>

<template>
  <div class="space-y-4">
    <div v-if="loading && !panel" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Cargando…</div>
    <div v-if="error" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700" role="alert">
      <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" /> <span>{{ error }}</span>
    </div>

    <template v-if="panel">
      <!-- Matriz 2, renglón 12: aviso si otra persona tiene abierto este estudio (no bloquea). -->
      <StudyPresenceAlert :study-id="studyId" context="sala" />
      <!-- Matriz 2, renglones 47 y 48: adquisición, mediciones y materiales. -->
      <AcquisitionPanel :study-id="studyId" :read-only="readOnly" />
      <!-- Matriz 2, renglón 59: códigos de procedimientos CIE-9-MC y CIE-10. -->
      <StudyProcedureCodes :study-id="studyId" :read-only="readOnly" />
      <!-- Matriz 2, renglón 15: accesos temporales (solo quien concede lo ve). -->
      <StudyAccessGrants v-if="!readOnly" :study-id="studyId" />
      <!-- Estado de la prueba y pasos de quien mira (matriz 2, renglones 40 y 44) -->
      <section v-if="panel.test_state">
        <div class="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Estado de la prueba</div>
        <TestStateLine :states="panel.test_states" :current="panel.test_state" :mine="panel.my_steps || []" />
      </section>

      <!-- Etapa del estudio (cédula 80) -->
      <section>
        <div class="mb-2 text-xs font-medium uppercase tracking-wide text-muted-foreground">Etapa del estudio</div>
        <div v-if="offFlow" class="flex items-center gap-2">
          <Badge :tone="panel.stage.tone" class="gap-1"><StageIcon :name="panel.stage.icon" class="h-3.5 w-3.5" /> {{ panel.stage.label }}</Badge>
        </div>
        <ol v-else class="flex items-center gap-1" aria-label="Etapas">
          <li v-for="(value, i) in flow" :key="value" class="flex flex-1 items-center gap-1">
            <span
              :class="['flex flex-1 items-center justify-center gap-1 rounded-md border px-1.5 py-1 text-[11px] font-medium',
                i < stageIndex ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                : i === stageIndex ? 'border-primary bg-teal-50 text-teal-700'
                : 'border-border text-muted-foreground']"
              :aria-current="i === stageIndex ? 'step' : undefined"
            >
              <StageIcon :name="stageOf(value)?.icon" class="h-3 w-3" /> {{ stageOf(value)?.label }}
            </span>
          </li>
        </ol>
        <ul class="mt-2 space-y-0.5 text-xs text-muted-foreground">
          <li v-for="t in panel.timeline" :key="t.key">
            <span class="font-medium text-foreground">{{ t.label }}:</span> <span class="font-mono tabular-nums">{{ fmt(t.at) }}</span>
            <span v-if="t.note"> · {{ t.note }}</span>
          </li>
        </ul>
      </section>

      <!-- Banderas e imágenes (cédula 132, 134 y 140) -->
      <section class="space-y-2">
        <div v-if="panel.flags.length" class="flex flex-wrap gap-1">
          <Badge v-for="f in panel.flags" :key="f.code" :tone="f.tone" class="gap-1"><Flag class="h-3 w-3" /> {{ f.label }}</Badge>
        </div>
        <div
          :class="['flex items-start gap-2 rounded-md border px-3 py-2 text-xs',
            panel.images.state === 'mismatch' ? 'border-rose-300 bg-rose-50 text-rose-700'
            : panel.images.state === 'received' ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
            : 'border-border bg-muted/40 text-muted-foreground']"
          :role="panel.images.state === 'mismatch' ? 'alert' : undefined"
        >
          <component :is="imageIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
          <div>
            <div class="font-medium">{{ panel.images.label }}<span v-if="panel.images.count"> · {{ panel.images.count }}</span></div>
            <div v-if="panel.images.state === 'mismatch'">Nombre en las imágenes: {{ panel.images.dicom_names.join(', ') }}. Revisa antes de interpretar o entregar.</div>
          </div>
        </div>
      </section>

      <!-- Acciones de la sala -->
      <section v-if="!readOnly" class="flex flex-wrap gap-2">
        <Button v-if="panel.can.start" variant="primary" size="sm" :disabled="busy" @click="act('iniciar')"><Play class="h-4 w-4" /> Iniciar en sala</Button>
        <Button v-if="panel.can.complete" variant="primary" size="sm" :disabled="busy" @click="act('terminar')"><CircleCheck class="h-4 w-4" /> Terminar adquisición</Button>
        <Button v-if="panel.can.discontinue" variant="secondary" size="sm" :disabled="busy" @click="discontinue"><Pause class="h-4 w-4" /> Interrumpir</Button>
        <Button v-if="panel.can.defer" variant="secondary" size="sm" :disabled="busy" @click="defer"><CalendarX class="h-4 w-4" /> Diferir</Button>
        <Button variant="secondary" size="sm" :disabled="busy" :aria-pressed="panel.priority === 'urgente'" @click="togglePriority">
          <Siren class="h-4 w-4" /> {{ panel.priority === 'urgente' ? 'Quitar urgente' : 'Marcar urgente' }}
        </Button>
        <Button v-if="panel.stage.value !== 'cancelado'" variant="secondary" size="sm" @click="open(`/studies/${studyId}/etiqueta-admision.pdf`)"><Printer class="h-4 w-4" /> Etiqueta</Button>
      </section>
      <p v-if="!readOnly && panel.missing_consents.length && panel.can.start" class="text-[11px] text-amber-700">
        Antes de iniciar: consentimiento firmado de {{ panel.missing_consents.join(', ') }}.
      </p>

      <!-- Protocolo del estudio (cédula 98 y 108) -->
      <section v-for="p in panel.protocols" :key="p.id" class="rounded-md border border-border p-3 text-sm">
        <div class="flex items-center justify-between gap-2">
          <div class="font-medium text-foreground">Protocolo: {{ p.name }}</div>
          <Badge v-if="p.requires_contrast" tone="amber">Con contraste</Badge>
        </div>
        <p v-if="p.preparation" class="mt-1 text-xs text-muted-foreground"><span class="font-medium text-foreground">Preparación:</span> {{ p.preparation }}</p>
        <p v-if="p.technique" class="mt-1 text-xs text-muted-foreground"><span class="font-medium text-foreground">Técnica:</span> {{ p.technique }}</p>
        <div v-if="p.consent_type" class="mt-2 flex flex-wrap items-center gap-2 text-xs">
          <Badge :tone="p.consent_signed ? 'emerald' : 'amber'">{{ p.consent_label }}: {{ p.consent_signed ? 'firmado' : 'pendiente' }}</Badge>
          <Button variant="ghost" size="sm" @click="open(`/studies/${studyId}/consentimiento/${p.consent_type}.pdf`)"><Printer class="h-3.5 w-3.5" /> Imprimir</Button>
          <Button v-if="!readOnly && !p.consent_signed" variant="ghost" size="sm" :disabled="busy" @click="signConsent(p)"><FileSignature class="h-3.5 w-3.5" /> Registrar firma</Button>
        </div>
        <ul v-if="p.steps.length" class="mt-2 space-y-1">
          <li v-for="(step, i) in p.steps" :key="i">
            <label class="flex cursor-pointer items-start gap-2 text-xs">
              <input type="checkbox" class="mt-0.5 h-3.5 w-3.5 accent-teal-600" :checked="p.checked.includes(i)" :disabled="readOnly || busy" @change="toggleStep(p, i)" />
              <span :class="p.checked.includes(i) ? 'text-muted-foreground line-through' : 'text-foreground'">{{ step }}</span>
            </label>
          </li>
        </ul>
      </section>

      <!-- Notas de cita, admisión, ejecución y observaciones (cédula 101, 102, 104, 105 y 116) -->
      <section>
        <div class="mb-2 flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><StickyNote class="h-3.5 w-3.5" /> Notas</div>
        <ul class="space-y-2">
          <li v-if="panel.legacy_note && !panel.notes.length" class="rounded-md border border-border bg-muted/40 px-3 py-2 text-xs">
            <div class="text-muted-foreground">Nota del registro</div>
            <div class="whitespace-pre-line text-foreground">{{ panel.legacy_note }}</div>
          </li>
          <li v-for="n in panel.notes" :key="n.id" class="rounded-md border border-border px-3 py-2 text-xs">
            <div class="flex items-center justify-between gap-2 text-muted-foreground">
              <Badge tone="neutral">{{ n.stage_label }}</Badge>
              <span class="font-mono tabular-nums">{{ n.author || 'Sistema' }} · {{ fmt(n.at) }}</span>
            </div>
            <div class="mt-1 whitespace-pre-line text-foreground">{{ n.body }}</div>
          </li>
          <li v-if="!panel.notes.length && !panel.legacy_note" class="text-xs text-muted-foreground">Sin notas.</li>
        </ul>
        <form v-if="!readOnly" class="mt-2 space-y-2" @submit.prevent="addNote">
          <div class="flex gap-2">
            <Label for="flow-note-stage" class="sr-only">Etapa de la nota</Label>
            <Select id="flow-note-stage" v-model="note.stage" class="w-48">
              <option v-for="s in panel.note_stages" :key="s.value" :value="s.value">{{ s.label }}</option>
            </Select>
            <Button type="submit" variant="secondary" size="sm" :disabled="busy || !note.body.trim()">Agregar nota</Button>
          </div>
          <Label for="flow-note-body" class="sr-only">Nota</Label>
          <Textarea id="flow-note-body" v-model="note.body" rows="2" placeholder="Reacción al contraste, incidencias, repeticiones…" />
        </form>
      </section>

      <!-- Agregar procedimientos (cédula 110) -->
      <section v-if="!readOnly && panel.can.add_services" class="rounded-md border border-border p-3">
        <div class="mb-2 flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><ListPlus class="h-3.5 w-3.5" /> Agregar procedimientos a este estudio</div>
        <div class="relative">
          <Label for="flow-add-service" class="sr-only">Buscar procedimiento</Label>
          <Input id="flow-add-service" v-model="query" placeholder="Buscar procedimiento…" autocomplete="off" />
          <ul v-if="results.length" class="absolute z-10 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
            <li v-for="r in results" :key="r.id">
              <button type="button" class="w-full px-3 py-1.5 text-left text-sm hover:bg-muted" @click="pick(r)">{{ r.name }} <span class="text-xs text-muted-foreground">{{ r.modalityCode }}</span></button>
            </li>
          </ul>
        </div>
        <div v-if="toAdd.length" class="mt-2 flex flex-wrap items-center gap-1">
          <span v-for="t in toAdd" :key="t.id" class="inline-flex items-center gap-1 rounded-md border border-border px-1.5 py-0.5 text-xs">
            {{ t.name }}
            <button type="button" :aria-label="`Quitar ${t.name}`" @click="toAdd = toAdd.filter((x) => x.id !== t.id)"><X class="h-3 w-3" /></button>
          </span>
          <Button variant="primary" size="sm" :disabled="busy" @click="addServices">Agregar</Button>
        </div>
        <p class="mt-1 text-[11px] text-muted-foreground">Solo agrega; quitar o cambiar lo registrado sigue siendo del Administrador.</p>
      </section>
    </template>
  </div>
</template>
