<script setup>
// Unificar expedientes duplicados (desde el Expediente). Tres partes desplazables:
// expediente actual · candidatos con puntaje y razones · resumen de lo que se moverá.
// Unificar deja al absorbido como ALIAS (nada se borra) y se puede revertir.
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { GitMerge, Search, Loader2, ArrowRight, AlertTriangle, ScanLine } from 'lucide-vue-next';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import MatchScore from '@/Components/Patients/MatchScore.vue';
import { requestJson } from '@/lib/http';

const props = defineProps({
  open: { type: Boolean, default: false },
  patient: { type: Object, required: true },
  // Pareja ya elegida (se busca por número al abrir); null = el personal la busca.
  candidateId: { type: Number, default: null },
});
const emit = defineEmits(['update:open']);

const loading = ref(false);
const loadError = ref('');
const current = ref(null);
const candidates = ref([]);
const lookup = ref(null);
const number = ref('');

const selectedId = ref(null);
const keep = ref('current'); // current | candidate
const preview = ref(null);
const previewLoading = ref(false);
const previewError = ref('');

const reason = ref('');
const confirmed = ref(false);
const errors = ref({});
const submitting = ref(false);

const fmtDate = (d) => (d ? new Date(`${String(d).substring(0, 10)}T00:00:00`).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' }) : 's/f');

async function getJson(url) {
  const res = await requestJson(url);
  if (!res.ok) throw new Error(res.message);
  return res.data;
}

async function load(withNumber = null) {
  loading.value = true;
  loadError.value = '';
  try {
    const qs = withNumber ? `?expediente=${encodeURIComponent(withNumber)}` : '';
    const data = await getJson(`/patients/${props.patient.id}/merge${qs}`);
    current.value = data.patient;
    candidates.value = data.candidates;
    lookup.value = data.lookup;
    if (data.lookup?.candidate) selectedId.value = data.lookup.candidate.id;
  } catch (e) {
    loadError.value = e.message;
  } finally {
    loading.value = false;
  }
}

function reset() {
  current.value = null; candidates.value = []; lookup.value = null; number.value = '';
  selectedId.value = null; keep.value = 'current'; preview.value = null; previewError.value = '';
  reason.value = ''; confirmed.value = false; errors.value = {};
}

watch(() => props.open, (open) => { if (open) { reset(); load(props.candidateId); } });

// Lista visible: el buscado por número (si no estaba) + los candidatos por puntaje.
const allCandidates = computed(() => {
  const list = [...candidates.value];
  const extra = lookup.value?.candidate;
  if (extra && !list.some((c) => c.id === extra.id)) list.unshift({ ...extra, by_number: true });
  return list;
});
const selected = computed(() => allCandidates.value.find((c) => c.id === selectedId.value) ?? null);

const source = computed(() => (keep.value === 'current' ? selected.value : current.value));
const target = computed(() => (keep.value === 'current' ? current.value : selected.value));

async function loadPreview() {
  preview.value = null;
  previewError.value = '';
  if (!selected.value) return;
  previewLoading.value = true;
  try {
    preview.value = await getJson(`/patients/${props.patient.id}/merge/${selected.value.id}/preview?keep=${keep.value}`);
  } catch (e) {
    previewError.value = e.message;
  } finally {
    previewLoading.value = false;
  }
}
watch([selectedId, keep], loadPreview);

function searchNumber() {
  const n = number.value.replace(/\D/g, '');
  if (n) load(n);
}

const canSubmit = computed(() => selected.value && preview.value && reason.value.trim().length >= 10 && confirmed.value && !submitting.value);

function submit() {
  if (!canSubmit.value) return;
  submitting.value = true;
  errors.value = {};
  router.post(`/patients/${props.patient.id}/merge`, {
    candidate_id: selected.value.id,
    keep: keep.value,
    reason: reason.value.trim(),
  }, {
    preserveScroll: true,
    onSuccess: () => emit('update:open', false),
    onError: (e) => { errors.value = e || {}; },
    onFinish: () => { submitting.value = false; },
  });
}
</script>

<template>
  <Dialog
    :open="open"
    variant="modal"
    title="Unificar expedientes"
    description="Elige el expediente duplicado, revisa lo que se moverá y confirma con un motivo."
    content-class="max-w-6xl"
    @update:open="emit('update:open', $event)"
  >
    <div class="flex max-h-[92vh] flex-col">
      <!-- Cabecera -->
      <div class="shrink-0 border-b border-border px-6 py-4 pr-14">
        <h2 class="flex items-center gap-2 text-base font-semibold text-foreground">
          <GitMerge class="h-4 w-4 text-primary" /> Unificar expedientes
        </h2>
        <p class="mt-1 text-sm text-muted-foreground">
          El expediente absorbido queda como alias del que se conserva. No se borra nada y se puede revertir.
        </p>
      </div>

      <div v-if="loadError" class="m-6 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{{ loadError }}</div>

      <!-- Cuerpo: tres partes desplazables -->
      <div v-else class="grid min-h-0 flex-1 grid-cols-1 overflow-y-auto lg:grid-cols-3 lg:grid-rows-1 lg:overflow-hidden">
        <!-- 1. Expediente actual -->
        <section class="min-h-0 border-b border-border p-5 lg:overflow-y-auto lg:border-b-0 lg:border-r">
          <h3 class="mb-3 text-xs font-medium uppercase tracking-wide text-muted-foreground">Expediente actual</h3>
          <div v-if="current" class="space-y-3">
            <div>
              <p class="text-sm font-semibold text-foreground">{{ current.full_name }}</p>
              <p class="text-xs text-muted-foreground">Expediente <span class="font-mono tabular-nums">#{{ current.id }}</span></p>
            </div>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
              <dt class="text-muted-foreground">Nacimiento</dt><dd class="font-mono tabular-nums">{{ fmtDate(current.birth_date) }}</dd>
              <dt class="text-muted-foreground">Teléfono</dt><dd class="font-mono tabular-nums">{{ current.phone_primary || '—' }}</dd>
              <dt v-if="current.phone_secondary" class="text-muted-foreground">Tel. 2</dt><dd v-if="current.phone_secondary" class="font-mono tabular-nums">{{ current.phone_secondary }}</dd>
              <dt class="text-muted-foreground">Correo</dt><dd class="truncate">{{ current.email || '—' }}</dd>
              <dt class="text-muted-foreground">CURP</dt><dd class="font-mono">{{ current.curp || '—' }}</dd>
              <dt class="text-muted-foreground">Estudios</dt><dd class="font-mono tabular-nums">{{ current.studies_count }}</dd>
              <dt class="text-muted-foreground">Alta</dt>
              <dd>
                <span class="font-mono tabular-nums">{{ fmtDate(current.created_at) }}</span>
              </dd>
            </dl>
          </div>
          <div v-else-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Cargando…</div>
        </section>

        <!-- 2. Candidatos -->
        <section class="min-h-0 border-b border-border p-5 lg:overflow-y-auto lg:border-b-0 lg:border-r">
          <h3 class="mb-3 text-xs font-medium uppercase tracking-wide text-muted-foreground">Candidatos</h3>
          <form class="mb-3 flex gap-2" @submit.prevent="searchNumber">
            <Input v-model="number" inputmode="numeric" placeholder="Buscar por número de expediente" aria-label="Número de expediente" />
            <Button type="submit" variant="secondary" size="icon" :disabled="loading" aria-label="Buscar"><Search class="h-4 w-4" /></Button>
          </form>
          <p v-if="lookup?.message" class="mb-3 rounded-md border border-border bg-muted/50 px-3 py-2 text-xs text-muted-foreground">{{ lookup.message }}</p>
          <p v-if="lookup?.alias_of" class="mb-3 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800">
            El #{{ lookup.alias_of }} ya es alias; se propone su expediente vigente.
          </p>

          <div v-if="loading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Buscando candidatos…</div>
          <ul v-else class="space-y-2">
            <li v-for="c in allCandidates" :key="c.id">
              <button
                type="button"
                class="w-full rounded-md border p-3 text-left transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                :class="selectedId === c.id ? 'border-primary bg-primary/5' : 'border-border bg-card hover:bg-muted/60'"
                :aria-pressed="selectedId === c.id"
                @click="selectedId = c.id"
              >
                <div class="flex items-start justify-between gap-2">
                  <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-foreground">{{ c.full_name }}</p>
                    <p class="text-xs text-muted-foreground">
                      <span class="font-mono tabular-nums">#{{ c.id }}</span>
                      · <span class="font-mono tabular-nums">{{ fmtDate(c.birth_date) }}</span>
                      · <span class="font-mono tabular-nums">{{ c.phone_primary || '—' }}</span>
                      · {{ c.studies_count }} estudio(s)
                    </p>
                  </div>
                  <MatchScore :score="c.score" :level="c.level" />
                </div>
                <ul class="mt-2 flex flex-wrap gap-1">
                  <li v-if="c.by_number" class="rounded-md bg-sky-50 px-2 py-0.5 text-[11px] text-sky-700">Buscado por número</li>
                  <li v-for="r in c.reasons" :key="r.key" class="rounded-md bg-muted px-2 py-0.5 text-[11px] text-muted-foreground">
                    <span class="font-mono tabular-nums">+{{ r.points }}</span> {{ r.label }}
                  </li>
                  <li v-if="!c.reasons.length" class="text-[11px] text-muted-foreground">Sin coincidencias por datos.</li>
                </ul>
              </button>
            </li>
            <li v-if="!allCandidates.length" class="rounded-md border border-dashed border-border px-3 py-6 text-center text-xs text-muted-foreground">
              No hay candidatos con puntaje suficiente. Si conoces el número del otro expediente, búscalo arriba.
            </li>
          </ul>
        </section>

        <!-- 3. Resumen -->
        <section class="min-h-0 p-5 lg:overflow-y-auto">
          <h3 class="mb-3 text-xs font-medium uppercase tracking-wide text-muted-foreground">Resumen</h3>
          <p v-if="!selected" class="text-sm text-muted-foreground">Elige un candidato para ver qué se moverá.</p>

          <div v-else class="space-y-4">
            <!-- Cuál se conserva -->
            <div class="space-y-1.5">
              <Label class="text-xs">¿Qué expediente se conserva?</Label>
              <div class="grid grid-cols-2 gap-2">
                <button
                  v-for="opt in [{ v: 'current', p: current, t: 'Actual' }, { v: 'candidate', p: selected, t: 'Candidato' }]"
                  :key="opt.v"
                  type="button"
                  class="rounded-md border px-3 py-2 text-left text-xs transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                  :class="keep === opt.v ? 'border-primary bg-primary/5 text-foreground' : 'border-border text-muted-foreground hover:bg-muted/60'"
                  :aria-pressed="keep === opt.v"
                  @click="keep = opt.v"
                >
                  <span class="block font-medium">{{ opt.t }} <span class="font-mono tabular-nums">#{{ opt.p?.id }}</span></span>
                  <span class="block truncate">{{ opt.p?.full_name }}</span>
                </button>
              </div>
            </div>

            <div v-if="source && target" class="flex items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm">
              <span class="font-mono tabular-nums">#{{ source.id }}</span>
              <ArrowRight class="h-4 w-4 text-muted-foreground" />
              <span class="font-mono tabular-nums">#{{ target.id }}</span>
              <span class="text-xs text-muted-foreground">· el #{{ source.id }} quedará como alias</span>
            </div>

            <div v-if="previewLoading" class="flex items-center gap-2 text-sm text-muted-foreground"><Loader2 class="h-4 w-4 animate-spin" /> Calculando…</div>
            <p v-else-if="previewError" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ previewError }}</p>

            <template v-else-if="preview">
              <div>
                <p class="mb-1 text-xs font-medium text-muted-foreground">Se mueve al expediente final</p>
                <ul class="divide-y divide-border rounded-md border border-border text-sm">
                  <li v-for="m in preview.moves" :key="m.table" class="flex items-center justify-between px-3 py-1.5">
                    <span>{{ m.label }}</span><span class="font-mono tabular-nums">{{ m.count }}</span>
                  </li>
                  <li v-if="!preview.moves.length" class="px-3 py-2 text-xs text-muted-foreground">El expediente absorbido no tiene registros propios.</li>
                </ul>
              </div>
              <div v-if="preview.derived.length">
                <p class="mb-1 text-xs font-medium text-muted-foreground">Viajan con sus estudios (sin cambios)</p>
                <ul class="divide-y divide-border rounded-md border border-border text-sm">
                  <li v-for="d in preview.derived" :key="d.table" class="flex items-center justify-between px-3 py-1.5">
                    <span>{{ d.label }}</span><span class="font-mono tabular-nums">{{ d.count }}</span>
                  </li>
                </ul>
              </div>
              <p v-if="preview.pacs" class="flex items-start gap-2 rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-800">
                <ScanLine class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                {{ preview.pacs }} estudio(s) con imágenes entran a la cola de reubicación del PACS (pendiente). Los UID DICOM no cambian.
              </p>
              <p v-for="(w, i) in preview.warnings" :key="i" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" /> {{ w }}
              </p>
              <p class="text-xs text-muted-foreground">
                Los datos generales del alias (teléfonos, correo, dirección) no se copian: quedan en su ficha y en la bitácora.
                Los documentos finalizados no cambian de contenido, solo de expediente.
              </p>

              <div class="space-y-1.5">
                <Label for="merge-reason" class="text-xs">Motivo (obligatorio)</Label>
                <Textarea id="merge-reason" v-model="reason" rows="3" placeholder="Ej. Registro duplicado en recepción: misma persona con el nombre capturado en otro orden." />
                <p v-if="errors.reason" class="text-xs text-rose-600">{{ errors.reason }}</p>
                <p v-if="errors.candidate_id" class="text-xs text-rose-600">{{ errors.candidate_id }}</p>
              </div>
              <label class="flex items-start gap-2 text-sm text-foreground">
                <input v-model="confirmed" type="checkbox" class="mt-0.5 h-4 w-4 cursor-pointer accent-[var(--primary)]" />
                Entiendo que el #{{ source?.id }} quedará como alias del #{{ target?.id }}. Queda en la bitácora y se puede revertir.
              </label>
            </template>
          </div>
        </section>
      </div>

      <!-- Pie -->
      <div class="flex shrink-0 items-center justify-end gap-2 border-t border-border px-6 py-4">
        <Button type="button" variant="secondary" @click="emit('update:open', false)">Cancelar</Button>
        <Button type="button" variant="primary" :disabled="!canSubmit" @click="submit">
          <Loader2 v-if="submitting" class="h-4 w-4 animate-spin" />
          <GitMerge v-else class="h-4 w-4" />
          Unificar expedientes
        </Button>
      </div>
    </div>
  </Dialog>
</template>
