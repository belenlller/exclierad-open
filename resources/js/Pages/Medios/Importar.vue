<script setup>
import { computed, ref } from 'vue';
import { Head } from '@inertiajs/vue3';
import { ArrowLeft, FolderOpen, FileArchive, Search, Send, CheckCircle2, AlertTriangle, X } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { requestJson } from '@/lib/http';

// Carga de estudios previos desde CD/DVD u otro medio (cédula 6), flujo IHE IRWF: subir la carpeta del disco o
// un ZIP, validar con DCMTK, conciliar con el expediente y enviar al PACS. Los archivos se suben por partes.
const props = defineProps({
  imports: { type: Array, default: () => [] },
  pacsWritable: Boolean,
  maxMb: { type: Number, default: 2048 },
});

const CHUNK = 8 * 1024 * 1024;
const step = ref('elegir'); // elegir → subiendo → conciliar → listo
const current = ref(null);
const progress = ref({ done: 0, total: 0 });
const error = ref('');
const selectedUids = ref([]);
const suggestions = ref([]);
const patient = ref(null);
const query = ref('');
const results = ref([]);
const sending = ref(false);
const folderInput = ref(null);
const zipInput = ref(null);

const pct = computed(() => (progress.value.total ? Math.round((progress.value.done / progress.value.total) * 100) : 0));

async function start(fileList) {
  const files = Array.from(fileList || []);
  if (!files.length) return;
  error.value = '';
  const total = files.reduce((s, f) => s + f.size, 0);
  if (total > props.maxMb * 1024 * 1024) {
    error.value = `El medio pesa más de ${props.maxMb} MB.`;
    return;
  }
  const created = await requestJson('/medios/importar', { method: 'POST', body: { label: files[0].webkitRelativePath?.split('/')[0] || files[0].name } });
  if (!created.ok) { error.value = created.message; return; }
  current.value = created.data.import;
  step.value = 'subiendo';
  progress.value = { done: 0, total };

  // Tres archivos a la vez; cada uno en partes de 8 MB, en orden.
  let next = 0;
  const worker = async () => {
    while (next < files.length && !error.value) {
      const index = next++;
      const f = files[index];
      for (let offset = 0; offset < Math.max(f.size, 1) && !error.value; offset += CHUNK) {
        const fd = new FormData();
        fd.append('index', String(index));
        fd.append('offset', String(offset));
        fd.append('path', f.webkitRelativePath || f.name);
        fd.append('chunk', f.slice(offset, offset + CHUNK), 'parte');
        const res = await requestJson(`/medios/importar/${current.value.id}/parte`, { method: 'POST', body: fd });
        if (!res.ok) { error.value = res.message; return; }
        progress.value.done += Math.min(CHUNK, f.size - offset);
        if (f.size === 0) break;
      }
    }
  };
  await Promise.all([worker(), worker(), worker()]);
  if (error.value) { step.value = 'elegir'; return; }

  const analyzed = await requestJson(`/medios/importar/${current.value.id}/analizar`, { method: 'POST' });
  if (!analyzed.ok) { error.value = analyzed.message; step.value = 'elegir'; return; }
  current.value = analyzed.data.import;
  suggestions.value = analyzed.data.suggestions || [];
  selectedUids.value = current.value.studies.map((s) => s.uid);
  if (suggestions.value.length === 1) patient.value = suggestions.value[0];
  step.value = 'conciliar';
}

let searchTimer = null;
function search() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(async () => {
    if (query.value.trim().length < 2) { results.value = []; return; }
    const res = await requestJson(`/interpretations/patients/search?q=${encodeURIComponent(query.value.trim())}`);
    results.value = res.ok && Array.isArray(res.data) ? res.data.slice(0, 8) : [];
  }, 250);
}

function pick(p) {
  patient.value = { id: p.id, full_name: p.full_name, birth_date: p.birth_date };
  results.value = [];
  query.value = '';
}

async function send() {
  if (!patient.value || !selectedUids.value.length) return;
  sending.value = true;
  error.value = '';
  const res = await requestJson(`/medios/importar/${current.value.id}/enviar`, {
    method: 'POST',
    body: { patient_id: patient.value.id, uids: selectedUids.value },
  });
  sending.value = false;
  if (!res.ok) { error.value = res.message; return; }
  current.value = res.data.import;
  step.value = 'listo';
}

