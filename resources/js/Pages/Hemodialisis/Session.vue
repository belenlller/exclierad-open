<script setup>
// Hemodiálisis — nota de sesión (NOM-004). Enfermería captura acceso, pesos, prescripción, signos
// pre/intra/post e incidencias y firma (su parte se congela); el médico escribe evolución,
// indicaciones y pronóstico y firma (la nota se cierra y se sella). Corregir lo firmado crea una
// versión nueva. Los rangos, las firmas y los cálculos se validan en el servidor; aquí se captura.
// Una sesión registrada fuera del módulo muestra su nota previa como texto; si no quedó aprobada,
// aquí se captura la nota estructurada como en cualquier otra sesión (BM-13).
import { ref, reactive, computed } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import {
  ChevronLeft, Droplets, Printer, User, Save, PenLine, Lock, History, Plus, Trash2, AlertTriangle,
  Stethoscope, HeartPulse, Scale, Settings2, ClipboardList,
} from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';

const props = defineProps({
  study: { type: Object, required: true },
  note: { type: Object, default: null },
  defaults: { type: Object, default: null },
  previousWeight: { type: Object, default: null }, // { study_id, post_weight_kg } de la sesión anterior (BM-17)
  versions: { type: Array, default: () => [] },
  legacy: { type: Array, default: () => [] },
  history: { type: Array, default: () => [] },
  options: { type: Object, required: true },
  ranges: { type: Object, default: () => ({}) },
  labels: { type: Object, default: () => ({}) },
  requiredForNurse: { type: Array, default: () => [] },
  can: { type: Object, required: true },
});

