<script setup>
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { ArrowLeft, Columns2, ExternalLink, ImageOff, Images, AlertTriangle, CheckCircle2, Disc3, FileUp, FileText } from 'lucide-vue-next';
import { requestJson } from '@/lib/http';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import CollabButton from '@/Components/Colaboracion/CollabButton.vue';

// Expediente radiológico (personal): un estudio del PACS por tarjeta con su miniatura real, de lo más
// reciente a lo más viejo. Clic abre el visor; con casillas se comparan 2 o más en el mismo OHIF.
// Cada apertura pasa por el servidor (bitácora) y el visor lee por el proxy DICOMweb de la app.
const props = defineProps({
  patient: Object,
  entries: { type: Array, default: () => [] },
  highlightStudyId: { type: Number, default: null },
  maxCompare: { type: Number, default: 4 },
  canReview: Boolean,
  // Medios: 0 = sin grabado de discos en esta vista (la del médico referente no lo manda).
  maxDisc: { type: Number, default: 0 },
  pacsWritable: Boolean,
  // Médico referente (numerales 14 y 66): su comparativo pasa por /referente/imagenes y vuelve a Procedimientos.
  compareBase: { type: String, default: null },
  backUrl: { type: String, default: null },
});

const selected = ref([]);
const brokenThumbs = ref({});

const isHighlighted = (e) => props.highlightStudyId && e.studies.some((s) => s.id === props.highlightStudyId);
// El estudio desde el que se llegó va primero, ya seleccionado: compararlo con un previo es un clic.
const ordered = computed(() => [...props.entries].sort((a, b) => Number(isHighlighted(b)) - Number(isHighlighted(a))));
if (props.highlightStudyId) {
  const first = props.entries.find(isHighlighted);
  if (first) selected.value = [first.uid];
}

function toggle(uid) {
  const i = selected.value.indexOf(uid);
  if (i >= 0) selected.value.splice(i, 1);
  else if (selected.value.length < Math.max(props.maxCompare, props.maxDisc)) selected.value.push(uid);
}

// Medios: grabar disco con los estudios elegidos (cédula 47-53) y enviar al PACS el informe aprobado (52) o un
// documento, imagen o video del estudio (5). Mensaje de resultado en la barra.
const notice = ref({ tone: '', text: '' });
const burning = ref(false);
async function burnDisc() {
  burning.value = true;
  const res = await requestJson('/medios/discos', { method: 'POST', body: { patient_id: props.patient.id, uids: selected.value } });
  burning.value = false;
  notice.value = res.ok
    ? { tone: 'ok', text: `Disco #${res.data.job.id} en cola. Síguelo en Discos DICOM.` }
    : { tone: 'error', text: res.message };
}
async function reportToPacs(studyId) {
  const res = await requestJson(`/medios/estudios/${studyId}/informe-pacs`, { method: 'POST' });
  notice.value = res.ok ? { tone: 'ok', text: `Informe del folio #${studyId} enviado al PACS.` } : { tone: 'error', text: res.message };
}
const uploadFor = ref(null);
const fileInput = ref(null);
function pickObject(studyId) {
  uploadFor.value = studyId;
  fileInput.value?.click();
}
async function uploadObject(e) {
  const file = e.target.files?.[0];
  e.target.value = '';
  if (!file || !uploadFor.value) return;
  const fd = new FormData();
  fd.append('file', file);
  fd.append('title', file.name.replace(/\.[^.]+$/, '').slice(0, 64));
  notice.value = { tone: '', text: 'Enviando al PACS…' };
  const res = await requestJson(`/medios/estudios/${uploadFor.value}/objeto`, { method: 'POST', body: fd });
  notice.value = res.ok ? { tone: 'ok', text: `«${file.name}» quedó en el PACS como objeto DICOM.` } : { tone: 'error', text: res.message };
}

const openUrl = (uids) => `${props.compareBase ?? `/imagenes/expediente/${props.patient.id}/abrir`}?uids=${encodeURIComponent(uids.join(','))}`;

function fmtDate(d) {
  if (!d) return '—';
  const [y, m, day] = d.split('-').map(Number);
  return new Date(y, m - 1, day).toLocaleDateString('es-MX', { day: '2-digit', month: 'short', year: 'numeric' });
}

function goBack() {
  if (window.history.length > 1) window.history.back();
  else router.get(props.backUrl ?? '/interpretations');
}

