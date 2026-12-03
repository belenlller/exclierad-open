<script setup>
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import {
  History, Users, ClipboardList, MessageSquare, Send, BookOpen, ChevronDown, Link as LinkIcon, Download, Save,
} from 'lucide-vue-next';
import TemplateTree from '@/Components/Informes/TemplateTree.vue';
import FormRenderer from '@/Components/Informes/FormRenderer.vue';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { requestJson } from '@/lib/http';

// Panel de trabajo de la ventana de interpretación. Todo se consulta aquí, sin salir del examen:
// plantillas y frases en árbol (117, 124, 125), reportes previos del paciente (123), doble lectura
// (127), cuestionarios y plantillas estructuradas con su SR (103, 106, 120), notas de colaboración
// (68) y envío del informe al PACS (52).
const props = defineProps({
  study: { type: Object, required: true },
  studyTypeId: { type: [Number, String, null], default: null },
  interpretation: { type: Object, default: null },
  canWrite: Boolean,
  canApprove: Boolean,
  newNotes: { type: Number, default: 0 },
});
const emit = defineEmits(['apply-template', 'insert-phrase', 'insert-text', 'notes-seen']);
const page = usePage();
const open = ref(props.canWrite ? 'plantillas' : 'previos');
const toggle = (k) => { open.value = open.value === k ? null : k; if (k === 'notas') { loadNotes(); emit('notes-seen'); } };
const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');

// ── Plantillas y frases ──
const templates = ref([]);
async function loadTemplates() {
  if (!props.canWrite) return;
  const res = await requestJson(`/report-templates?study_type_id=${props.studyTypeId ?? ''}`);
  templates.value = res.ok ? res.data.templates : [];
}
function pickTemplate(t) {
  if (t.kind === 'frase') emit('insert-phrase', t);
  else emit('apply-template', t);
}

// ── Reportes previos ──
const priors = ref([]);
const priorOpen = ref(null);
async function loadPriors() {
  const res = await requestJson(`/studies/${props.study.id}/prior-reports`);
  priors.value = res.ok ? res.data.reports : [];
}

// ── Doble lectura ──
const reading = ref(null);
const readingForm = ref({ category: '', note: '', validates_reading_id: null });
const readingError = ref('');
const BIRADS = ['0', '1', '2', '3', '4', '4A', '4B', '4C', '5', '6'];
async function loadReading() {
  if (!props.studyTypeId) { reading.value = null; return; }
  const res = await requestJson(`/studies/${props.study.id}/readings/${props.studyTypeId}`);
  reading.value = res.ok ? res.data : null;
}
const myId = computed(() => page.props.auth?.user?.id);
const myReading = computed(() => reading.value?.readings?.find((r) => r.user?.id === myId.value));
const pair = computed(() => (reading.value?.readings || []).filter((r) => r.round < 3));
const needsThird = computed(() => ['discrepancia', 'discrepancia_severa'].includes(reading.value?.state) && !myReading.value);
// Quién lee y quién dirime (SigningProfile): médico con perfil de firma; el tercero, radiólogo maestro.
const myRole = computed(() => Number(page.props.auth?.user?.role));
const isPhysicianSigner = computed(() => props.canApprove && [3, 6, 10].includes(myRole.value));
const isMaestro = computed(() => myRole.value === 10);
async function saveReading() {
  const res = await requestJson(`/studies/${props.study.id}/readings/${props.studyTypeId}`, { method: 'POST', body: readingForm.value });
  readingError.value = res.ok ? '' : (res.errors.category || res.message);
  if (res.ok) { reading.value = res.data; readingForm.value = { category: '', note: '', validates_reading_id: null }; }
}
const readingTone = (s) => ({ concordante: 'emerald', dirimida: 'emerald', pendiente: 'amber', discrepancia: 'amber', discrepancia_severa: 'rose' }[s] || 'neutral');