const page = usePage();
const err = (k) => {
  const v = page.props.errors?.[k];
  return Array.isArray(v) ? v[0] : v;
};
const flashSuccess = computed(() => page.props.flash?.success);
const busy = ref(false);
const base = `/hemodialisis/sesion/${props.study.id}`;
const send = (method, url, data = {}, onSuccess) => {
  busy.value = true;
  router[method](url, data, {
    preserveScroll: true,
    // Conserva lo capturado: con un error de validación la pantalla no debe perder lo tecleado.
    // Estado, firmas y versiones salen de las props, que sí se refrescan.
    preserveState: true,
    onSuccess: () => onSuccess?.(),
    onFinish: () => { busy.value = false; },
  });
};
const fmtDateTime = (d) => (d ? new Date(d).toLocaleString('es-MX', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—');
const fmtDate = (s) => {
  if (!s) return '—';
  const [y, m, d] = s.slice(0, 10).split('-').map(Number);
  const t = new Date(y, m - 1, d).toLocaleDateString('es-MX', { weekday: 'long', day: '2-digit', month: 'long', year: 'numeric' });
  return t.charAt(0).toUpperCase() + t.slice(1);
};

// ── Campos (los nombres y rangos vienen del servidor: HemodialysisNote) ─────
const num = (key, unit, step = 1) => ({ key, unit, step });
const weightFields = [num('dry_weight_kg', 'kg', 0.1), num('previous_post_weight_kg', 'kg', 0.1), num('pre_weight_kg', 'kg', 0.1), num('post_weight_kg', 'kg', 0.1)];
const prescriptionFields = [
  num('prescribed_minutes', 'min'), num('qb_ml_min', 'ml/min'), num('qd_ml_min', 'ml/min'), num('uf_goal_ml', 'ml'),
  num('dialysate_temp_c', '°C', 0.1), num('conductivity_ms', 'mS/cm', 0.1), num('bicarbonate_mmol', 'mmol/L'),
];
const heparinFields = [num('heparin_initial_ui', 'UI'), num('heparin_maintenance_ui', 'UI/h'), num('heparin_prestop_min', 'min')];
const preFields = [num('pre_bp_sys', 'mmHg'), num('pre_bp_dia', 'mmHg'), num('pre_hr', 'lpm'), num('pre_temp_c', '°C', 0.1), num('pre_spo2', '%'), num('capillary_glucose', 'mg/dL')];
const postFields = [num('post_bp_sys', 'mmHg'), num('post_bp_dia', 'mmHg'), num('post_hr', 'lpm'), num('post_temp_c', '°C', 0.1), num('actual_minutes', 'min'), num('uf_real_ml', 'ml')];
const textNursing = ['access_type', 'access_site', 'access_notes', 'dialysate', 'filter', 'filter_reuse', 'anticoagulation', 'started_at', 'ended_at', 'incident_notes', 'nursing_notes'];
const nursingKeys = [
  ...[...weightFields, ...prescriptionFields, ...heparinFields, ...preFields, ...postFields].map((f) => f.key),
  ...textNursing, 'intra_controls', 'incidents',
];
const medicalKeys = ['medical_evolution', 'medical_plan', 'prognosis'];

// Solo propiedades PROPIAS de un objeto plano (BM-04): si `defaults` llegaba como arreglo vacío,
// source.filter era Array.prototype.filter y el campo «Filtro (dializador)» se precargaba con su código.
const rawSource = props.note ?? props.defaults;
const source = rawSource && typeof rawSource === 'object' && !Array.isArray(rawSource) ? rawSource : {};
const own = (k) => (Object.hasOwn(source, k) ? source[k] : undefined);
const f = reactive(Object.fromEntries([...nursingKeys, ...medicalKeys].map((k) => [k, own(k) ?? (k === 'incidents' ? [] : k === 'intra_controls' ? [] : '')])));
f.intra_controls = (Array.isArray(own('intra_controls')) ? own('intra_controls') : []).map((r) => ({ ...r }));
f.incidents = Array.isArray(own('incidents')) ? [...own('incidents')] : [];

const label = (k) => {
  const l = props.labels[k] ?? k;
  return l.charAt(0).toUpperCase() + l.slice(1);
};
const range = (k) => props.ranges[k];
const isRequired = (k) => props.requiredForNurse.includes(k);

// ── Estado de la nota ────────────────────────────────────────────────────────
const state = computed(() => props.note?.state ?? 'nueva');
const stateTone = { cerrada: 'emerald', firmada_enfermeria: 'sky', borrador: 'amber', nueva: 'neutral' };
const nursingLocked = computed(() => !props.can.capture || !props.can.nursing || ['firmada_enfermeria', 'cerrada'].includes(state.value));
const medicalLocked = computed(() => !props.can.capture || !props.can.medical || state.value === 'cerrada');
// Cuenta que consulta pero no captura ninguna parte (p. ej. Recepción): aviso de solo lectura (BM-05).
const readOnlyRole = computed(() => !props.can.nursing && !props.can.medical);

// Peso postdiálisis previo: si la sesión anterior lo tiene, es suyo y no se edita aquí (BM-17).
if (props.previousWeight && !props.note) f.previous_post_weight_kg = props.previousWeight.post_weight_kg;
const isFixedPrevious = (k) => k === 'previous_post_weight_kg' && !!props.previousWeight;

// Cálculos de apoyo (el servidor recalcula la ganancia al guardar).
const toNum = (v) => (v === '' || v === null || v === undefined ? null : Number(v));
const gain = computed(() => {
  const pre = toNum(f.pre_weight_kg); const prev = toNum(f.previous_post_weight_kg);
  return pre !== null && prev !== null ? (pre - prev).toFixed(2) : null;
});
const ufSuggested = computed(() => {
  const pre = toNum(f.pre_weight_kg); const dry = toNum(f.dry_weight_kg);
  return pre !== null && dry !== null ? Math.max(0, Math.round((pre - dry) * 1000)) : null;
});
const lost = computed(() => {
  const pre = toNum(f.pre_weight_kg); const post = toNum(f.post_weight_kg);
  return pre !== null && post !== null ? (pre - post).toFixed(2) : null;
});
const missing = computed(() => props.requiredForNurse.filter((k) => f[k] === '' || f[k] === null || f[k] === undefined).map(label));

// ── Controles intradiálisis e incidencias ────────────────────────────────────
const addControl = () => f.intra_controls.push({ hora: '', ta_sys: '', ta_dia: '', fc: '', qb: '', pv: '', nota: '' });
const removeControl = (i) => f.intra_controls.splice(i, 1);
const toggleIncident = (k) => {
  f.incidents = f.incidents.includes(k) ? f.incidents.filter((x) => x !== k) : [...f.incidents, k];
};

// ── Guardar y firmar ─────────────────────────────────────────────────────────
const nursingPayload = () => ({
  ...Object.fromEntries(nursingKeys.map((k) => [k, f[k]])),
  intra_controls: f.intra_controls.filter((r) => Object.values(r).some((v) => v !== '' && v !== null)),
});
const medicalPayload = () => Object.fromEntries(medicalKeys.map((k) => [k, f[k]]));
const saveNursing = (then) => send('put', `${base}/nota`, nursingPayload(), then);
const saveMedical = (then) => send('put', `${base}/nota`, medicalPayload(), then);
const signNurse = () => saveNursing(() => send('post', `${base}/nota/firma-enfermeria`));
const signPhysician = () => saveMedical(() => send('post', `${base}/nota/firma-medica`));

const correcting = ref(false);
const correctionReason = ref('');
const correct = () => send('post', `${base}/nota/corregir`, { reason: correctionReason.value }, () => { correcting.value = false; });

const openPdf = (version) => window.open(`${base}/nota.pdf${version ? `?version=${version}` : ''}`, '_blank', 'noopener');
const back = () => router.get('/hemodialisis', props.study.session ? { dia: props.study.session.date } : {});
const noteTone = (s) => ({ cerrada: 'emerald', firmada_enfermeria: 'sky', borrador: 'amber', anterior: 'neutral' }[s] ?? 'neutral');
</script>

<template>
  <AppLayout>
    <div class="mx-auto max-w-[1200px] space-y-5">
      <!-- Encabezado -->
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="space-y-1">
          <Button variant="ghost" size="sm" class="-ml-3" @click="back"><ChevronLeft class="h-4 w-4" /> Hemodiálisis</Button>
          <h1 class="flex flex-wrap items-center gap-2 text-xl font-semibold text-foreground">
            <Droplets class="h-5 w-5 text-primary" /> {{ study.patient.name }}
            <span class="rounded-md border border-border px-2 py-0.5 font-mono text-sm font-medium tabular-nums text-muted-foreground">HD-{{ study.id }}</span>
          </h1>
          <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
            <Badge :tone="study.cancelled ? 'rose' : 'neutral'">{{ study.status_label }}</Badge>
            <Badge v-if="note" :tone="stateTone[state]">{{ note.state_label }} · v{{ note.version }}</Badge>
            <Badge v-else-if="legacy.length" tone="neutral">Nota previa</Badge>
            <span v-if="study.cancel_reason">Cancelada: {{ study.cancel_reason }}</span>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button v-if="note || legacy.length" variant="secondary" size="sm" @click="openPdf()"><Printer class="h-4 w-4" /> Imprimir</Button>
          <Button variant="secondary" size="sm" as="a" :href="`/patients/${study.patient.id}/expediente`"><User class="h-4 w-4" /> Expediente</Button>
        </div>
      </div>

      <div v-if="flashSuccess" class="rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ flashSuccess }}</div>
      <div v-if="err('note')" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-2.5 text-sm text-rose-700" role="alert">
        <AlertTriangle class="h-4 w-4 shrink-0" /> {{ err('note') }}
      </div>

      <!-- Datos de la sesión -->
      <Card>
        <CardContent class="grid gap-4 py-4 sm:grid-cols-2 lg:grid-cols-4">
          <div>
            <div class="text-xs text-muted-foreground">Paciente</div>
            <div class="font-medium text-foreground">{{ study.patient.name }}</div>
            <div class="text-xs text-muted-foreground">#{{ study.patient.id }} · {{ study.patient.age ?? '—' }} años · {{ study.patient.gender ?? '' }}</div>
          </div>
          <div>
            <div class="text-xs text-muted-foreground">Sesión</div>
            <div class="text-sm text-foreground">{{ study.session ? fmtDate(study.session.date) : fmtDateTime(study.date) }}</div>
            <div class="text-xs text-muted-foreground">{{ study.session?.shift ?? 'Registrada fuera del módulo' }}</div>
          </div>
          <div>
            <div class="text-xs text-muted-foreground">Puesto</div>
            <div class="text-sm text-foreground">{{ study.session?.station ?? 'Sin puesto' }}</div>
            <div class="text-xs text-muted-foreground">{{ study.session?.machine ?? '' }}<span v-if="study.session?.schedule"> · Esquema {{ study.session.schedule }}</span><span v-if="study.session?.moved"> · movida</span></div>
          </div>
          <div>
            <div class="text-xs text-muted-foreground">Servicio y convenio</div>
            <div class="text-sm text-foreground">{{ study.types }}</div>
            <div class="text-xs text-muted-foreground">{{ study.payer }} · {{ study.physician ?? 'Sin médico asignado' }}</div>
          </div>
        </CardContent>
      </Card>

      <!-- Nota previa de una sesión registrada fuera del módulo (solo lectura) -->
      <Card v-for="l in legacy" :key="l.id">
        <CardContent class="space-y-2 py-4">
          <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><Lock class="h-4 w-4 text-muted-foreground" /> {{ l.type ?? 'Nota de la sesión' }} (nota previa)</div>
          <p class="whitespace-pre-line text-sm text-foreground">{{ l.text }}</p>
          <p class="text-xs text-muted-foreground">Elaboró: {{ l.author ?? 'N/D' }}<span v-if="l.approved_at"> · aprobada {{ fmtDateTime(l.approved_at) }}</span></p>
        </CardContent>
      </Card>
      <p v-if="!can.capture && !legacy.length && !note" class="text-sm text-muted-foreground">Esta sesión no tiene nota.</p>

      <template v-if="can.capture || note">
        <div v-if="readOnlyRole" class="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-4 py-2.5 text-sm text-muted-foreground" role="status" data-testid="nota-solo-lectura">
          <Lock class="h-4 w-4 shrink-0" /> Solo lectura: tu cuenta consulta la nota; la capturan y firman enfermería y el médico.
        </div>
        <div v-if="!study.session && !note && can.capture" class="rounded-md border border-border bg-muted/40 px-4 py-2.5 text-sm text-muted-foreground" role="status" data-testid="sesion-importada-captura">
          Sesión registrada fuera del módulo: su nota se captura y firma aquí, igual que las agendadas en el módulo.
        </div>
        <div v-if="!note && defaults?.from_session" class="rounded-md border border-sky-200 bg-sky-50 px-4 py-2.5 text-sm text-sky-700" role="status">
          Prescripción, acceso y peso previo tomados de la sesión #{{ defaults.from_session }}. Revísalos antes de guardar.
        </div>

        <!-- ════ ENFERMERÍA ════ -->
        <fieldset :disabled="nursingLocked" :aria-readonly="nursingLocked" class="space-y-4">
          <legend class="sr-only">Parte de enfermería</legend>

          <Card>
            <CardContent class="space-y-4 py-4">
              <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><Scale class="h-4 w-4 text-primary" /> Acceso vascular y peso</div>
              <div class="grid gap-3 sm:grid-cols-3">
                <div class="space-y-1.5">
                  <Label>{{ label('access_type') }} <span v-if="isRequired('access_type')" class="text-rose-600">*</span></Label>
                  <Select v-model="f.access_type" aria-label="Tipo de acceso vascular">
                    <option value="">Elige…</option>
                    <option v-for="(lbl, k) in options.access" :key="k" :value="k">{{ lbl }}</option>
                  </Select>
                  <p v-if="err('access_type')" class="text-xs text-rose-600">{{ err('access_type') }}</p>
                </div>
                <div class="space-y-1.5">
                  <Label for="access_site">{{ label('access_site') }}</Label>
                  <Input id="access_site" v-model="f.access_site" maxlength="120" />
                </div>
                <div class="space-y-1.5">
                  <Label for="access_notes">{{ label('access_notes') }}</Label>
                  <Input id="access_notes" v-model="f.access_notes" maxlength="255" placeholder="Thrill, soplo, signos de infección…" />
                </div>
              </div>
              <div class="grid gap-3 sm:grid-cols-4">
                <div v-for="fl in weightFields" :key="fl.key" class="space-y-1.5">
                  <Label :for="fl.key">{{ label(fl.key) }} <span v-if="isRequired(fl.key)" class="text-rose-600">*</span></Label>
                  <div class="relative">
                    <Input :id="fl.key" v-model="f[fl.key]" type="number" inputmode="decimal" :step="fl.step" :min="range(fl.key)?.[0]" :max="range(fl.key)?.[1]" class="pr-10 font-mono tabular-nums" :invalid="!!err(fl.key)" :readonly="isFixedPrevious(fl.key)" :aria-readonly="isFixedPrevious(fl.key)" :class="isFixedPrevious(fl.key) ? 'bg-muted/50' : ''" />
                    <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-muted-foreground">{{ fl.unit }}</span>
                  </div>
                  <p v-if="isFixedPrevious(fl.key)" class="text-xs text-muted-foreground" data-testid="peso-previo-fijo">De la sesión #{{ previousWeight.study_id }}; no se edita aquí.</p>
                  <p v-if="err(fl.key)" class="text-xs text-rose-600">{{ err(fl.key) }}</p>
                </div>
              </div>
              <div class="flex flex-wrap gap-4 text-xs text-muted-foreground">
                <span>Ganancia interdialítica: <span class="font-mono font-medium tabular-nums text-foreground">{{ gain ?? '—' }} kg</span></span>
                <span>UF sugerida (pre − seco): <span class="font-mono font-medium tabular-nums text-foreground">{{ ufSuggested ?? '—' }} ml</span></span>
                <span>Peso perdido: <span class="font-mono font-medium tabular-nums text-foreground">{{ lost ?? '—' }} kg</span></span>
              </div>
              <p v-if="lost !== null && Number(lost) < 0" class="flex items-center gap-1.5 text-xs font-medium text-amber-700">
                <AlertTriangle class="h-3.5 w-3.5" /> El peso postdiálisis es mayor que el prediálisis: revisa la captura.
              </p>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-4 py-4">
              <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><Settings2 class="h-4 w-4 text-primary" /> Prescripción</div>
              <div class="grid gap-3 sm:grid-cols-4 lg:grid-cols-7">
                <div v-for="fl in prescriptionFields" :key="fl.key" class="space-y-1.5">
                  <Label :for="fl.key" class="text-xs">{{ label(fl.key) }} <span v-if="isRequired(fl.key)" class="text-rose-600">*</span></Label>
                  <Input :id="fl.key" v-model="f[fl.key]" type="number" :step="fl.step" :min="range(fl.key)?.[0]" :max="range(fl.key)?.[1]" class="font-mono tabular-nums" :invalid="!!err(fl.key)" :placeholder="fl.unit" />
                  <p v-if="err(fl.key)" class="text-xs text-rose-600">{{ err(fl.key) }}</p>
                </div>
              </div>
              <div class="grid gap-3 sm:grid-cols-3">
                <div class="space-y-1.5"><Label for="dialysate">{{ label('dialysate') }}</Label><Input id="dialysate" v-model="f.dialysate" maxlength="60" placeholder="K 2.0 / Ca 3.0" /></div>
                <div class="space-y-1.5">
                  <Label for="filter">{{ label('filter') }} <span class="text-rose-600">*</span></Label>
                  <Input id="filter" v-model="f.filter" maxlength="80" :invalid="!!err('filter')" />
                  <p v-if="err('filter')" class="text-xs text-rose-600">{{ err('filter') }}</p>
                </div>
                <div class="space-y-1.5">
                  <Label for="filter_reuse">{{ label('filter_reuse') }}</Label>
                  <Input id="filter_reuse" v-model="f.filter_reuse" type="number" min="0" max="30" class="font-mono tabular-nums" :invalid="!!err('filter_reuse')" />
                  <p v-if="err('filter_reuse')" class="text-xs text-rose-600">{{ err('filter_reuse') }}</p>
                </div>
              </div>
              <div class="grid gap-3 sm:grid-cols-4">
                <div class="space-y-1.5">
                  <Label>{{ label('anticoagulation') }} <span class="text-rose-600">*</span></Label>
                  <Select v-model="f.anticoagulation" aria-label="Anticoagulación">
                    <option value="">Elige…</option>
                    <option v-for="(lbl, k) in options.anticoagulation" :key="k" :value="k">{{ lbl }}</option>
                  </Select>
                  <p v-if="err('anticoagulation')" class="text-xs text-rose-600">{{ err('anticoagulation') }}</p>
                </div>
                <div v-for="fl in heparinFields" :key="fl.key" class="space-y-1.5">
                  <Label :for="fl.key">{{ label(fl.key) }}</Label>
                  <div class="relative">
                    <Input :id="fl.key" v-model="f[fl.key]" type="number" :min="range(fl.key)?.[0]" :max="range(fl.key)?.[1]" class="pr-12 font-mono tabular-nums" :invalid="!!err(fl.key)" :disabled="f.anticoagulation === 'sin'" />
                    <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-xs text-muted-foreground">{{ fl.unit }}</span>
                  </div>
                  <p v-if="err(fl.key)" class="text-xs text-rose-600">{{ err(fl.key) }}</p>
                </div>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-4 py-4">
              <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><HeartPulse class="h-4 w-4 text-primary" /> Signos y desarrollo de la sesión</div>
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5">
                  <Label for="started_at">{{ label('started_at') }}</Label>
                  <Input id="started_at" v-model="f.started_at" type="time" class="font-mono" :invalid="!!err('started_at')" />
                </div>
                <div class="space-y-1.5">
                  <Label for="ended_at">{{ label('ended_at') }}</Label>
                  <Input id="ended_at" v-model="f.ended_at" type="time" class="font-mono" :invalid="!!err('ended_at')" />
                  <p v-if="err('ended_at')" class="text-xs text-rose-600">{{ err('ended_at') }}</p>
                </div>
              </div>
              <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Inicio</div>
              <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                <div v-for="fl in preFields" :key="fl.key" class="space-y-1.5">
                  <Label :for="fl.key" class="text-xs">{{ label(fl.key) }} <span v-if="isRequired(fl.key)" class="text-rose-600">*</span></Label>
                  <Input :id="fl.key" v-model="f[fl.key]" type="number" :step="fl.step" :min="range(fl.key)?.[0]" :max="range(fl.key)?.[1]" class="font-mono tabular-nums" :invalid="!!err(fl.key)" :placeholder="fl.unit" />
                  <p v-if="err(fl.key)" class="text-xs text-rose-600">{{ err(fl.key) }}</p>
                </div>
              </div>

              <div class="flex items-center justify-between">
                <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Controles intradiálisis</div>
                <Button v-if="!nursingLocked" type="button" variant="ghost" size="sm" :disabled="f.intra_controls.length >= 12" @click="addControl"><Plus class="h-4 w-4" /> Control</Button>
              </div>
              <div v-if="f.intra_controls.length" class="overflow-x-auto">
                <table class="w-full text-sm">
                  <thead>
                    <tr class="text-left text-xs text-muted-foreground">
                      <th class="py-1 pr-2 font-medium">Hora</th><th class="py-1 pr-2 font-medium">TA sist.</th><th class="py-1 pr-2 font-medium">TA diast.</th>
                      <th class="py-1 pr-2 font-medium">FC</th><th class="py-1 pr-2 font-medium">QB</th><th class="py-1 pr-2 font-medium">PV</th><th class="py-1 pr-2 font-medium">Nota</th><th />
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(r, i) in f.intra_controls" :key="i" class="align-top">
                      <td class="py-1 pr-2"><Input v-model="r.hora" type="time" class="w-36 font-mono" :invalid="!!err(`intra_controls.${i}.hora`)" aria-label="Hora" /></td>
                      <td class="py-1 pr-2"><Input v-model="r.ta_sys" type="number" class="w-20 font-mono tabular-nums" :invalid="!!err(`intra_controls.${i}.ta_sys`)" aria-label="TA sistólica" /></td>
                      <td class="py-1 pr-2"><Input v-model="r.ta_dia" type="number" class="w-20 font-mono tabular-nums" :invalid="!!err(`intra_controls.${i}.ta_dia`)" aria-label="TA diastólica" /></td>
                      <td class="py-1 pr-2"><Input v-model="r.fc" type="number" class="w-20 font-mono tabular-nums" :invalid="!!err(`intra_controls.${i}.fc`)" aria-label="FC" /></td>
                      <td class="py-1 pr-2"><Input v-model="r.qb" type="number" class="w-20 font-mono tabular-nums" :invalid="!!err(`intra_controls.${i}.qb`)" aria-label="QB" /></td>
                      <td class="py-1 pr-2"><Input v-model="r.pv" type="number" class="w-20 font-mono tabular-nums" :invalid="!!err(`intra_controls.${i}.pv`)" aria-label="Presión venosa" /></td>
                      <td class="py-1 pr-2"><Input v-model="r.nota" maxlength="200" aria-label="Nota" /></td>
                      <td class="py-1"><Button v-if="!nursingLocked" type="button" variant="ghost" size="icon" aria-label="Quitar control" @click="removeControl(i)"><Trash2 class="h-4 w-4" /></Button></td>
                    </tr>
                  </tbody>
                </table>
                <p v-for="(r, i) in f.intra_controls" v-show="err(`intra_controls.${i}.hora`) || err(`intra_controls.${i}.ta_dia`)" :key="`e${i}`" class="text-xs text-rose-600">
                  {{ err(`intra_controls.${i}.hora`) || err(`intra_controls.${i}.ta_dia`) }}
                </p>
              </div>
              <p v-else class="text-xs text-muted-foreground">Sin controles registrados.</p>

              <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Final</div>
              <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                <div v-for="fl in postFields" :key="fl.key" class="space-y-1.5">
                  <Label :for="fl.key" class="text-xs">{{ label(fl.key) }} <span v-if="isRequired(fl.key)" class="text-rose-600">*</span></Label>
                  <Input :id="fl.key" v-model="f[fl.key]" type="number" :step="fl.step" :min="range(fl.key)?.[0]" :max="range(fl.key)?.[1]" class="font-mono tabular-nums" :invalid="!!err(fl.key)" :placeholder="fl.unit" />
                  <p v-if="err(fl.key)" class="text-xs text-rose-600">{{ err(fl.key) }}</p>
                </div>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardContent class="space-y-3 py-4">
              <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><ClipboardList class="h-4 w-4 text-primary" /> Incidencias y observaciones</div>
              <div class="flex flex-wrap gap-1.5" role="group" aria-label="Incidencias">
                <button
                  v-for="(lbl, k) in options.incidents"
                  :key="k"
                  type="button"
                  :aria-pressed="f.incidents.includes(k)"
                  :class="['rounded-md border px-2.5 py-1 text-xs font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-60',
                           f.incidents.includes(k) ? 'border-amber-300 bg-amber-50 text-amber-800' : 'border-border bg-card text-foreground hover:bg-muted']"
                  @click="toggleIncident(k)"
                >{{ lbl }}</button>
              </div>
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5"><Label for="incident_notes">{{ label('incident_notes') }}</Label><Textarea id="incident_notes" v-model="f.incident_notes" rows="3" /></div>
                <div class="space-y-1.5"><Label for="nursing_notes">{{ label('nursing_notes') }}</Label><Textarea id="nursing_notes" v-model="f.nursing_notes" rows="3" /></div>
              </div>
            </CardContent>
          </Card>
        </fieldset>

        <Card v-if="can.capture">
          <CardContent class="flex flex-wrap items-center justify-between gap-3 py-4">
            <div class="text-sm">
              <template v-if="note?.nurse_signed_at">
                <Lock class="mr-1 inline h-4 w-4 text-muted-foreground" /> Enfermería firmó: <span class="font-medium text-foreground">{{ note.nurse_signed_by }}</span>, {{ fmtDateTime(note.nurse_signed_at) }}
              </template>
              <template v-else-if="readOnlyRole"><span class="text-muted-foreground">Enfermería aún no firma.</span></template>
              <template v-else-if="missing.length">
                <span class="text-muted-foreground">Para firmar falta: {{ missing.join(', ') }}.</span>
              </template>
              <template v-else><span class="text-muted-foreground">Lista para la firma de enfermería.</span></template>
            </div>
            <div v-if="!nursingLocked" class="flex flex-wrap gap-2">
              <Button variant="secondary" size="sm" :disabled="busy" @click="saveNursing()"><Save class="h-4 w-4" /> Guardar</Button>
              <Button v-if="can.sign_nurse" size="sm" :disabled="busy || missing.length > 0" @click="signNurse"><PenLine class="h-4 w-4" /> Guardar y firmar (enfermería)</Button>
            </div>
          </CardContent>
        </Card>

        <!-- ════ MÉDICO ════ -->
        <Card>
          <CardContent class="space-y-3 py-4">
            <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><Stethoscope class="h-4 w-4 text-primary" /> Evolución médica</div>
            <fieldset :disabled="medicalLocked" :aria-readonly="medicalLocked" class="space-y-3">
              <legend class="sr-only">Parte médica</legend>
              <div class="space-y-1.5"><Label for="medical_evolution">{{ label('medical_evolution') }}</Label><Textarea id="medical_evolution" v-model="f.medical_evolution" rows="4" /></div>
              <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1.5"><Label for="medical_plan">{{ label('medical_plan') }}</Label><Textarea id="medical_plan" v-model="f.medical_plan" rows="3" /></div>
                <div class="space-y-1.5"><Label for="prognosis">{{ label('prognosis') }}</Label><Input id="prognosis" v-model="f.prognosis" maxlength="255" /></div>
              </div>
            </fieldset>
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-border pt-3">
              <div class="text-sm">
                <template v-if="note?.physician_signed_at">
                  <Lock class="mr-1 inline h-4 w-4 text-muted-foreground" /> Nota cerrada por <span class="font-medium text-foreground">{{ note.physician_signed_by }}</span>, {{ fmtDateTime(note.physician_signed_at) }} · Sellada e inmutable
                </template>
                <span v-else-if="!note?.nurse_signed_at" class="text-muted-foreground">La firma médica va después de la de enfermería.</span>
              </div>
              <div v-if="!medicalLocked && can.capture" class="flex flex-wrap gap-2">
                <Button variant="secondary" size="sm" :disabled="busy" @click="saveMedical()"><Save class="h-4 w-4" /> Guardar</Button>
                <Button size="sm" :disabled="busy || !note?.nurse_signed_at || !String(f.medical_evolution ?? '').trim()" @click="signPhysician"><PenLine class="h-4 w-4" /> Guardar, firmar y cerrar</Button>
              </div>
            </div>
          </CardContent>
        </Card>

        <!-- Corrección y versiones -->
        <Card v-if="note && (versions.length > 1 || note.state !== 'borrador')">
          <CardContent class="space-y-3 py-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><History class="h-4 w-4 text-primary" /> Versiones</div>
              <Button v-if="can.capture && note.state !== 'borrador' && (can.nursing || can.medical) && !correcting" variant="secondary" size="sm" @click="correcting = true">Corregir (nueva versión)</Button>
            </div>
            <form v-if="correcting" class="flex flex-wrap items-end gap-2" @submit.prevent="correct">
              <div class="min-w-64 flex-1 space-y-1.5">
                <Label for="corr">Motivo de la corrección</Label>
                <Input id="corr" v-model="correctionReason" maxlength="255" :invalid="!!err('reason')" />
              </div>
              <Button type="button" variant="ghost" size="sm" @click="correcting = false">Cancelar</Button>
              <Button type="submit" size="sm" :disabled="busy || !correctionReason.trim()">Crear versión {{ note.version + 1 }}</Button>
              <p class="w-full text-xs text-muted-foreground">La versión firmada se conserva tal cual en el historial; la nueva nace sin firmas.</p>
            </form>
            <div v-for="v in versions" :key="v.id" class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-border px-3 py-2 text-sm">
              <span>
                <span class="font-mono tabular-nums">v{{ v.version }}</span> · {{ v.state }}<span v-if="v.current" class="text-xs text-muted-foreground"> (vigente)</span>
                <span v-if="v.nurse" class="text-xs text-muted-foreground"> · enfermería: {{ v.nurse }}</span>
                <span v-if="v.physician" class="text-xs text-muted-foreground"> · médico: {{ v.physician }}</span>
                <span v-if="v.correction_reason" class="block text-xs text-muted-foreground">Corrección: {{ v.correction_reason }}</span>
              </span>
              <Button variant="ghost" size="sm" @click="openPdf(v.version)"><Printer class="h-4 w-4" /> PDF</Button>
            </div>
          </CardContent>
        </Card>
      </template>

      <!-- Sesiones anteriores del paciente -->
      <Card v-if="history.length">
        <CardContent class="space-y-2 py-4">
          <div class="flex items-center gap-2 text-sm font-semibold text-foreground"><History class="h-4 w-4 text-primary" /> Sesiones anteriores</div>
          <a
            v-for="h in history"
            :key="h.study_id"
            :href="`/hemodialisis/sesion/${h.study_id}`"
            :class="['block rounded-md border border-border px-3 py-2 text-sm transition-colors duration-150 hover:bg-muted', h.cancelled ? 'opacity-60' : '']"
          >
            <span class="flex flex-wrap items-center justify-between gap-2">
              <span class="font-mono tabular-nums text-foreground">{{ fmtDateTime(h.date) }}<span class="font-sans text-xs text-muted-foreground"><template v-if="h.station"> · {{ h.station }}</template> · {{ h.status_label }}</span></span>
              <Badge v-if="h.note_state" :tone="noteTone(h.note_state)">{{ h.note_label }}</Badge>
            </span>
            <span v-if="h.summary" class="mt-1 block font-mono text-xs tabular-nums text-muted-foreground">{{ h.summary }}</span>
            <span v-else-if="h.legacy_excerpt" class="mt-1 line-clamp-2 block whitespace-pre-line text-xs text-muted-foreground">{{ h.legacy_excerpt }}</span>
          </a>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
