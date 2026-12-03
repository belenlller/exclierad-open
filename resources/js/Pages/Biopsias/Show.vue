<script setup>
// Biopsias — expediente del caso. Los pasos del flujo en una sola pantalla:
// preprocedimiento + consentimiento → pausa de seguridad (bloqueante) → nota NOM-004 e insumos →
// muestras rotuladas y envío a patología → resultado → correlación radio-patológica → seguimiento.
// La etapa, los permisos y las reglas viven en el servidor (BiopsyController); aquí solo se captura.
import { ref, reactive, computed, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  ChevronLeft, Microscope, ClipboardCheck, FileSignature, ShieldCheck, FileText, TestTubes, Send,
  FlaskConical, GitCompareArrows, BellRing, CheckCircle2, Circle, Lock, Printer, AlertTriangle,
  History, Plus, Trash2, Save, Upload,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
import { Tabs, TabsList, TabsTrigger, TabsContent } from '@/Components/ui/tabs';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/ui/table';

const props = defineProps({
  study: { type: Object, required: true },
  patient: { type: Object, required: true },
  stage: { type: Object, required: true },
  procedure: { type: Object, default: null },
  consents: { type: Array, default: () => [] },
  pause: { type: Object, required: true },
  note: { type: Object, default: null },
  noteHistory: { type: Array, default: () => [] },
  specimens: { type: Array, default: () => [] },
  shipments: { type: Array, default: () => [] },
  results: { type: Array, default: () => [] },
  correlations: { type: Array, default: () => [] },
  materials: { type: Object, required: true },
  catalogs: { type: Object, required: true },
  permissions: { type: Object, required: true },
});

const page = usePage();
const base = `/biopsias/${props.study.id}`;
// Errores del servidor: la app los comparte como arreglos de mensajes por campo.
const err = (k) => {
  const v = page.props.errors?.[k];
  return Array.isArray(v) ? v[0] : v;
};
const flashSuccess = computed(() => page.props.flash?.success);
const busy = ref(false);
const send = (method, url, data = {}, extra = {}) => {
  busy.value = true;
  router[method](url, data, {
    preserveScroll: true,
    preserveState: true,
    ...extra,
    onFinish: () => { busy.value = false; extra.onFinish?.(); },
  });
};
const openPdf = (url) => window.open(url, '_blank', 'noopener');

const fmtDate = (d) => (d ? new Date(d).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : '—');
const fmtDateTime = (d) => (d ? new Date(d).toLocaleString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');
const todayIso = new Date().toISOString().slice(0, 10);
const label = (map, key) => (key ? map?.[key] ?? key : '—');

// ── Estado derivado ──────────────────────────────────────────────────────────
const P = computed(() => props.procedure);
const signedConsent = computed(() => props.consents.find((c) => c.signed_at));
const pendingConsent = computed(() => props.consents.find((c) => !c.signed_at));
const currentResult = computed(() => props.results.find((r) => r.is_current));
const currentCorr = computed(() => props.correlations.find((c) => c.is_current));
// Las muestras anuladas no se envían ni cuentan para el paso (nunca se borran: se ven tachadas).
const activeSpecimens = computed(() => props.specimens.filter((s) => !s.voided_at));
const unshipped = computed(() => activeSpecimens.value.filter((s) => !s.shipment));

const steps = computed(() => [
  { value: 'pre', title: 'Preprocedimiento', icon: ClipboardCheck, done: !!P.value?.preprocedure_at && !!signedConsent.value },
  { value: 'pausa', title: 'Pausa de seguridad', icon: ShieldCheck, done: props.pause.complete },
  { value: 'nota', title: 'Nota e insumos', icon: FileText, done: !!props.note?.finalized_at },
  { value: 'muestras', title: 'Muestras y envío', icon: TestTubes, done: activeSpecimens.value.length > 0 && unshipped.value.length === 0 },
  { value: 'resultado', title: 'Resultado', icon: FlaskConical, done: !!currentResult.value },
  { value: 'correlacion', title: 'Correlación', icon: GitCompareArrows, done: !!currentCorr.value?.on_current_result },
  { value: 'seguimiento', title: 'Seguimiento', icon: BellRing, done: props.stage.value === 'cerrada' },
]);

const tabForStage = {
  agendada: 'pre', preprocedimiento: props.consents.some((c) => c.signed_at) ? 'pausa' : 'pre', toma: 'muestras',
  por_enviar: 'muestras', en_patologia: 'resultado', por_correlacionar: 'correlacion', seguimiento: 'seguimiento',
  cerrada: 'seguimiento', cancelada: 'pre',
};
const tab = ref(tabForStage[props.stage.value] ?? 'pre');

// ── 2. Preprocedimiento ──────────────────────────────────────────────────────
const pre = reactive({
  indication: P.value?.indication ?? '',
  target_organ: P.value?.target_organ ?? '',
  target_site: P.value?.target_site ?? '',
  laterality: P.value?.laterality ?? '',
  prior_classification_system: P.value?.prior_classification_system ?? '',
  prior_classification: P.value?.prior_classification ?? '',
  anticoagulant_status: P.value?.anticoagulant_status ?? 'ninguno',
  anticoagulant_detail: P.value?.anticoagulant_detail ?? '',
  allergies: P.value?.allergies ?? props.patient.allergies.join(', '),
});
watch(() => pre.prior_classification_system, (sys, old) => { if (old !== undefined && sys !== old) pre.prior_classification = ''; });
const preLocked = computed(() => !props.permissions.realizar || props.pause.complete);
const savePre = () => send('put', `${base}/preprocedimiento`, {
  ...pre,
  prior_classification_system: pre.prior_classification_system || null,
  prior_classification: pre.prior_classification || null,
});

const witness = ref('');
const generateConsent = () => send('post', `${base}/consentimiento`);
const signConsent = (c) => send('post', `${base}/consentimiento/${c.id}/firmar`, { witness: witness.value || null });

// ── 3. Pausa de seguridad ────────────────────────────────────────────────────
const pauseItems = reactive(Object.fromEntries(props.pause.items.map((i) => [i.key, i.done])));
const pauseLocked = computed(() => !props.permissions.realizar || props.pause.complete || !P.value?.preprocedure_at);
const savePause = () => send('put', `${base}/pausa`, { items: { ...pauseItems } });

// ── 4. Nota del procedimiento (esquema del servidor) e insumos ──────────────
const noteSchema = props.catalogs.note_schema.filter((f) => !f.server);
const serverFields = props.catalogs.note_schema.filter((f) => f.server);
const noteForm = reactive(Object.fromEntries(noteSchema.map((f) => [f.key, props.note?.structured?.[f.key]
  ?? (f.key === 'guia' ? props.study.suggested_guidance ?? '' : f.key === 'complicaciones' ? 'Ninguna' : '')])));
const correcting = ref(false);
const noteEditable = computed(() => props.permissions.realizar && props.pause.complete
  && (!props.note || !props.note.finalized_at || correcting.value));
const saveNote = (finalize) => send('put', `${base}/nota`, { structured: { ...noteForm }, finalize }, {
  onSuccess: () => { correcting.value = false; },
});

const items = ref(props.materials.consumed.map((m) => ({ material_id: m.material_id, quantity: m.quantity })));
const loadBom = () => { items.value = props.materials.bom.map((m) => ({ material_id: m.material_id, quantity: m.quantity })); };
const addItem = () => items.value.push({ material_id: null, quantity: 1 });
const saveMaterials = () => send('put', `${base}/insumos`, {
  items: items.value.filter((i) => i.material_id && Number(i.quantity) > 0).map((i) => ({ material_id: i.material_id, quantity: Number(i.quantity) })),
});
const unitOf = (id) => props.materials.catalog.find((m) => m.id === id)?.measure_unit ?? '';

// ── 5. Muestras rotuladas y envío a patología ───────────────────────────────
const spForm = reactive({ fixative: 'formol_10', site: P.value?.target_site ?? '', laterality: P.value?.laterality ?? '', cores: '', description: '' });
const addSpecimen = () => send('post', `${base}/muestras`, {
  ...spForm, laterality: spForm.laterality || null, cores: spForm.cores || null,
}, { onSuccess: () => { spForm.cores = ''; spForm.description = ''; } });

const shipForm = reactive({ pathology_lab_id: props.catalogs.labs[0]?.id ?? null, courier: '', notes: '', specimen_ids: unshipped.value.map((s) => s.id) });
watch(unshipped, (list) => { shipForm.specimen_ids = list.map((s) => s.id); });
const sendShipment = () => send('post', `${base}/envios`, { ...shipForm });
const receptions = reactive({});

// Anular una muestra registrada por error: motivo obligatorio (queda en la bitácora).
const voiding = ref(null);
const voidReason = ref('');
const startVoid = (s) => { voiding.value = s.id; voidReason.value = ''; };
const voidSpecimen = (s) => send('post', `${base}/muestras/${s.id}/anular`, { reason: voidReason.value }, {
  onSuccess: () => { voiding.value = null; voidReason.value = ''; },
});
const registerReception = (sh) => send('post', `/biopsias/envios/${sh.id}/recepcion`, { received_by_name: receptions[sh.id] ?? '' });

// ── 6. Resultado histopatológico ─────────────────────────────────────────────
const resFormOpen = ref(false);
const resForm = reactive({
  diagnosis: '', category: '', pathologist_name: '', lab_report_number: '', reported_on: todayIso,
  pathology_shipment_id: props.shipments.at(-1)?.id ?? null,
});
const resFile = ref(null);
const showResultForm = computed(() => props.permissions.registrar && props.shipments.length > 0 && (!currentResult.value || resFormOpen.value));
const saveResult = () => send('post', `${base}/resultado`, { ...resForm, file: resFile.value?.files?.[0] ?? null }, {
  forceFormData: true,
  onSuccess: () => { resFormOpen.value = false; if (resFile.value) resFile.value.value = ''; },
});

// ── 7. Correlación radio-patológica ──────────────────────────────────────────
const corrFormOpen = ref(false);
const corrForm = reactive({ concordance: 'concordante', final_category: '', recommendation: 'alta', follow_up_due_on: '', rationale: '' });
const needsAction = computed(() => props.catalogs.needs_action.includes(corrForm.concordance));
const recOptions = computed(() => Object.entries(props.catalogs.recommendations)
  .filter(([k]) => !needsAction.value || props.catalogs.action_recommendations.includes(k)));
watch(() => corrForm.concordance, () => {
  if (needsAction.value && !props.catalogs.action_recommendations.includes(corrForm.recommendation)) corrForm.recommendation = 'rebiopsia';
});
watch(currentResult, (r) => { if (r?.category === 'no_diagnostico') corrForm.concordance = 'no_diagnostica'; }, { immediate: true });
const finalOptions = computed(() => (P.value?.prior_classification_system ? props.catalogs.classifications[P.value.prior_classification_system] : null));
const showCorrForm = computed(() => props.permissions.realizar && !!currentResult.value
  && (!currentCorr.value || !currentCorr.value.on_current_result || corrFormOpen.value));
const saveCorr = () => send('post', `${base}/correlacion`, {
  ...corrForm, final_category: corrForm.final_category || null, follow_up_due_on: corrForm.follow_up_due_on || null,
}, { onSuccess: () => { corrFormOpen.value = false; } });

// ── 8. Seguimiento ───────────────────────────────────────────────────────────
const notifyForm = reactive({ channel: 'telefono' });
const notify = () => send('post', `${base}/notificacion`, { ...notifyForm });
const recNote = ref('');
const completeRecommendation = () => send('post', `${base}/recomendacion`, { note: recNote.value });
const followUpOverdue = computed(() => currentCorr.value?.follow_up_due_on && !P.value?.recommendation_done_at
  && currentCorr.value.recommendation !== 'alta' && currentCorr.value.follow_up_due_on < todayIso);
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-5">
      <!-- Encabezado del caso -->
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="space-y-1">
          <Button variant="ghost" size="sm" class="-ml-3" @click="router.get('/biopsias')">
            <ChevronLeft class="h-4 w-4" /> Biopsias
          </Button>
          <h1 class="flex flex-wrap items-center gap-2 text-xl font-semibold text-foreground">
            <Microscope class="h-5 w-5 text-primary" /> {{ study.procedure }}
            <span v-if="P" class="rounded-md border border-border px-2 py-0.5 font-mono text-sm font-medium tabular-nums text-muted-foreground">{{ P.folio }}</span>
          </h1>
          <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
            <Badge :tone="stage.tone">{{ stage.label }}</Badge>
            <span>Responsable: <span class="font-medium text-foreground">{{ stage.responsible }}</span></span>
            <span aria-hidden="true">·</span>
            <span>{{ stage.next }}</span>
          </div>
          <div v-if="P?.alerts?.length" class="flex flex-wrap gap-1 pt-1">
            <Badge v-for="a in P.alerts" :key="a.key" tone="rose" class="gap-1"><AlertTriangle class="h-3 w-3" /> {{ a.label }}</Badge>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button v-if="note" variant="secondary" size="sm" @click="openPdf(`${base}/nota.pdf`)"><Printer class="h-4 w-4" /> Nota</Button>
          <Button v-if="specimens.length" variant="secondary" size="sm" @click="openPdf(`${base}/etiquetas.pdf`)"><Printer class="h-4 w-4" /> Etiquetas</Button>
        </div>
      </div>

      <div v-if="flashSuccess" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ flashSuccess }}</div>
      <div v-if="err('error')" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700" role="alert">
        <AlertTriangle class="h-4 w-4 shrink-0" /> {{ err('error') }}
      </div>

      <!-- 1. Orden y agenda: paciente (dos identificadores) y estudio -->
      <Card>
        <CardContent class="grid gap-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <div class="text-xs text-muted-foreground">Paciente</div>
            <div class="font-medium text-foreground">{{ patient.name }}</div>
            <div class="text-xs text-muted-foreground">Nac. <span class="font-mono tabular-nums">{{ patient.birth_date ?? 'N/D' }}</span> · {{ patient.age ?? '—' }} años · {{ patient.gender ?? '' }}</div>
          </div>
          <div>
            <div class="text-xs text-muted-foreground">Alergias (expediente)</div>
            <div class="text-sm" :class="patient.allergies.length ? 'font-medium text-rose-700' : 'text-foreground'">{{ patient.allergies.length ? patient.allergies.join(', ') : 'Sin alergias registradas' }}</div>
          </div>
          <div>
            <div class="text-xs text-muted-foreground">Estudio #{{ study.id }} · {{ study.status }}</div>
            <div class="text-sm text-foreground">{{ fmtDateTime(study.date) }}</div>
            <div class="text-xs text-muted-foreground">{{ study.branch }} · {{ study.payer }}</div>
          </div>
          <div>
            <div class="text-xs text-muted-foreground">Médico que envía / radiólogo</div>
            <div class="text-sm text-foreground">{{ study.doctor ?? 'A quien corresponda' }}</div>
            <div class="text-xs text-muted-foreground">{{ study.radiologist ?? 'Sin radiólogo asignado' }}</div>
          </div>
        </CardContent>
      </Card>

      <Tabs v-model="tab">
        <TabsList class="w-full flex-wrap">
          <TabsTrigger v-for="s in steps" :key="s.value" :value="s.value">
            <CheckCircle2 v-if="s.done" class="h-4 w-4 text-emerald-600" aria-label="Completo" />
            <Circle v-else class="h-4 w-4 text-[var(--text-subtle)]" aria-label="Pendiente" />
            {{ s.title }}
          </TabsTrigger>
        </TabsList>

        <!-- ── 2. Preprocedimiento y consentimiento ───────────────────────── -->
        <TabsContent value="pre" class="grid gap-5 lg:grid-cols-[1fr_380px]">
          <Card>
            <CardContent class="space-y-4">
              <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold text-foreground">Preprocedimiento</h2>
                <span v-if="P?.preprocedure_at" class="text-xs text-muted-foreground">{{ P.preprocedure_by }} · {{ fmtDateTime(P.preprocedure_at) }}</span>
              </div>
              <p v-if="pause.complete" class="flex items-center gap-2 text-xs text-muted-foreground"><Lock class="h-3.5 w-3.5" /> Confirmado en la pausa de seguridad: ya no se edita.</p>
              <fieldset :disabled="preLocked" class="space-y-4">
                <div>
                  <Label for="bx-ind">Indicación</Label>
                  <Textarea id="bx-ind" v-model="pre.indication" rows="2" placeholder="Hallazgo por imagen que motiva la biopsia" />
                  <p v-if="err('indication')" class="mt-1 text-xs text-rose-600">{{ err('indication') }}</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                  <div>
                    <Label>Órgano</Label>
                    <Select v-model="pre.target_organ" aria-label="Órgano">
                      <option value="" disabled>Elige el órgano</option>
                      <option v-for="(l, k) in catalogs.organs" :key="k" :value="k">{{ l }}</option>
                    </Select>
                    <p v-if="err('target_organ')" class="mt-1 text-xs text-rose-600">{{ err('target_organ') }}</p>
                  </div>
                  <div>
                    <Label for="bx-site">Sitio / lesión objetivo</Label>
                    <Input id="bx-site" v-model="pre.target_site" placeholder="p. ej. radio 2, a 3 cm del pezón" />
                    <p v-if="err('target_site')" class="mt-1 text-xs text-rose-600">{{ err('target_site') }}</p>
                  </div>
                </div>
                <div>
                  <Label>Lateralidad</Label>
                  <div class="mt-1 flex flex-wrap gap-2" role="radiogroup" aria-label="Lateralidad">
                    <button
                      v-for="(l, k) in catalogs.lateralities" :key="k" type="button" role="radio" :aria-checked="pre.laterality === k"
                      class="h-9 rounded-md border px-3 text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                      :class="pre.laterality === k ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card text-foreground hover:bg-muted'"
                      @click="pre.laterality = k"
                    >{{ l }}</button>
                  </div>
                  <p v-if="err('laterality')" class="mt-1 text-xs text-rose-600">{{ err('laterality') }}</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                  <div>
                    <Label>Clasificación previa</Label>
                    <Select v-model="pre.prior_classification_system" aria-label="Sistema de clasificación">
                      <option value="">No aplica</option>
                      <option v-for="(v, sys) in catalogs.classifications" :key="sys" :value="sys">{{ sys }}</option>
                    </Select>
                  </div>
                  <div v-if="pre.prior_classification_system">
                    <Label>Categoría</Label>
                    <Select v-model="pre.prior_classification" aria-label="Categoría">
                      <option value="" disabled>Elige</option>
                      <option v-for="v in catalogs.classifications[pre.prior_classification_system]" :key="v" :value="v">{{ pre.prior_classification_system }} {{ v }}</option>
                    </Select>
                    <p v-if="err('prior_classification')" class="mt-1 text-xs text-rose-600">{{ err('prior_classification') }}</p>
                  </div>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                  <div>
                    <Label>Anticoagulantes / antiagregantes</Label>
                    <Select v-model="pre.anticoagulant_status" aria-label="Anticoagulación">
                      <option v-for="(l, k) in catalogs.anticoagulant" :key="k" :value="k">{{ l }}</option>
                    </Select>
                  </div>
                  <div v-if="pre.anticoagulant_status !== 'ninguno'">
                    <Label for="bx-anticoag">Fármaco y suspensión</Label>
                    <Input id="bx-anticoag" v-model="pre.anticoagulant_detail" placeholder="p. ej. clopidogrel suspendido 7 días antes" />
                    <p v-if="err('anticoagulant_detail')" class="mt-1 text-xs text-rose-600">{{ err('anticoagulant_detail') }}</p>
                  </div>
                </div>
                <div>
                  <Label for="bx-allergies">Alergias confirmadas con el paciente</Label>
                  <Input id="bx-allergies" v-model="pre.allergies" placeholder="Negadas" />
                </div>
              </fieldset>
              <div v-if="!preLocked" class="flex justify-end">
                <Button :disabled="busy" @click="savePre"><Save class="h-4 w-4" /> Guardar preprocedimiento</Button>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-3">
              <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><FileSignature class="h-4 w-4 text-primary" /> Consentimiento informado</h2>
              <div v-for="c in consents" :key="c.id" class="space-y-2 rounded-md border border-border p-3">
                <div class="flex items-center justify-between">
                  <Badge :tone="c.signed_at ? 'emerald' : 'amber'">{{ c.signed_at ? 'Firmado' : 'Pendiente de firma' }}</Badge>
                  <span class="text-xs text-muted-foreground">{{ fmtDateTime(c.signed_at ?? c.created_at) }}</span>
                </div>
                <p class="max-h-40 overflow-y-auto whitespace-pre-line text-xs leading-relaxed text-muted-foreground">{{ c.content }}</p>
                <p v-if="c.witness" class="text-xs text-muted-foreground">Testigo: {{ c.witness }}</p>
                <div v-if="!c.signed_at && permissions.registrar" class="flex items-end gap-2">
                  <div class="flex-1">
                    <Label for="bx-witness">Testigo (opcional)</Label>
                    <Input id="bx-witness" v-model="witness" />
                  </div>
                  <Button size="default" :disabled="busy" @click="signConsent(c)">Registrar firma</Button>
                </div>
              </div>
              <p v-if="!consents.length" class="text-xs text-muted-foreground">
                Se genera desde la plantilla de Doc. Legales con el sitio y la lateralidad del preprocedimiento.
              </p>
              <Button
                v-if="permissions.registrar && !consents.length"
                variant="secondary" class="w-full" :disabled="busy || !P?.preprocedure_at" @click="generateConsent"
              ><FileSignature class="h-4 w-4" /> Generar consentimiento</Button>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ── 3. Pausa de seguridad ─────────────────────────────────────── -->
        <TabsContent value="pausa">
          <Card>
            <CardContent class="space-y-4">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><ShieldCheck class="h-4 w-4 text-primary" /> Pausa de seguridad</h2>
                <Badge :tone="pause.complete ? 'emerald' : 'amber'">{{ pause.complete ? `Completa · ${fmtDateTime(pause.completed_at)}` : 'Bloquea la toma de muestra' }}</Badge>
              </div>
              <!-- Lo que se confirma en voz alta, a la vista. -->
              <div class="grid gap-3 rounded-md border border-border bg-muted/40 p-4 sm:grid-cols-3">
                <div>
                  <div class="text-xs text-muted-foreground">Identificador 1 · nombre completo</div>
                  <div class="font-medium text-foreground">{{ patient.name }}</div>
                </div>
                <div>
                  <div class="text-xs text-muted-foreground">Identificador 2 · fecha de nacimiento</div>
                  <div class="font-mono font-medium tabular-nums text-foreground">{{ patient.birth_date ?? 'N/D' }}</div>
                </div>
                <div>
                  <div class="text-xs text-muted-foreground">Procedimiento</div>
                  <div class="text-sm text-foreground">{{ study.procedure }}</div>
                </div>
                <div>
                  <div class="text-xs text-muted-foreground">Sitio</div>
                  <div class="text-sm text-foreground">{{ label(catalogs.organs, P?.target_organ) }} — {{ P?.target_site ?? '—' }}</div>
                </div>
                <div>
                  <div class="text-xs text-muted-foreground">Lateralidad marcada</div>
                  <div class="text-base font-semibold uppercase text-foreground">{{ label(catalogs.lateralities, P?.laterality) }}</div>
                </div>
                <div>
                  <div class="text-xs text-muted-foreground">Consentimiento</div>
                  <Badge :tone="signedConsent ? 'emerald' : 'rose'">{{ signedConsent ? 'Firmado' : 'Sin firma' }}</Badge>
                </div>
                <div>
                  <div class="text-xs text-muted-foreground">Alergias</div>
                  <div class="text-sm text-foreground">{{ P?.allergies || 'Negadas' }}</div>
                </div>
                <div class="sm:col-span-2">
                  <div class="text-xs text-muted-foreground">Anticoagulación</div>
                  <div class="text-sm text-foreground">{{ label(catalogs.anticoagulant, P?.anticoagulant_status) }}{{ P?.anticoagulant_detail ? `: ${P.anticoagulant_detail}` : '' }}</div>
                </div>
              </div>

              <p v-if="!P?.preprocedure_at" class="text-sm text-muted-foreground">Registra primero el preprocedimiento.</p>
              <ul class="divide-y divide-border rounded-md border border-border">
                <li v-for="i in pause.items" :key="i.key" class="flex items-center justify-between gap-3 px-3 py-2.5">
                  <label class="flex items-center gap-3 text-sm text-foreground">
                    <input
                      v-model="pauseItems[i.key]" type="checkbox"
                      :disabled="pauseLocked || (i.key === 'consentimiento' && !signedConsent) || (i.key === 'lateralidad' && !P?.laterality)"
                      class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring"
                    />
                    {{ i.label }}
                  </label>
                  <span v-if="i.done" class="whitespace-nowrap text-xs text-muted-foreground">{{ i.by }} · {{ fmtDateTime(i.at) }}</span>
                </li>
              </ul>
              <p v-if="err('items.consentimiento')" class="text-xs text-rose-600">{{ err('items.consentimiento') }}</p>
              <p v-if="err('items.lateralidad')" class="text-xs text-rose-600">{{ err('items.lateralidad') }}</p>
              <div v-if="!pauseLocked" class="flex justify-end">
                <Button :disabled="busy" @click="savePause"><ShieldCheck class="h-4 w-4" /> Confirmar pausa</Button>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ── 4. Nota del procedimiento (NOM-004) e insumos ─────────────── -->
        <TabsContent value="nota" class="grid gap-5 lg:grid-cols-[1fr_380px]">
          <Card>
            <CardContent class="space-y-4">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><FileText class="h-4 w-4 text-primary" /> Nota del procedimiento</h2>
                <div v-if="note" class="flex items-center gap-2">
                  <Badge :tone="note.finalized_at ? 'emerald' : 'amber'">{{ note.finalized_at ? 'Finalizada' : 'Borrador' }} · v{{ note.version }}</Badge>
                </div>
              </div>
              <p v-if="!pause.complete" class="flex items-center gap-2 text-sm text-muted-foreground"><Lock class="h-4 w-4" /> Requiere la pausa de seguridad completa.</p>

              <!-- Finalizada: solo lectura. Corregir crea la versión siguiente (NOM-004). -->
              <template v-if="note?.finalized_at && !correcting">
                <dl class="divide-y divide-border rounded-md border border-border">
                  <div v-for="f in catalogs.note_schema" :key="f.key" class="grid gap-1 px-3 py-2 sm:grid-cols-[200px_1fr]">
                    <dt class="text-xs font-medium text-muted-foreground">{{ f.label }}</dt>
                    <dd class="whitespace-pre-line text-sm text-foreground">{{ f.type === 'select' ? label(f.options, note.structured[f.key]) : (note.structured[f.key] ?? '—') }}</dd>
                  </div>
                </dl>
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                  <span>Firmada por {{ note.approved_by }} · {{ fmtDateTime(note.finalized_at) }}<template v-if="note.seal_hash"> · sello <span class="font-mono">{{ note.seal_hash.slice(0, 16).toUpperCase() }}</span></template><template v-if="note.seal"> · <span :class="note.seal.intact === false ? 'font-medium text-rose-700' : 'text-emerald-700'">{{ note.seal.label }}</span></template></span>
                  <Button v-if="permissions.realizar" variant="secondary" size="sm" @click="correcting = true">Corregir (crea la versión {{ note.version + 1 }})</Button>
                </div>
              </template>

              <template v-else>
                <fieldset :disabled="!noteEditable" class="space-y-4">
                  <div v-for="f in noteSchema" :key="f.key">
                    <Label :for="`bx-note-${f.key}`">{{ f.label }}</Label>
                    <Select v-if="f.type === 'select'" v-model="noteForm[f.key]" :aria-label="f.label">
                      <option value="" disabled>Elige</option>
                      <option v-for="(l, k) in f.options" :key="k" :value="k">{{ l }}</option>
                    </Select>
                    <Textarea v-else-if="f.type === 'textarea'" :id="`bx-note-${f.key}`" v-model="noteForm[f.key]" rows="3" />
                    <Input v-else :id="`bx-note-${f.key}`" v-model="noteForm[f.key]" :type="f.type === 'number' ? 'number' : 'text'" :class="f.type === 'number' ? 'w-32 font-mono tabular-nums' : ''" />
                  </div>
                  <p class="text-xs text-muted-foreground">
                    {{ serverFields.map((f) => f.label).join(' e ') }}: los llena el sistema al guardar (radiólogo que firma y consumo real registrado).
                  </p>
                </fieldset>
                <div v-if="noteEditable" class="flex flex-wrap justify-end gap-2">
                  <Button v-if="correcting" variant="ghost" @click="correcting = false">Cancelar</Button>
                  <Button variant="secondary" :disabled="busy" @click="saveNote(false)"><Save class="h-4 w-4" /> Guardar borrador</Button>
                  <Button :disabled="busy" @click="saveNote(true)"><FileSignature class="h-4 w-4" /> Finalizar y firmar</Button>
                </div>
              </template>

              <details v-if="noteHistory.length" class="rounded-md border border-border px-3 py-2">
                <summary class="flex cursor-pointer items-center gap-2 text-xs font-medium text-muted-foreground"><History class="h-3.5 w-3.5" /> Versiones anteriores ({{ noteHistory.length }})</summary>
                <div v-for="n in noteHistory" :key="n.id" class="mt-2 border-t border-border pt-2">
                  <div class="text-xs text-muted-foreground">v{{ n.version }} · {{ n.finalized_at ? `finalizada ${fmtDateTime(n.finalized_at)} por ${n.approved_by}` : 'borrador' }}</div>
                  <p class="whitespace-pre-line text-xs text-foreground">{{ n.content }}</p>
                </div>
              </details>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-3">
              <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold text-foreground">Insumos consumidos</h2>
                <Button v-if="permissions.realizar && materials.bom.length" variant="ghost" size="sm" @click="loadBom">Cargar receta</Button>
              </div>
              <fieldset :disabled="!permissions.realizar" class="space-y-2">
                <div v-for="(it, idx) in items" :key="idx" class="flex items-center gap-2">
                  <Select v-model="it.material_id" class="flex-1" aria-label="Insumo">
                    <option :value="null" disabled>Insumo</option>
                    <option v-for="m in materials.catalog" :key="m.id" :value="m.id">{{ m.name }}</option>
                  </Select>
                  <Input v-model="it.quantity" type="number" min="0.01" step="0.01" class="w-20 font-mono tabular-nums" :aria-label="`Cantidad ${unitOf(it.material_id)}`" />
                  <Button v-if="permissions.realizar" variant="ghost" size="icon" aria-label="Quitar" @click="items.splice(idx, 1)"><Trash2 class="h-4 w-4" /></Button>
                </div>
              </fieldset>
              <p v-if="!items.length" class="text-xs text-muted-foreground">Sin insumos registrados.</p>
              <div v-if="permissions.realizar" class="flex justify-between">
                <Button variant="ghost" size="sm" @click="addItem"><Plus class="h-4 w-4" /> Agregar</Button>
                <Button size="sm" variant="secondary" :disabled="busy" @click="saveMaterials">Guardar insumos</Button>
              </div>
              <p class="text-xs text-muted-foreground">Descuenta el stock de la unidad y queda en la bitácora de inventario.</p>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ── 5. Muestras rotuladas y envío a patología ─────────────────── -->
        <TabsContent value="muestras" class="space-y-5">
          <Card>
            <CardContent class="space-y-4">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><TestTubes class="h-4 w-4 text-primary" /> Muestras rotuladas</h2>
                <Button v-if="specimens.length" variant="secondary" size="sm" @click="openPdf(`${base}/etiquetas.pdf`)"><Printer class="h-4 w-4" /> Imprimir etiquetas</Button>
              </div>
              <Table v-if="specimens.length">
                <TableHeader><TableRow>
                  <TableHead>Código</TableHead><TableHead>Sitio</TableHead><TableHead>Lateralidad</TableHead>
                  <TableHead>Fijador</TableHead><TableHead class="text-right">Cilindros</TableHead><TableHead>Envío</TableHead>
                  <TableHead v-if="permissions.realizar" class="sr-only">Acciones</TableHead>
                </TableRow></TableHeader>
                <TableBody>
                  <template v-for="s in specimens" :key="s.id">
                    <TableRow :class="s.voided_at ? 'text-[var(--text-subtle)]' : ''">
                      <TableCell class="font-mono text-xs tabular-nums" :class="s.voided_at ? 'line-through' : ''">{{ s.code }}</TableCell>
                      <TableCell>
                        {{ s.site }}<div v-if="s.description" class="text-xs text-muted-foreground">{{ s.description }}</div>
                        <div v-if="s.voided_at" class="text-xs text-rose-700">Anulada por {{ s.voided_by }} · {{ fmtDateTime(s.voided_at) }} · {{ s.void_reason }}</div>
                      </TableCell>
                      <TableCell>{{ label(catalogs.lateralities, s.laterality) }}</TableCell>
                      <TableCell>{{ label(catalogs.fixatives, s.fixative) }}</TableCell>
                      <TableCell class="text-right font-mono tabular-nums">{{ s.cores ?? '—' }}</TableCell>
                      <TableCell>
                        <Badge v-if="s.voided_at" tone="rose">Anulada</Badge>
                        <Badge v-else :tone="s.shipment ? 'teal' : 'amber'">{{ s.shipment ?? 'Por enviar' }}</Badge>
                      </TableCell>
                      <TableCell v-if="permissions.realizar" class="text-right">
                        <Button v-if="s.voidable && voiding !== s.id" variant="ghost" size="sm" @click="startVoid(s)">Anular</Button>
                        <span v-else-if="!s.voided_at" class="text-xs text-muted-foreground" title="Tiene un resultado de patología vigente">Con resultado</span>
                      </TableCell>
                    </TableRow>
                    <TableRow v-if="voiding === s.id">
                      <TableCell colspan="7">
                        <div class="flex flex-wrap items-end gap-2">
                          <div class="min-w-64 flex-1">
                            <Label :for="`bx-void-${s.id}`">Motivo de la anulación de {{ s.code }}</Label>
                            <Input :id="`bx-void-${s.id}`" v-model="voidReason" placeholder="p. ej. rotulada con el sitio equivocado" />
                            <p v-if="err('reason')" class="mt-1 text-xs text-rose-600">{{ err('reason') }}</p>
                          </div>
                          <Button variant="ghost" @click="voiding = null">Cancelar</Button>
                          <Button variant="destructive" :disabled="busy || voidReason.trim().length < 5" @click="voidSpecimen(s)">Anular muestra</Button>
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">La muestra no se borra: queda tachada, con su motivo, en la etiqueta y en la hoja de envío.</p>
                      </TableCell>
                    </TableRow>
                  </template>
                </TableBody>
              </Table>

              <div v-if="permissions.realizar" class="rounded-md border border-border p-4">
                <div v-if="!pause.complete" class="mb-3 flex items-center gap-2 text-sm font-medium text-rose-700">
                  <Lock class="h-4 w-4" /> Bloqueado: sin pausa de seguridad completa no se registra la toma de muestra.
                </div>
                <fieldset :disabled="!pause.complete" class="grid gap-3 sm:grid-cols-[180px_1fr_150px_110px]">
                  <div>
                    <Label>Fijador / contenedor</Label>
                    <Select v-model="spForm.fixative" aria-label="Fijador">
                      <option v-for="(l, k) in catalogs.fixatives" :key="k" :value="k">{{ l }}</option>
                    </Select>
                  </div>
                  <div>
                    <Label for="bx-sp-site">Sitio</Label>
                    <Input id="bx-sp-site" v-model="spForm.site" />
                    <p v-if="err('site')" class="mt-1 text-xs text-rose-600">{{ err('site') }}</p>
                  </div>
                  <div>
                    <Label>Lateralidad</Label>
                    <Select v-model="spForm.laterality" aria-label="Lateralidad de la muestra">
                      <option v-for="(l, k) in catalogs.lateralities" :key="k" :value="k">{{ l }}</option>
                    </Select>
                  </div>
                  <div>
                    <Label for="bx-sp-cores">Cilindros</Label>
                    <Input id="bx-sp-cores" v-model="spForm.cores" type="number" min="1" max="30" class="font-mono tabular-nums" />
                  </div>
                  <div class="sm:col-span-3">
                    <Label for="bx-sp-desc">Descripción (opcional)</Label>
                    <Input id="bx-sp-desc" v-model="spForm.description" />
                  </div>
                  <div class="flex items-end">
                    <Button class="w-full" :disabled="busy" @click="addSpecimen"><Plus class="h-4 w-4" /> Registrar</Button>
                  </div>
                </fieldset>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-4">
              <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><Send class="h-4 w-4 text-primary" /> Envío a patología</h2>
              <div v-for="sh in shipments" :key="sh.id" class="space-y-2 rounded-md border border-border p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <div class="text-sm">
                    <span class="font-mono font-medium tabular-nums">{{ sh.folio }}</span> · {{ sh.lab }}
                    <div class="text-xs text-muted-foreground">Enviado {{ fmtDateTime(sh.sent_at) }} · {{ sh.specimens.join(', ') }}<template v-if="sh.courier"> · {{ sh.courier }}</template></div>
                  </div>
                  <div class="flex items-center gap-2">
                    <Badge :tone="sh.received_at ? 'emerald' : 'amber'">{{ sh.received_at ? `Recibido ${fmtDate(sh.received_at)}` : 'Sin acuse' }}</Badge>
                    <Button variant="secondary" size="sm" @click="openPdf(`/biopsias/envios/${sh.id}/hoja.pdf`)"><Printer class="h-4 w-4" /> Hoja de envío</Button>
                  </div>
                </div>
                <p v-if="sh.received_by_name" class="text-xs text-muted-foreground">Recibió: {{ sh.received_by_name }}</p>
                <div v-if="!sh.received_at && permissions.registrar" class="flex items-end gap-2">
                  <div class="flex-1">
                    <Label :for="`bx-rec-${sh.id}`">Quién recibe en el laboratorio</Label>
                    <Input :id="`bx-rec-${sh.id}`" v-model="receptions[sh.id]" />
                  </div>
                  <Button variant="secondary" :disabled="busy || !receptions[sh.id]" @click="registerReception(sh)">Registrar recepción</Button>
                </div>
              </div>

              <div v-if="permissions.registrar && unshipped.length" class="space-y-3 rounded-md border border-border p-4">
                <div class="grid gap-3 sm:grid-cols-3">
                  <div>
                    <Label>Laboratorio de patología</Label>
                    <Select v-model="shipForm.pathology_lab_id" aria-label="Laboratorio">
                      <option v-for="l in catalogs.labs" :key="l.id" :value="l.id">{{ l.name }}</option>
                    </Select>
                    <p v-if="err('pathology_lab_id')" class="mt-1 text-xs text-rose-600">{{ err('pathology_lab_id') }}</p>
                  </div>
                  <div>
                    <Label for="bx-courier">Mensajería</Label>
                    <Input id="bx-courier" v-model="shipForm.courier" />
                  </div>
                  <div>
                    <Label for="bx-ship-notes">Notas</Label>
                    <Input id="bx-ship-notes" v-model="shipForm.notes" />
                  </div>
                </div>
                <div class="flex flex-wrap gap-3">
                  <label v-for="s in unshipped" :key="s.id" class="flex items-center gap-2 text-sm">
                    <input v-model="shipForm.specimen_ids" type="checkbox" :value="s.id" class="h-4 w-4 rounded border-border text-primary focus-visible:ring-2 focus-visible:ring-ring" />
                    <span class="font-mono text-xs">{{ s.code }}</span>
                  </label>
                </div>
                <div class="flex justify-end">
                  <Button :disabled="busy || !shipForm.specimen_ids.length || !shipForm.pathology_lab_id" @click="sendShipment"><Send class="h-4 w-4" /> Registrar envío</Button>
                </div>
              </div>
              <p v-if="!shipments.length && !unshipped.length" class="text-sm text-muted-foreground">Aún no hay muestras que enviar.</p>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ── 6. Resultado histopatológico ──────────────────────────────── -->
        <TabsContent value="resultado" class="space-y-5">
          <Card>
            <CardContent class="space-y-4">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><FlaskConical class="h-4 w-4 text-primary" /> Resultado histopatológico</h2>
                <Button v-if="currentResult && permissions.registrar && !resFormOpen" variant="secondary" size="sm" @click="resFormOpen = true">Capturar corrección (versión {{ currentResult.version + 1 }})</Button>
              </div>

              <div v-if="currentResult" class="space-y-2 rounded-md border border-border p-4">
                <div class="flex flex-wrap items-center gap-2">
                  <Badge :tone="catalogs.result_tones[currentResult.category]">{{ label(catalogs.result_categories, currentResult.category) }}</Badge>
                  <span class="text-xs text-muted-foreground">v{{ currentResult.version }} · reporte {{ currentResult.lab_report_number ?? 's/n' }} del {{ fmtDate(currentResult.reported_on) }}</span>
                </div>
                <p class="whitespace-pre-line text-sm text-foreground">{{ currentResult.diagnosis }}</p>
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                  <span>{{ currentResult.pathologist_name }} · recibido {{ fmtDateTime(currentResult.received_at) }} · capturó {{ currentResult.recorded_by }}</span>
                  <Button v-if="currentResult.has_file" variant="ghost" size="sm" @click="openPdf(`/biopsias/resultados/${currentResult.id}/archivo`)"><FileText class="h-4 w-4" /> Reporte del laboratorio</Button>
                </div>
              </div>
              <p v-else-if="!shipments.length" class="text-sm text-muted-foreground">El resultado se captura después del envío a patología.</p>

              <div v-if="showResultForm" class="space-y-3 rounded-md border border-border p-4">
                <div>
                  <Label for="bx-dx">Diagnóstico histopatológico</Label>
                  <Textarea id="bx-dx" v-model="resForm.diagnosis" rows="3" />
                  <p v-if="err('diagnosis')" class="mt-1 text-xs text-rose-600">{{ err('diagnosis') }}</p>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                  <div>
                    <Label>Categoría</Label>
                    <Select v-model="resForm.category" aria-label="Categoría">
                      <option value="" disabled>Elige</option>
                      <option v-for="(l, k) in catalogs.result_categories" :key="k" :value="k">{{ l }}</option>
                    </Select>
                    <p v-if="err('category')" class="mt-1 text-xs text-rose-600">{{ err('category') }}</p>
                  </div>
                  <div>
                    <Label for="bx-pathologist">Patólogo</Label>
                    <Input id="bx-pathologist" v-model="resForm.pathologist_name" />
                    <p v-if="err('pathologist_name')" class="mt-1 text-xs text-rose-600">{{ err('pathologist_name') }}</p>
                  </div>
                  <div>
                    <Label for="bx-report">Número de reporte</Label>
                    <Input id="bx-report" v-model="resForm.lab_report_number" class="font-mono" />
                  </div>
                  <div>
                    <Label for="bx-reported">Fecha del reporte</Label>
                    <Input id="bx-reported" v-model="resForm.reported_on" type="date" :max="todayIso" class="font-mono" />
                    <p v-if="err('reported_on')" class="mt-1 text-xs text-rose-600">{{ err('reported_on') }}</p>
                  </div>
                  <div>
                    <Label>Envío</Label>
                    <Select v-model="resForm.pathology_shipment_id" aria-label="Envío">
                      <option v-for="sh in shipments" :key="sh.id" :value="sh.id">{{ sh.folio }} · {{ sh.lab }}</option>
                    </Select>
                  </div>
                  <div>
                    <Label for="bx-pdf">PDF del laboratorio (opcional)</Label>
                    <input id="bx-pdf" ref="resFile" type="file" accept="application/pdf" class="block w-full text-sm text-muted-foreground file:mr-3 file:h-9 file:rounded-md file:border file:border-border file:bg-card file:px-3 file:text-sm file:font-medium file:text-foreground" />
                    <p v-if="err('file')" class="mt-1 text-xs text-rose-600">{{ err('file') }}</p>
                  </div>
                </div>
                <div class="flex justify-end gap-2">
                  <Button v-if="resFormOpen" variant="ghost" @click="resFormOpen = false">Cancelar</Button>
                  <Button :disabled="busy" @click="saveResult"><Upload class="h-4 w-4" /> Registrar resultado</Button>
                </div>
              </div>

              <details v-if="results.length > 1" class="rounded-md border border-border px-3 py-2">
                <summary class="flex cursor-pointer items-center gap-2 text-xs font-medium text-muted-foreground"><History class="h-3.5 w-3.5" /> Versiones anteriores</summary>
                <div v-for="r in results.filter((x) => !x.is_current)" :key="r.id" class="mt-2 border-t border-border pt-2 text-xs">
                  <span class="text-muted-foreground">v{{ r.version }} · {{ label(catalogs.result_categories, r.category) }} · {{ fmtDateTime(r.received_at) }}</span>
                  <p class="whitespace-pre-line text-foreground">{{ r.diagnosis }}</p>
                </div>
              </details>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ── 7. Correlación radio-patológica ───────────────────────────── -->
        <TabsContent value="correlacion">
          <Card>
            <CardContent class="space-y-4">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><GitCompareArrows class="h-4 w-4 text-primary" /> Correlación radio-patológica</h2>
                <Button v-if="currentCorr?.on_current_result && permissions.realizar && !corrFormOpen" variant="secondary" size="sm" @click="corrFormOpen = true">Corregir (versión {{ currentCorr.version + 1 }})</Button>
              </div>
              <p v-if="!currentResult" class="text-sm text-muted-foreground">Se firma cuando llega el resultado histopatológico.</p>

              <div v-if="currentResult" class="grid gap-3 rounded-md border border-border bg-muted/40 p-4 sm:grid-cols-3">
                <div>
                  <div class="text-xs text-muted-foreground">Imagen (previa)</div>
                  <div class="text-sm font-medium text-foreground">{{ P?.prior_classification_system ? `${P.prior_classification_system} ${P.prior_classification}` : 'Sin clasificación' }}</div>
                </div>
                <div class="sm:col-span-2">
                  <div class="text-xs text-muted-foreground">Patología (vigente)</div>
                  <Badge :tone="catalogs.result_tones[currentResult.category]">{{ label(catalogs.result_categories, currentResult.category) }}</Badge>
                  <span class="ml-2 text-sm text-foreground">{{ currentResult.diagnosis }}</span>
                </div>
              </div>

              <div v-if="currentCorr" class="space-y-2 rounded-md border border-border p-4">
                <div class="flex flex-wrap items-center gap-2">
                  <Badge :tone="catalogs.needs_action.includes(currentCorr.concordance) ? 'rose' : 'emerald'">{{ label(catalogs.concordance, currentCorr.concordance) }}</Badge>
                  <span class="text-sm text-foreground">{{ label(catalogs.recommendations, currentCorr.recommendation) }}</span>
                  <span v-if="currentCorr.final_category" class="text-xs text-muted-foreground">· categoría final {{ currentCorr.final_category }}</span>
                  <span v-if="currentCorr.follow_up_due_on" class="font-mono text-xs tabular-nums text-muted-foreground">· fecha límite {{ currentCorr.follow_up_due_on }}</span>
                </div>
                <p v-if="currentCorr.rationale" class="whitespace-pre-line text-sm text-muted-foreground">{{ currentCorr.rationale }}</p>
                <p class="text-xs text-muted-foreground">
                  Firmó {{ currentCorr.signed_by }} · {{ fmtDateTime(currentCorr.signed_at) }} · v{{ currentCorr.version }}
                  <template v-if="currentCorr.seal"> · <span :class="currentCorr.seal.intact === false ? 'font-medium text-rose-700' : 'text-emerald-700'">{{ currentCorr.seal.label }}</span></template>
                </p>
                <p v-if="!currentCorr.on_current_result" class="flex items-center gap-2 text-xs font-medium text-amber-700"><AlertTriangle class="h-3.5 w-3.5" /> El resultado se corrigió después: firma la correlación de nuevo.</p>
              </div>

              <div v-if="showCorrForm" class="space-y-3 rounded-md border border-border p-4">
                <div>
                  <Label>Concordancia</Label>
                  <div class="mt-1 flex flex-wrap gap-2" role="radiogroup" aria-label="Concordancia">
                    <button
                      v-for="(l, k) in catalogs.concordance" :key="k" type="button" role="radio" :aria-checked="corrForm.concordance === k"
                      :disabled="currentResult?.category === 'no_diagnostico' && k !== 'no_diagnostica'"
                      class="h-9 rounded-md border px-3 text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-40"
                      :class="corrForm.concordance === k ? 'border-primary bg-primary text-primary-foreground' : 'border-border bg-card text-foreground hover:bg-muted'"
                      @click="corrForm.concordance = k"
                    >{{ l }}</button>
                  </div>
                  <p v-if="err('concordance')" class="mt-1 text-xs text-rose-600">{{ err('concordance') }}</p>
                </div>
                <p v-if="needsAction" class="flex items-center gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                  <AlertTriangle class="h-3.5 w-3.5 shrink-0" /> Discordante o no diagnóstica: la recomendación debe ser rebiopsia o revisión.
                </p>
                <div class="grid gap-3 sm:grid-cols-3">
                  <div>
                    <Label>Recomendación</Label>
                    <Select v-model="corrForm.recommendation" aria-label="Recomendación">
                      <option v-for="[k, l] in recOptions" :key="k" :value="k">{{ l }}</option>
                    </Select>
                    <p v-if="err('recommendation')" class="mt-1 text-xs text-rose-600">{{ err('recommendation') }}</p>
                  </div>
                  <div>
                    <Label>Categoría final</Label>
                    <Select v-if="finalOptions" v-model="corrForm.final_category" aria-label="Categoría final">
                      <option value="">Sin categoría</option>
                      <option v-for="v in finalOptions" :key="v" :value="v">{{ P.prior_classification_system }} {{ v }}</option>
                    </Select>
                    <Input v-else v-model="corrForm.final_category" aria-label="Categoría final" />
                  </div>
                  <div>
                    <Label for="bx-due">Fecha límite (opcional)</Label>
                    <Input id="bx-due" v-model="corrForm.follow_up_due_on" type="date" :min="todayIso" class="font-mono" :disabled="corrForm.recommendation === 'alta'" />
                    <p class="mt-1 text-xs text-muted-foreground">Vacía: 6 meses para seguimiento, 30 días para lo demás.</p>
                  </div>
                </div>
                <div>
                  <Label for="bx-rationale">Justificación</Label>
                  <Textarea id="bx-rationale" v-model="corrForm.rationale" rows="2" />
                </div>
                <div class="flex justify-end gap-2">
                  <Button v-if="corrFormOpen" variant="ghost" @click="corrFormOpen = false">Cancelar</Button>
                  <Button :disabled="busy" @click="saveCorr"><FileSignature class="h-4 w-4" /> Firmar correlación</Button>
                </div>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <!-- ── 8. Seguimiento: notificación y recomendación ──────────────── -->
        <TabsContent value="seguimiento" class="grid gap-5 lg:grid-cols-2">
          <Card>
            <CardContent class="space-y-3">
              <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><BellRing class="h-4 w-4 text-primary" /> Notificación al paciente</h2>
              <p v-if="!currentCorr" class="text-sm text-muted-foreground">Se notifica después de firmar la correlación.</p>
              <div v-else-if="P?.patient_notified_at" class="text-sm text-foreground">
                <Badge tone="emerald">Notificado</Badge>
                <span class="ml-2">{{ fmtDateTime(P.patient_notified_at) }} · {{ label(catalogs.channels, P.notification_channel) }} · {{ P.notified_by }}</span>
              </div>
              <div v-else-if="permissions.registrar" class="flex items-end gap-2">
                <div class="flex-1">
                  <Label>Medio</Label>
                  <Select v-model="notifyForm.channel" aria-label="Medio de notificación">
                    <option v-for="(l, k) in catalogs.channels" :key="k" :value="k">{{ l }}</option>
                  </Select>
                </div>
                <Button :disabled="busy" @click="notify">Registrar notificación</Button>
              </div>
              <Badge v-else tone="amber">Pendiente</Badge>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-3">
              <h2 class="flex items-center gap-2 text-sm font-semibold text-foreground"><CheckCircle2 class="h-4 w-4 text-primary" /> Recomendación</h2>
              <template v-if="currentCorr">
                <div class="flex flex-wrap items-center gap-2 text-sm">
                  <span class="text-foreground">{{ label(catalogs.recommendations, currentCorr.recommendation) }}</span>
                  <span v-if="currentCorr.follow_up_due_on" class="font-mono text-xs tabular-nums text-muted-foreground">límite {{ currentCorr.follow_up_due_on }}</span>
                  <Badge v-if="followUpOverdue" tone="rose">Vencida</Badge>
                </div>
                <p v-if="currentCorr.recommendation === 'alta'" class="text-sm text-muted-foreground">El alta no requiere acción: el caso se cierra al notificar al paciente.</p>
                <div v-else-if="P?.recommendation_done_at" class="text-sm text-foreground">
                  <Badge tone="emerald">Cumplida</Badge>
                  <span class="ml-2">{{ fmtDateTime(P.recommendation_done_at) }} · {{ P.recommendation_done_by }}</span>
                  <p class="mt-1 text-muted-foreground">{{ P.recommendation_note }}</p>
                </div>
                <div v-else-if="permissions.registrar" class="flex items-end gap-2">
                  <div class="flex-1">
                    <Label for="bx-rec-note">Qué se hizo</Label>
                    <Input id="bx-rec-note" v-model="recNote" placeholder="p. ej. rebiopsia agendada, estudio #…" />
                    <p v-if="err('note')" class="mt-1 text-xs text-rose-600">{{ err('note') }}</p>
                  </div>
                  <Button :disabled="busy || !recNote" @click="completeRecommendation">Marcar cumplida</Button>
                </div>
              </template>
              <p v-else class="text-sm text-muted-foreground">Sin correlación firmada.</p>
            </CardContent>
          </Card>
        </TabsContent>
      </Tabs>
    </div>
  </AppLayout>
</template>