async function discard() {
  if (current.value) await requestJson(`/medios/importar/${current.value.id}`, { method: 'DELETE' });
  reset();
}

function reset() {
  step.value = 'elegir';
  current.value = null;
  patient.value = null;
  suggestions.value = [];
  error.value = '';
  if (folderInput.value) folderInput.value.value = '';
  if (zipInput.value) zipInput.value.value = '';
}

const fmtDate = (d) => (d ? d.split('-').reverse().join('/') : 'Sin fecha');
</script>

<template>
  <Head title="Importar CD/DVD" />
  <AppLayout>
    <div class="mx-auto max-w-[1000px] space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-foreground">Importar estudios previos</h1>
          <p class="text-sm text-muted-foreground">CD, DVD, USB o ZIP con estudios DICOM de otro centro. Se concilian con el expediente y se envían al PACS.</p>
        </div>
        <Button as="a" href="/medios/discos" variant="secondary" size="sm"><ArrowLeft class="h-4 w-4" /> Discos</Button>
      </div>

      <p v-if="!pacsWritable" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> No hay destino DICOM configurado para escribir en el PACS: puedes validar el medio, pero no enviarlo.
      </p>
      <p v-if="error" class="flex items-start gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" /> {{ error }}
      </p>

      <Card v-if="step === 'elegir'">
        <CardContent class="grid gap-4 sm:grid-cols-2">
          <label class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border border-dashed border-border px-4 py-10 text-center hover:bg-muted/50">
            <FolderOpen class="h-6 w-6 text-primary" />
            <span class="text-sm font-medium text-foreground">Carpeta del disco</span>
            <span class="text-xs text-muted-foreground">Elige la unidad del CD/DVD o la carpeta que trae DICOMDIR</span>
            <input ref="folderInput" type="file" class="sr-only" webkitdirectory directory multiple @change="start($event.target.files)" />
          </label>
          <label class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border border-dashed border-border px-4 py-10 text-center hover:bg-muted/50">
            <FileArchive class="h-6 w-6 text-primary" />
            <span class="text-sm font-medium text-foreground">Archivo ZIP</span>
            <span class="text-xs text-muted-foreground">Hasta {{ maxMb }} MB</span>
            <input ref="zipInput" type="file" class="sr-only" accept=".zip,application/zip" @change="start($event.target.files)" />
          </label>
        </CardContent>
      </Card>

      <Card v-if="step === 'subiendo'">
        <CardContent class="space-y-2">
          <p class="text-sm text-foreground">Subiendo y validando…</p>
          <div class="h-2 w-full overflow-hidden rounded-md bg-muted"><div class="h-full bg-primary transition-all" :style="{ width: pct + '%' }"></div></div>
          <p class="text-xs text-muted-foreground"><span class="font-mono tabular-nums">{{ pct }}</span> %</p>
        </CardContent>
      </Card>

      <template v-if="step === 'conciliar' && current">
        <Card>
          <CardContent class="space-y-3">
            <div class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
              <span><span class="font-mono tabular-nums text-foreground">{{ current.files }}</span> archivo(s)</span>
              <Badge :tone="current.has_dicomdir ? 'emerald' : 'amber'">{{ current.has_dicomdir ? 'Con DICOMDIR' : 'Sin DICOMDIR' }}</Badge>
              <Badge v-if="current.invalid" tone="amber">{{ current.invalid }} archivo(s) que no son DICOM, se ignoran</Badge>
            </div>
            <table class="w-full text-sm">
              <thead class="border-b border-border text-left text-xs text-muted-foreground">
                <tr><th class="w-8 px-2 py-2"></th><th class="px-2 py-2 font-medium">Fecha</th><th class="px-2 py-2 font-medium">Estudio</th><th class="px-2 py-2 font-medium">Paciente en el disco</th><th class="px-2 py-2 text-right font-medium">Imágenes</th></tr>
              </thead>
              <tbody>
                <tr v-for="s in current.studies" :key="s.uid" class="border-b border-border last:border-0">
                  <td class="px-2 py-2"><input v-model="selectedUids" type="checkbox" class="h-4 w-4 accent-teal-600" :value="s.uid" :aria-label="`Incluir estudio del ${fmtDate(s.date)}`" /></td>
                  <td class="px-2 py-2 font-mono tabular-nums">{{ fmtDate(s.date) }}</td>
                  <td class="px-2 py-2">{{ s.description || 'Estudio' }} <span class="text-xs text-muted-foreground">{{ s.modalities.join(', ') }}</span></td>
                  <td class="px-2 py-2 text-muted-foreground">{{ s.patient_name || 'Sin nombre' }} · ID {{ s.patient_id || 'sin ID' }}<template v-if="s.birth_date"> · {{ fmtDate(s.birth_date) }}</template></td>
                  <td class="px-2 py-2 text-right font-mono tabular-nums">{{ s.instances }}</td>
                </tr>
              </tbody>
            </table>
          </CardContent>
        </Card>

        <Card>
          <CardContent class="space-y-3">
            <h2 class="text-sm font-semibold text-foreground">Expediente al que pertenecen</h2>
            <div v-if="suggestions.length" class="flex flex-wrap gap-2">
              <Button v-for="s in suggestions" :key="s.id" size="sm" :variant="patient?.id === s.id ? 'primary' : 'secondary'" @click="pick(s)">
                {{ s.full_name }} · #{{ s.id }}
              </Button>
            </div>
            <div class="relative max-w-md">
              <Search class="absolute left-2.5 top-2.5 h-4 w-4 text-muted-foreground" />
              <Input v-model="query" class="pl-8" placeholder="Buscar paciente por nombre o número" @input="search" />
              <ul v-if="results.length" class="absolute z-10 mt-1 w-full rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
                <li v-for="r in results" :key="r.id">
                  <button type="button" class="w-full px-3 py-2 text-left text-sm hover:bg-muted" @click="pick(r)">{{ r.label || r.full_name }}</button>
                </li>
              </ul>
            </div>
            <p v-if="patient" class="text-sm text-foreground">
              Se guardarán como del expediente <span class="font-mono tabular-nums">#{{ patient.id }}</span>, {{ patient.full_name }}.
              El identificador del disco se conserva como «otro ID» del paciente.
            </p>
            <div class="flex flex-wrap gap-2">
              <Button :disabled="!patient || !selectedUids.length || sending || !pacsWritable" @click="send">
                <Send class="h-4 w-4" /> {{ sending ? 'Enviando…' : `Enviar ${selectedUids.length} estudio(s) al PACS` }}
              </Button>
              <Button variant="ghost" @click="discard"><X class="h-4 w-4" /> Descartar</Button>
            </div>
          </CardContent>
        </Card>
      </template>

      <Card v-if="step === 'listo' && current">
        <CardContent class="space-y-2 text-sm">
          <p class="flex items-center gap-2 text-emerald-700"><CheckCircle2 class="h-4 w-4" />
            <span><span class="font-mono tabular-nums">{{ current.sent }}</span> imagen(es) enviadas al PACS.</span>
          </p>
          <p v-if="current.failed" class="text-rose-700">{{ current.error }}</p>
          <p class="text-muted-foreground">El ligado del PACS los asocia al expediente en su siguiente corrida; si la fecha no coincide con un folio, quedan en la bandeja de ligado.</p>
          <Button variant="secondary" size="sm" @click="reset">Importar otro medio</Button>
        </CardContent>
      </Card>

      <Card v-if="imports.length">
        <CardContent class="space-y-2">
          <h2 class="text-sm font-semibold text-foreground">Tus importaciones recientes</h2>
          <ul class="space-y-1 text-sm text-muted-foreground">
            <li v-for="i in imports" :key="i.id">
              <span class="font-mono tabular-nums">#{{ i.id }}</span> · {{ i.label || 'Medio' }} · {{ i.status }}
              <template v-if="i.patient"> · {{ i.patient.full_name }}</template>
              <template v-if="i.sent != null"> · <span class="font-mono tabular-nums">{{ i.sent }}</span> enviadas</template>
            </li>
          </ul>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