// ── Formularios ──
const forms = ref([]);
const responses = ref([]);
const activeForm = ref(null);
const formData = ref({});
const formErrors = ref({});
const inviteUrl = ref('');
async function loadForms() {
  const res = await requestJson(`/studies/${props.study.id}/forms`);
  forms.value = res.ok ? res.data.forms : [];
  responses.value = res.ok ? res.data.responses : [];
}
// Matriz 2, renglón 68: los campos libres del RIS los llena cualquiera del personal que edita.
const usableForms = computed(() => forms.value.filter((f) => f.purpose === 'cuestionario' || props.canWrite
  || (f.purpose === 'campos' && page.props.auth?.can?.editar)));
function startForm(f) {
  activeForm.value = f;
  const last = responses.value.find((r) => r.form_definition_id === f.id);
  formData.value = last ? { ...last.data } : {};
  formErrors.value = {}; inviteUrl.value = '';
}
async function saveForm() {
  const f = activeForm.value;
  const res = await requestJson(`/studies/${props.study.id}/forms/${f.id}`, {
    method: 'POST', body: { data: formData.value, study_type_id: f.study_type_id || props.studyTypeId || null },
  });
  formErrors.value = res.errors || {};
  if (res.ok) { activeForm.value = null; await loadForms(); }
}
async function invite(f) {
  const res = await requestJson(`/studies/${props.study.id}/forms/${f.id}/invite`, { method: 'POST' });
  inviteUrl.value = res.ok ? res.data.url : '';
}

// ── Notas de colaboración ──
const notes = ref([]);
const noteBody = ref('');
// Matriz 2, renglón 22: nota interna, solo para médicos radiólogos (el servidor decide quién la ve).
const noteInternal = ref(false);
const canInternal = ref(false);
async function loadNotes() {
  const res = await requestJson(`/studies/${props.study.id}/collab-notes`);
  notes.value = res.ok ? res.data.notes : [];
  canInternal.value = !!res.data?.can_internal;
}
async function addNote() {
  if (!noteBody.value.trim()) return;
  const res = await requestJson(`/studies/${props.study.id}/collab-notes`, { method: 'POST', body: { body: noteBody.value, internal: noteInternal.value } });
  if (res.ok) { notes.value = res.data.notes; noteBody.value = ''; noteInternal.value = false; }
}
watch(() => props.newNotes, (n) => { if (n && open.value === 'notas') { loadNotes(); emit('notes-seen'); } });

// ── PACS ──
const pacs = ref({ enabled: false, sends: [] });
const pacsMsg = ref('');
async function loadPacs() {
  if (!props.interpretation?.id) { pacs.value = { enabled: false, sends: [] }; return; }
  const res = await requestJson(`/interpretations/${props.interpretation.id}/pacs-sends`);
  pacs.value = res.ok ? res.data : { enabled: false, sends: [] };
}
async function sendPacs() {
  pacsMsg.value = 'Enviando…';
  const res = await requestJson(`/interpretations/${props.interpretation.id}/pacs-sends`, { method: 'POST' });
  pacsMsg.value = res.ok ? '' : res.message;
  await loadPacs();
}

function reloadAll() {
  loadTemplates(); loadPriors(); loadReading(); loadForms(); loadPacs();
  if (open.value === 'notas') loadNotes();
}
watch(() => [props.study?.id, props.studyTypeId], reloadAll, { immediate: true });
watch(() => [props.interpretation?.id, props.interpretation?.status], () => { loadPacs(); loadReading(); });
defineExpose({ reloadAll });

const sections = computed(() => [
  props.canWrite && { key: 'plantillas', label: 'Plantillas y frases', icon: BookOpen, count: templates.value.length },
  { key: 'previos', label: 'Reportes previos', icon: History, count: priors.value.length },
  reading.value?.required && { key: 'lectura', label: 'Doble lectura', icon: Users, badge: reading.value?.label, tone: readingTone(reading.value?.state) },
  usableForms.value.length && { key: 'formularios', label: 'Cuestionarios y formularios', icon: ClipboardList, count: responses.value.length },
  { key: 'notas', label: 'Notas del equipo', icon: MessageSquare, badge: props.newNotes ? `${props.newNotes} nueva${props.newNotes > 1 ? 's' : ''}` : '', tone: 'sky' },
  Number(props.interpretation?.status) === 11 && { key: 'pacs', label: 'Envío al PACS', icon: Send },
].filter(Boolean));
</script>

