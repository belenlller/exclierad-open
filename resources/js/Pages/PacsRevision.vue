<script setup>
import { reactive, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { ScanSearch, Check, Search, ImageOff, Ban, RotateCcw, ArrowRightLeft, ExternalLink, CheckCircle2, AlertCircle } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';

// Bandeja de ligado PACS: lo que el emparejamiento automático no ligó con seguridad. Se muestra la foto
// DICOM (lo que tecleó la modalidad) frente a los estudios candidatos del sistema; el personal confirma,
// reasigna a otro folio, descarta o devuelve la decisión al comando. Todo queda en bitácora.
const props = defineProps({
  state: String,
  search: String,
  counts: Object,
  items: { type: Array, default: () => [] },
  pagination: Object,
});

const page = usePage();
const tabs = [
  { key: 'review', label: 'Por revisar' },
  { key: 'unmatched', label: 'Sin coincidencia' },
  { key: 'linked', label: 'Ligados' },
  { key: 'ignored', label: 'Descartados' },
];
const matchLabel = {
  patient_id: 'Número de expediente', name_dob: 'Nombre y fecha de nacimiento', name_date: 'Nombre y fecha del estudio', manual: 'A mano',
};

const q = ref(props.search || '');
const picks = reactive({}); // id → [study ids] marcados
const folio = reactive({}); // id → folio tecleado
const preview = reactive({}); // id → vista previa del folio (o error)
const reason = reactive({}); // id → motivo de descarte
const broken = reactive({}); // id → la miniatura no cargó
const discarding = ref(null);
const busy = ref(null);

props.items.forEach((it) => { picks[it.id] = it.candidates.length === 1 ? [it.candidates[0].id] : []; });

function go(params) {
  router.get('/imagenes/revision', { estado: props.state, q: q.value || undefined, ...params }, { preserveScroll: false });
}

function fmtDate(d) {
  if (!d) return '—';
  const [y, m, day] = d.split('-').map(Number);
  return new Date(y, m - 1, day).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
}

function post(item, action, data) {
  busy.value = item.id;
  router.post(`/imagenes/revision/${item.id}/${action}`, data, {
    preserveScroll: true,
    onFinish: () => { busy.value = null; },
    onSuccess: () => { discarding.value = null; },
  });
}

async function lookup(item) {
  const id = String(folio[item.id] || '').trim();
  preview[item.id] = null;
  if (!/^\d+$/.test(id)) return;
  const res = await fetch(`/imagenes/revision/folio/${id}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
  preview[item.id] = res.ok ? await res.json() : { error: 'No existe ese folio.' };
}

const sameDay = (item, s) => s.date === item.dicom.study_date;
</script>

<template>
  <Head title="Ligado PACS" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><ScanSearch class="h-5 w-5" /> Ligado PACS</h1>
          <p class="text-sm text-muted-foreground">Estudios de Orthanc que el emparejamiento automático no pudo ligar con seguridad.</p>
        </div>
        <form class="flex items-center gap-2" @submit.prevent="go({ page: 1 })">
          <Input v-model="q" placeholder="Expediente del DICOM, folio o UID" class="w-72 font-mono" />
          <Button type="submit" size="sm" variant="secondary"><Search class="h-4 w-4" /> Buscar</Button>
        </form>
      </div>

      <div v-if="page.props.flash?.success || page.props.successMessage" class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm text-emerald-700">
        <CheckCircle2 class="h-4 w-4" /> {{ page.props.flash?.success || page.props.successMessage }}
      </div>
      <div v-if="Object.keys(page.props.errors || {}).length" class="flex items-center gap-2 rounded-md border border-rose-200 bg-rose-50 px-4 py-2 text-sm text-rose-700">
        <AlertCircle class="h-4 w-4" /> {{ Object.values(page.props.errors)[0] }}
      </div>

      <div class="flex flex-wrap gap-1 border-b border-border">
        <button
          v-for="t in tabs" :key="t.key" type="button"
          :class="['-mb-px border-b-2 px-3 py-2 text-sm transition-colors duration-150', state === t.key ? 'border-primary font-medium text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground']"
          @click="router.get('/imagenes/revision', { estado: t.key })"
        >
          {{ t.label }} <span class="ml-1 font-mono text-xs tabular-nums">{{ counts[t.key] ?? 0 }}</span>
        </button>
      </div>

      <p v-if="!items.length" class="rounded-md border border-dashed border-border px-4 py-12 text-center text-sm text-muted-foreground">
        Nada en esta bandeja.
      </p>

      <Card v-for="item in items" :key="item.id">
        <CardContent class="grid gap-4 lg:grid-cols-[112px_minmax(0,1fr)_minmax(0,1.3fr)]">
          <!-- Miniatura -->
          <div class="h-28 w-28 overflow-hidden rounded-md bg-slate-950">
            <img v-if="item.thumb_url && !broken[item.id]" :src="item.thumb_url" alt="" loading="lazy" class="h-full w-full object-contain" @error="broken[item.id] = true" />
            <span v-else class="flex h-full w-full items-center justify-center text-slate-500"><ImageOff class="h-6 w-6" /></span>
          </div>

          <!-- Lo que dice el DICOM -->
          <div class="min-w-0 space-y-1 text-sm">
            <p class="text-xs font-medium uppercase tracking-wide text-muted-foreground">DICOM (modalidad)</p>
            <p class="truncate font-medium text-foreground">{{ item.dicom.patient_name || 'Sin nombre' }}</p>
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-xs">
              <dt class="text-muted-foreground">Expediente</dt><dd class="font-mono tabular-nums">{{ item.dicom.patient_id || '—' }}</dd>
              <dt class="text-muted-foreground">Nacimiento</dt><dd class="font-mono tabular-nums">{{ fmtDate(item.dicom.birth_date) }}</dd>
              <dt class="text-muted-foreground">Estudio</dt><dd class="font-mono tabular-nums">{{ fmtDate(item.dicom.study_date) }}</dd>
              <dt class="text-muted-foreground">Contenido</dt>
              <dd>{{ item.dicom.modalities.join(' / ') || '—' }} · <span class="font-mono tabular-nums">{{ item.dicom.instances }}</span> img</dd>
            </dl>
            <p v-if="item.dicom.description" class="truncate text-xs text-muted-foreground">{{ item.dicom.description }}</p>
            <p class="pt-1 text-xs text-amber-700">{{ item.note }}</p>
            <p v-if="item.device || item.site_code" class="text-xs text-muted-foreground">
              <span v-if="item.site_code" class="font-mono">{{ item.site_code }}</span>
              <span v-if="item.site_code && item.device"> · </span>
              <span v-if="item.device">Equipo: {{ item.device }}</span>
            </p>
            <p v-if="item.reviewed" class="text-xs text-muted-foreground">Decidió {{ item.reviewed.by || '—' }}</p>
          </div>

          <!-- Decisión -->
          <div class="min-w-0 space-y-3">
            <div v-if="item.linked.length">
              <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">
                Ligado a <span v-if="item.matched_by" class="normal-case">({{ matchLabel[item.matched_by] || item.matched_by }})</span>
              </p>
              <div v-for="s in item.linked" :key="s.id" class="flex items-center justify-between gap-2 rounded-md border border-border px-2.5 py-1.5 text-xs">
                <span class="min-w-0 truncate">
                  <span class="font-medium text-foreground">{{ s.patient?.full_name }}</span>
                  · Exp. <span class="font-mono tabular-nums">#{{ s.patient?.id }}</span>
                  · Folio <span class="font-mono tabular-nums">#{{ s.id }}</span> · {{ s.types }} · <span class="font-mono tabular-nums">{{ fmtDate(s.date) }}</span>
                </span>
                <a :href="`/imagenes/estudios/${s.id}/ver`" target="_blank" rel="noopener" class="shrink-0 text-primary hover:underline"><ExternalLink class="h-3.5 w-3.5" /></a>
              </div>
            </div>

            <div v-if="item.candidates.length && state !== 'linked'">
              <p class="mb-1 text-xs font-medium uppercase tracking-wide text-muted-foreground">Candidatos en el sistema</p>
              <label
                v-for="s in item.candidates" :key="s.id"
                class="flex cursor-pointer items-start gap-2 rounded-md border border-border px-2.5 py-1.5 text-xs hover:bg-muted"
              >
                <input v-model="picks[item.id]" type="checkbox" :value="s.id" class="mt-0.5 h-3.5 w-3.5 accent-teal-600" />
                <span class="min-w-0">
                  <span class="font-medium text-foreground">{{ s.patient?.full_name }}</span>
                  · Exp. <span class="font-mono tabular-nums">#{{ s.patient?.id }}</span>
                  · Nac. <span class="font-mono tabular-nums">{{ fmtDate(s.patient?.birth_date) }}</span>
                  <span class="block text-muted-foreground">
                    Folio <span class="font-mono tabular-nums">#{{ s.id }}</span> · {{ s.types || 'Sin servicio' }} ·
                    <span class="font-mono tabular-nums" :class="sameDay(item, s) ? '' : 'text-amber-700'">{{ fmtDate(s.date) }}</span> · {{ s.status }}
                  </span>
                </span>
              </label>
              <Button class="mt-2" size="sm" :disabled="busy === item.id || !(picks[item.id] || []).length" @click="post(item, 'confirmar', { study_ids: picks[item.id] })">
                <Check class="h-4 w-4" /> Confirmar ligado
              </Button>
            </div>

            <!-- Reasignar a otro folio -->
            <div class="flex flex-wrap items-center gap-2">
              <Input v-model="folio[item.id]" placeholder="Folio" class="h-8 w-28 font-mono" inputmode="numeric" @keyup.enter="lookup(item)" @blur="lookup(item)" />
              <Button size="sm" variant="secondary" :disabled="busy === item.id || !preview[item.id] || preview[item.id].error" @click="post(item, 'reasignar', { study_id: Number(folio[item.id]) })">
                <ArrowRightLeft class="h-4 w-4" /> Reasignar
              </Button>
              <span v-if="preview[item.id]?.error" class="text-xs text-rose-700">{{ preview[item.id].error }}</span>
              <span v-else-if="preview[item.id]" class="min-w-0 truncate text-xs text-muted-foreground">
                {{ preview[item.id].patient?.full_name }} · Exp. #{{ preview[item.id].patient?.id }} · {{ preview[item.id].types }} · {{ fmtDate(preview[item.id].date) }}
              </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
              <template v-if="discarding === item.id">
                <Input v-model="reason[item.id]" placeholder="Motivo (prueba, fantoma, otro centro…)" class="h-8 w-64" />
                <Button size="sm" variant="destructive" :disabled="busy === item.id || (reason[item.id] || '').trim().length < 3" @click="post(item, 'descartar', { motivo: reason[item.id] })">
                  <Ban class="h-4 w-4" /> Descartar
                </Button>
                <Button size="sm" variant="ghost" @click="discarding = null">Cancelar</Button>
              </template>
              <template v-else>
                <Button v-if="state !== 'ignored'" size="sm" variant="ghost" @click="discarding = item.id"><Ban class="h-4 w-4" /> No es de ningún estudio</Button>
                <Button v-if="item.reviewed" size="sm" variant="ghost" :disabled="busy === item.id" @click="post(item, 'reabrir', {})">
                  <RotateCcw class="h-4 w-4" /> Volver a automático
                </Button>
              </template>
            </div>
          </div>
        </CardContent>
      </Card>

      <div v-if="pagination && pagination.last > 1" class="flex items-center justify-between text-sm text-muted-foreground">
        <span><span class="font-mono tabular-nums">{{ pagination.total }}</span> en total</span>
        <div class="flex items-center gap-2">
          <Button size="sm" variant="secondary" :disabled="pagination.current <= 1" @click="go({ page: pagination.current - 1 })">Anterior</Button>
          <span class="font-mono tabular-nums">{{ pagination.current }} / {{ pagination.last }}</span>
          <Button size="sm" variant="secondary" :disabled="pagination.current >= pagination.last" @click="go({ page: pagination.current + 1 })">Siguiente</Button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