const matchLabel = { name_dob: 'Por nombre y fecha de nacimiento', name_date: 'Por nombre y fecha', manual: 'Ligado a mano' };
</script>

<template>
  <Head title="Expediente radiológico" />
  <AppLayout>
    <div class="mx-auto max-w-[1280px] space-y-5 pb-24">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <Button variant="secondary" size="sm" @click="goBack">
          <ArrowLeft class="h-4 w-4" /> Volver
        </Button>
        <span class="text-xs text-muted-foreground">Expediente radiológico · acceso registrado en bitácora</span>
      </div>

      <Card>
        <CardContent class="flex flex-wrap items-center justify-between gap-4">
          <div>
            <h1 class="text-xl font-semibold text-foreground">{{ patient.full_name }}</h1>
            <p class="text-sm text-muted-foreground">
              Expediente <span class="font-mono tabular-nums">#{{ patient.id }}</span>
              <template v-if="patient.age != null"> · {{ patient.age }} años</template>
              <template v-if="patient.gender"> · {{ patient.gender }}</template>
              <template v-if="patient.birth_date && patient.birth_date !== '1900-01-01'">
                · <span class="font-mono tabular-nums">{{ fmtDate(patient.birth_date) }}</span>
              </template>
            </p>
          </div>
          <div class="flex items-center gap-2 text-sm text-muted-foreground">
            <Images class="h-4 w-4" />
            <span><span class="font-mono tabular-nums text-foreground">{{ entries.length }}</span> estudio(s) en el PACS</span>
          </div>
        </CardContent>
      </Card>

      <p v-if="!entries.length" class="rounded-md border border-dashed border-border px-4 py-12 text-center text-sm text-muted-foreground">
        Este paciente aún no tiene estudios ligados en el PACS.
        <template v-if="canReview"> Revisa la <a href="/imagenes/revision" class="font-medium text-primary underline-offset-2 hover:underline">bandeja de ligado</a>.</template>
      </p>

      <input ref="fileInput" type="file" class="sr-only" accept="application/pdf,image/jpeg,image/png,image/webp,image/gif,video/*" @change="uploadObject" />
      <p v-if="notice.text && !selected.length" :class="['rounded-md border px-3 py-2 text-sm', notice.tone === 'error' ? 'border-rose-200 bg-rose-50 text-rose-700' : 'border-emerald-200 bg-emerald-50 text-emerald-800']">{{ notice.text }}</p>

      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
        <div
          v-for="e in ordered"
          :key="e.uid"
          :class="[
            'group flex flex-col overflow-hidden rounded-lg border bg-card transition-colors duration-150',
            selected.includes(e.uid) ? 'border-primary ring-1 ring-primary' : 'border-border hover:border-slate-300',
          ]"
        >
          <div class="relative aspect-square bg-slate-950">
            <a :href="openUrl([e.uid])" target="_blank" rel="noopener" class="block h-full w-full" :aria-label="`Abrir estudio del ${fmtDate(e.date)}`">
              <img
                v-if="e.thumb_url && !brokenThumbs[e.uid]"
                :src="e.thumb_url"
                alt=""
                loading="lazy"
                class="h-full w-full object-contain"
                @error="brokenThumbs[e.uid] = true"
              />
              <span v-else class="flex h-full w-full items-center justify-center text-slate-500"><ImageOff class="h-8 w-8" /></span>
            </a>
            <label class="absolute left-2 top-2 flex cursor-pointer items-center gap-1.5 rounded-md bg-slate-900/80 px-2 py-1 text-xs text-white">
              <input
                type="checkbox"
                class="h-3.5 w-3.5 accent-teal-500"
                :checked="selected.includes(e.uid)"
                :disabled="!selected.includes(e.uid) && selected.length >= Math.max(maxCompare, maxDisc)"
                @change="toggle(e.uid)"
              />
              Elegir
            </label>
            <span v-if="isHighlighted(e)" class="absolute right-2 top-2 rounded-md bg-teal-600 px-2 py-0.5 text-xs font-medium text-white">Este estudio</span>
          </div>

          <div class="flex flex-1 flex-col gap-2 p-3">
            <div class="flex items-center justify-between gap-2">
              <span class="font-mono text-sm tabular-nums text-foreground">{{ fmtDate(e.date) }}</span>
              <span class="flex gap-1">
                <Badge v-for="m in e.modalities" :key="m" tone="sky">{{ m }}</Badge>
              </span>
            </div>
            <p class="line-clamp-2 text-sm text-foreground">{{ e.description || e.studies.map((s) => s.types).join(' · ') || 'Estudio' }}</p>
            <p v-if="e.instances" class="text-xs text-muted-foreground">
              <span class="font-mono tabular-nums">{{ e.series }}</span> serie(s) ·
              <span class="font-mono tabular-nums">{{ e.instances }}</span> imagen(es)
            </p>
            <ul class="space-y-0.5 text-xs text-muted-foreground">
              <li v-for="s in e.studies" :key="s.id" class="flex items-center gap-1">
                <span class="min-w-0 flex-1 truncate">Folio <span class="font-mono tabular-nums">#{{ s.id }}</span> · {{ s.types || 'Sin servicio' }} · {{ s.status }}</span>
                <a v-if="s.report_url" :href="s.report_url" target="_blank" rel="noopener" class="inline-flex items-center gap-0.5 font-medium text-primary underline-offset-2 hover:underline">
                  <FileText class="h-3 w-3" /> Informe
                </a>
                <template v-if="pacsWritable">
                  <button type="button" class="rounded p-1 hover:bg-muted hover:text-foreground" title="Enviar el informe aprobado al PACS" :aria-label="`Enviar informe del folio ${s.id} al PACS`" @click="reportToPacs(s.id)"><FileText class="h-3.5 w-3.5" /></button>
                  <button type="button" class="rounded p-1 hover:bg-muted hover:text-foreground" title="Agregar documento, imagen o video al estudio en el PACS" :aria-label="`Agregar objeto al folio ${s.id}`" @click="pickObject(s.id)"><FileUp class="h-3.5 w-3.5" /></button>
                </template>
              </li>
            </ul>
            <span v-if="matchLabel[e.matched_by]" class="inline-flex items-center gap-1 text-xs" :class="e.confirmed ? 'text-emerald-700' : 'text-amber-700'">
              <CheckCircle2 v-if="e.confirmed" class="h-3.5 w-3.5" />
              <AlertTriangle v-else class="h-3.5 w-3.5" />
              {{ matchLabel[e.matched_by] }}{{ e.confirmed ? ' (confirmado)' : ': verifica que sea el paciente' }}
            </span>
            <div class="mt-auto pt-1">
              <Button as="a" :href="openUrl([e.uid])" target="_blank" rel="noopener" size="sm" variant="secondary" class="w-full">
                <ExternalLink class="h-3.5 w-3.5" /> Abrir en el visor
              </Button>
              <!-- Colaboración en tiempo real (docs/COLABORACION.md); no aplica a la vista del médico referente. -->
              <div v-if="!compareBase && e.studies.length" class="mt-1 flex justify-center">
                <CollabButton :study-id="e.studies[0].id" :study-instance-uid="e.uid" />
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Barra de comparación -->
    <div
      v-if="selected.length"
      class="fixed inset-x-0 bottom-0 z-40 border-t border-border bg-card/95 px-6 py-3 shadow-[0_-1px_2px_rgba(15,23,42,0.04)] backdrop-blur"
    >
      <div class="mx-auto flex max-w-[1280px] flex-wrap items-center justify-between gap-3">
        <span class="text-sm text-muted-foreground">
          <span class="font-mono tabular-nums text-foreground">{{ selected.length }}</span> seleccionado(s) · comparar hasta {{ maxCompare }}<template v-if="maxDisc">, disco hasta {{ maxDisc }}</template>
          <span v-if="notice.text" :class="['ml-2', notice.tone === 'error' ? 'text-rose-700' : notice.tone === 'ok' ? 'text-emerald-700' : '']">{{ notice.text }}</span>
        </span>
        <div class="flex items-center gap-2">
          <Button variant="ghost" size="sm" @click="selected = []; notice = { tone: '', text: '' }">Limpiar</Button>
          <Button v-if="maxDisc" variant="secondary" size="sm" :disabled="burning || selected.length > maxDisc" @click="burnDisc">
            <Disc3 class="h-4 w-4" /> {{ burning ? 'Enviando…' : 'Grabar disco' }}
          </Button>
          <Button v-if="selected.length <= maxCompare" as="a" :href="openUrl(selected)" target="_blank" rel="noopener" size="sm">
            <Columns2 class="h-4 w-4" />
            {{ selected.length > 1 ? `Comparar ${selected.length} estudios` : 'Abrir estudio' }}
          </Button>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