<template>
  <div class="divide-y divide-border rounded-lg border border-border">
    <section v-for="s in sections" :key="s.key">
      <button type="button" class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-muted/50" :aria-expanded="open === s.key" @click="toggle(s.key)">
        <component :is="s.icon" class="h-4 w-4 text-muted-foreground" />
        <span class="font-medium text-foreground">{{ s.label }}</span>
        <span v-if="s.count" class="font-mono text-xs tabular-nums text-muted-foreground">{{ s.count }}</span>
        <Badge v-if="s.badge" :tone="s.tone" class="ml-1">{{ s.badge }}</Badge>
        <ChevronDown :class="['ml-auto h-4 w-4 text-muted-foreground transition-transform duration-150', open === s.key ? 'rotate-180' : '']" />
      </button>

      <div v-if="open === s.key" class="px-3 pb-3">
        <!-- Plantillas y frases -->
        <template v-if="s.key === 'plantillas'">
          <p class="mb-2 text-xs text-muted-foreground">Clic en una plantilla para cargarla con sus códigos; clic en una frase para insertarla en los hallazgos.
            <a href="/informes/plantillas" class="underline">Administrar</a></p>
          <div class="max-h-72 overflow-y-auto"><TemplateTree :templates="templates" @select="pickTemplate" /></div>
        </template>

        <!-- Reportes previos -->
        <template v-else-if="s.key === 'previos'">
          <p v-if="!priors.length" class="text-xs text-muted-foreground">El paciente no tiene otros reportes que puedas ver.</p>
          <ul class="max-h-96 space-y-2 overflow-y-auto">
            <li v-for="p in priors" :key="p.id" class="rounded-md border border-border">
              <button type="button" class="flex w-full items-center gap-2 px-2 py-1.5 text-left text-sm hover:bg-muted/50" @click="priorOpen = priorOpen === p.id ? null : p.id">
                <span class="font-mono text-xs tabular-nums">{{ p.study_date }}</span>
                <span class="truncate">{{ p.service }}</span>
                <span v-if="p.modality" class="text-xs text-muted-foreground">{{ p.modality }}</span>
                <Badge :tone="p.approved ? 'emerald' : 'amber'" class="ml-auto">{{ p.approved ? 'Firmado' : 'Borrador' }}</Badge>
              </button>
              <div v-if="priorOpen === p.id" class="space-y-1 border-t border-border px-2 py-2 text-sm">
                <p class="text-xs text-muted-foreground">{{ p.author }} · versión {{ p.version }}</p>
                <p v-if="p.tecnica" class="whitespace-pre-wrap text-xs text-muted-foreground">{{ p.tecnica }}</p>
                <p class="whitespace-pre-wrap">{{ p.text }}</p>
                <p v-if="p.impresion" class="whitespace-pre-wrap"><span class="font-medium">Impresión:</span> {{ p.impresion }}</p>
                <Button v-if="canWrite" size="sm" variant="ghost" @click="emit('insert-text', `Comparación con estudio previo del ${p.study_date} (${p.service}): ${p.impresion || ''}`)">Citar en el reporte</Button>
              </div>
            </li>
          </ul>
        </template>

        <!-- Doble lectura -->
        <template v-else-if="s.key === 'lectura' && reading">
          <ul class="mb-2 space-y-1 text-sm">
            <li v-for="r in reading.readings" :key="r.id" class="flex flex-wrap items-center gap-2">
              <span class="text-xs text-muted-foreground">{{ r.round === 3 ? 'Tercer lector' : `Lectura ${r.round}` }}</span>
              <span class="font-medium">{{ r.user?.name }}</span>
              <Badge tone="sky">BI-RADS {{ r.category }}</Badge>
              <span v-if="r.round === 3" class="text-xs text-muted-foreground">valida la lectura de {{ reading.readings.find((x) => x.id === r.validates_reading_id)?.user?.name }}</span>
              <span v-if="r.note" class="w-full text-xs text-muted-foreground">{{ r.note }}</span>
            </li>
            <li v-if="!reading.readings.length" class="text-xs text-muted-foreground">Sin lecturas todavía. El reporte se firma con dos lecturas concordantes.</li>
          </ul>
          <p v-if="reading.final_category" class="mb-2 text-sm">Categoría final: <strong>BI-RADS {{ reading.final_category }}</strong></p>
          <p v-if="needsThird && isPhysicianSigner && !isMaestro" class="text-xs text-muted-foreground">Las lecturas no concuerdan: dirime un radiólogo maestro.</p>
          <div v-if="isPhysicianSigner && (!needsThird || isMaestro) && Number(interpretation?.status) !== 11" class="space-y-2 rounded-md bg-muted/30 p-2">
            <template v-if="needsThird">
              <p class="text-xs text-foreground">Las lecturas no concuerdan. Como tercer médico, elige cuál validas:</p>
              <label v-for="r in pair" :key="r.id" class="flex items-center gap-2 text-sm">
                <input v-model="readingForm.validates_reading_id" type="radio" :value="r.id" /> {{ r.user?.name }} · BI-RADS {{ r.category }}
              </label>
            </template>
            <div v-else-if="!myReading || myReading.round < 3" class="flex items-center gap-2">
              <label class="text-xs text-muted-foreground" for="birads-cat">{{ myReading ? 'Cambiar mi lectura' : 'Mi lectura' }}</label>
              <select id="birads-cat" v-model="readingForm.category" class="h-8 rounded-md border border-input bg-card px-2 text-sm">
                <option value="">BI-RADS</option><option v-for="c in BIRADS" :key="c" :value="c">{{ c }}</option>
              </select>
            </div>
            <textarea v-model="readingForm.note" rows="2" maxlength="2000" placeholder="Nota (opcional)" class="w-full rounded-md border border-input bg-card px-2 py-1 text-sm" />
            <Button size="sm" :disabled="needsThird ? !readingForm.validates_reading_id : !readingForm.category" @click="saveReading">Firmar lectura</Button>
            <p v-if="readingError" class="text-xs text-rose-600">{{ readingError }}</p>
          </div>
        </template>

        <!-- Cuestionarios y formularios -->
        <template v-else-if="s.key === 'formularios'">
          <div v-if="!activeForm" class="space-y-2">
            <div v-for="f in usableForms" :key="f.id" class="flex flex-wrap items-center gap-2 text-sm">
              <Badge :tone="f.purpose === 'cuestionario' ? 'sky' : 'teal'">{{ ({ cuestionario: 'Cuestionario', estructurada: 'Estructurada', campos: 'Campos libres' })[f.purpose] || f.purpose }}</Badge>
              <span>{{ f.name }}</span>
              <span class="ml-auto flex gap-1">
                <Button size="sm" variant="secondary" @click="startForm(f)">{{ responses.some((r) => r.form_definition_id === f.id) ? 'Actualizar' : 'Llenar' }}</Button>
                <Button v-if="f.purpose === 'cuestionario'" size="sm" variant="ghost" @click="invite(f)"><LinkIcon class="h-3.5 w-3.5" /> Enlace al paciente</Button>
              </span>
            </div>
            <p v-if="inviteUrl" class="break-all rounded-md border border-sky-200 bg-sky-50 px-2 py-1 text-xs text-sky-800">
              Enlace de un solo uso, vence en 72 horas: <span class="font-mono">{{ inviteUrl }}</span>
            </p>
            <div v-if="responses.length" class="space-y-2 border-t border-border pt-2">
              <p class="text-xs font-medium text-muted-foreground">Respuestas</p>
              <div v-for="r in responses" :key="r.id" class="rounded-md border border-border p-2 text-sm">
                <div class="mb-1 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                  <span class="font-medium text-foreground">{{ r.name }}</span>
                  <span>{{ r.answered_by === 'paciente' ? 'Contestó el paciente' : r.user }} · {{ fmt(r.created_at) }}</span>
                  <span class="ml-auto flex gap-1">
                    <Button v-if="canWrite" size="sm" variant="ghost" @click="emit('insert-text', r.text)">Pasar al reporte</Button>
                    <a v-if="r.purpose === 'estructurada'" :href="`/form-responses/${r.id}/sr`" class="inline-flex h-8 items-center gap-1 rounded-md px-2 hover:bg-muted"><Download class="h-3.5 w-3.5" /> SR DICOM</a>
                  </span>
                </div>
                <FormRenderer :fields="r.fields" :model-value="r.data" readonly />
              </div>
            </div>
          </div>
          <div v-else class="space-y-3">
            <p class="text-sm font-medium">{{ activeForm.name }}</p>
            <FormRenderer v-model="formData" :fields="activeForm.fields" :errors="formErrors" />
            <div class="flex gap-2">
              <Button size="sm" @click="saveForm"><Save class="h-3.5 w-3.5" /> Guardar respuestas</Button>
              <Button size="sm" variant="ghost" @click="activeForm = null">Cancelar</Button>
            </div>
          </div>
        </template>

        <!-- Notas del equipo -->
        <template v-else-if="s.key === 'notas'">
          <ul class="mb-2 max-h-64 space-y-1.5 overflow-y-auto text-sm">
            <li v-for="n in notes" :key="n.id"><span class="font-medium">{{ n.user }}</span> <span class="text-xs text-muted-foreground">{{ fmt(n.created_at) }}</span>
              <span v-if="n.internal" class="ml-1 rounded-md bg-amber-50 px-1.5 text-[10px] font-medium text-amber-700">Interna · solo radiólogos</span><p class="whitespace-pre-wrap">{{ n.body }}</p></li>
            <li v-if="!notes.length" class="text-xs text-muted-foreground">Sin notas. Lo que escribas aquí lo ven al momento los demás usuarios que abren este estudio.</li>
          </ul>
          <div class="flex gap-2">
            <input v-model="noteBody" maxlength="2000" placeholder="Escribe una nota para el equipo" aria-label="Nota para el equipo"
                   class="h-8 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" @keydown.enter.prevent="addNote" />
            <label v-if="canInternal" class="inline-flex shrink-0 items-center gap-1 text-xs" title="Solo la ven los médicos radiólogos"><input v-model="noteInternal" type="checkbox" /> Interna</label>
            <Button size="sm" :disabled="!noteBody.trim()" @click="addNote">Enviar</Button>
          </div>
        </template>

        <!-- Envío al PACS -->
        <template v-else-if="s.key === 'pacs'">
          <p v-if="!pacs.enabled" class="text-xs text-muted-foreground">El envío al PACS no está encendido en esta instalación.</p>
          <ul class="mb-2 space-y-1 text-xs">
            <li v-for="x in pacs.sends" :key="x.id" class="flex flex-wrap gap-2">
              <Badge :tone="x.status === 'enviado' ? 'emerald' : 'rose'">{{ x.kind }} {{ x.status }}</Badge>
              <span class="text-muted-foreground">{{ fmt(x.created_at) }}</span>
              <span v-if="x.detail" class="w-full text-rose-700">{{ x.detail }}</span>
            </li>
          </ul>
          <Button v-if="pacs.enabled && canApprove" size="sm" variant="secondary" @click="sendPacs"><Send class="h-3.5 w-3.5" /> Enviar al PACS</Button>
          <span class="ml-2 text-xs text-muted-foreground">{{ pacsMsg }}</span>
        </template>
      </div>
    </section>
  </div>
</template>
