<script setup>
import { computed, ref, watch } from 'vue';
import { FileArchive, Upload, Eye, Link2, Download, X } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { requestJson } from '@/lib/http';

// Documentos del paciente y visor (matriz 2, renglones 24, 61 y 62): históricos o digitalizados en
// HL7 CDA (con PDF anexo), PDF, JPG, PNG, HTML, XML, TXT, DOC y RTF. El servidor decide el formato
// por el contenido y entrega HTML ya saneado; aquí además se pinta dentro de un iframe aislado
// (sandbox sin scripts). Los de un estudio se pueden enlazar a su informe.
const props = defineProps({
  patientId: { type: Number, required: true },
  studyId: { type: Number, default: null },
  canUpload: Boolean,
  canLink: Boolean,
});
const docs = ref([]);
const open = ref(false);
const error = ref('');
const busy = ref(false);
const title = ref('');
const forStudy = ref(true);
const fileInput = ref(null);
const viewing = ref(null);

async function load() {
  const res = await requestJson(`/patients/${props.patientId}/documentos?study_id=${props.studyId ?? ''}`);
  docs.value = res.ok ? res.data.documents : [];
}
watch(() => [props.patientId, props.studyId], () => { viewing.value = null; load(); }, { immediate: true });

async function upload(e) {
  const file = e.target.files?.[0];
  e.target.value = '';
  if (!file) return;
  busy.value = true; error.value = '';
  const body = new FormData();
  body.append('file', file);
  if (title.value.trim()) body.append('title', title.value.trim());
  if (forStudy.value && props.studyId) body.append('study_id', String(props.studyId));
  const res = await requestJson(`/patients/${props.patientId}/documentos`, { method: 'POST', body });
  busy.value = false;
  if (!res.ok) { error.value = res.errors.file || res.message; return; }
  title.value = '';
  await load();
}

async function view(d) {
  const res = await requestJson(`/documentos/${d.id}`);
  if (!res.ok) { error.value = res.message; return; }
  viewing.value = res.data;
}
async function toggleLink(d) {
  const res = await requestJson(`/documentos/${d.id}/enlace`, { method: 'POST', body: { linked: !d.linked_to_report } });
  if (!res.ok) { error.value = res.message; return; }
  await load();
}

// HTML ya saneado en el servidor; el iframe sin «allow-scripts» es la segunda barrera.
const srcdoc = computed(() => {
  const html = viewing.value?.view?.html;
  if (!html) return '';
  return `<!doctype html><html><head><meta charset="utf-8"><style>
    body{font:13px/1.5 system-ui,sans-serif;color:#0f172a;margin:12px}
    table{border-collapse:collapse}td,th{border:1px solid #e2e8f0;padding:3px 6px;vertical-align:top}
    h3{font-size:14px;margin:12px 0 4px}</style></head><body>${html}</body></html>`;
});
const PID = { 'PID-3': 'Identificador (PID-3)', 'PID-5': 'Nombre (PID-5)', 'PID-7': 'Nacimiento (PID-7)', 'PID-8': 'Sexo (PID-8)', 'PID-11': 'Domicilio (PID-11)' };
const CDA = { title: 'Título', effective_time: 'Fecha', author: 'Autor', custodian: 'Custodio', type: 'Tipo de documento' };
const fmtDate = (iso) => (iso ? new Date(iso).toLocaleDateString('es-MX') : '');
</script>

<template>
  <div class="rounded-md border border-border bg-card px-3 py-2 text-sm">
    <button type="button" class="flex w-full items-center gap-2 text-left" :aria-expanded="open" @click="open = !open">
      <FileArchive class="h-4 w-4 text-muted-foreground" />
      <span class="font-medium text-foreground">Documentos del paciente</span>
      <span class="font-mono text-xs tabular-nums text-muted-foreground">{{ docs.length }}</span>
      <span v-if="docs.some((d) => d.linked_to_report && d.study_id === studyId)" class="ml-1 rounded-md bg-sky-50 px-1.5 text-[11px] text-sky-700">enlazados al informe</span>
    </button>

    <div v-if="open" class="mt-2 space-y-2">
      <div v-if="canUpload" class="flex flex-wrap items-center gap-2">
        <input v-model="title" type="text" maxlength="191" placeholder="Título (opcional)" class="h-8 w-56 rounded-md border border-border bg-card px-2 text-xs focus:outline-none focus:ring-2 focus:ring-ring" />
        <label v-if="studyId" class="inline-flex items-center gap-1 text-xs"><input v-model="forStudy" type="checkbox" /> De este estudio</label>
        <Button size="sm" variant="secondary" :disabled="busy" @click="fileInput?.click()"><Upload class="h-3.5 w-3.5" /> {{ busy ? 'Subiendo…' : 'Agregar documento' }}</Button>
        <input ref="fileInput" type="file" class="hidden" accept=".xml,.cda,.pdf,.jpg,.jpeg,.png,.html,.htm,.txt,.doc,.rtf" @change="upload" />
        <span class="text-[11px] text-muted-foreground">CDA, PDF, JPG, PNG, HTML, XML, TXT, DOC o RTF</span>
      </div>
      <p v-if="error" role="alert" class="text-xs text-rose-600">{{ error }}</p>
      <p v-if="!docs.length" class="text-xs text-muted-foreground">Sin documentos.</p>
      <ul class="divide-y divide-border">
        <li v-for="d in docs" :key="d.id" class="flex flex-wrap items-center gap-2 py-1.5 text-xs">
          <span class="rounded-md border border-border px-1.5 font-mono text-[10px]">{{ d.format.toUpperCase() }}</span>
          <span class="font-medium text-foreground">{{ d.title }}</span>
          <span class="text-muted-foreground">{{ d.document_date || fmtDate(d.uploaded_at) }}</span>
          <span v-if="d.study_id" class="font-mono text-muted-foreground">#{{ d.study_id }}</span>
          <span class="ml-auto flex items-center gap-2">
            <button type="button" class="inline-flex items-center gap-1 text-primary hover:underline" @click="view(d)"><Eye class="h-3.5 w-3.5" /> Ver</button>
            <button v-if="canLink && d.study_id === studyId" type="button" class="inline-flex items-center gap-1 hover:underline"
                    :class="d.linked_to_report ? 'text-sky-700' : 'text-muted-foreground'" @click="toggleLink(d)">
              <Link2 class="h-3.5 w-3.5" /> {{ d.linked_to_report ? 'Enlazado al informe' : 'Enlazar al informe' }}
            </button>
          </span>
        </li>
      </ul>
    </div>

    <!-- Visor -->
    <div v-if="viewing" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" @click.self="viewing = null">
      <div class="flex max-h-[92vh] w-full max-w-5xl flex-col rounded-lg border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]" role="dialog" aria-modal="true" :aria-label="viewing.document.title">
        <div class="flex items-center gap-2 border-b border-border px-4 py-2">
          <span class="rounded-md border border-border px-1.5 font-mono text-[10px]">{{ viewing.document.format_label }}</span>
          <h3 class="truncate text-sm font-semibold text-foreground">{{ viewing.document.title }}</h3>
          <a :href="`/documentos/${viewing.document.id}/archivo`" class="ml-auto inline-flex items-center gap-1 text-xs text-primary hover:underline"><Download class="h-3.5 w-3.5" /> Original</a>
          <a v-if="viewing.document.has_attachment" :href="`/documentos/${viewing.document.id}/anexo`" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-xs text-primary hover:underline">PDF anexo</a>
          <button type="button" class="rounded-md p-1 hover:bg-muted" aria-label="Cerrar" @click="viewing = null"><X class="h-4 w-4" /></button>
        </div>
        <div class="grid min-h-0 flex-1 gap-0 md:grid-cols-[1fr_260px]">
          <div class="min-h-[60vh] overflow-auto bg-slate-50">
            <iframe v-if="viewing.view.kind === 'file' && viewing.document.format === 'pdf'" :src="`/documentos/${viewing.document.id}/archivo`" class="h-[70vh] w-full" title="Documento PDF" />
            <img v-else-if="viewing.view.kind === 'file'" :src="`/documentos/${viewing.document.id}/archivo`" :alt="viewing.document.title" class="mx-auto max-h-[70vh]" />
            <iframe v-else-if="viewing.view.kind === 'attachment'" :src="`/documentos/${viewing.document.id}/anexo`" class="h-[70vh] w-full" title="PDF anexo del CDA" />
            <iframe v-else-if="viewing.view.kind === 'html'" sandbox="" :srcdoc="srcdoc" class="h-[70vh] w-full bg-white" title="Documento" />
            <pre v-else-if="viewing.view.kind === 'text'" class="whitespace-pre-wrap p-4 font-mono text-xs text-foreground">{{ viewing.view.text }}</pre>
            <p v-else class="p-4 text-sm text-amber-700">{{ viewing.view.message }}</p>
          </div>
          <aside class="space-y-2 border-l border-border p-3 text-xs">
            <p class="font-semibold text-foreground">Datos del paciente en el documento</p>
            <p class="text-[11px] text-muted-foreground">XDSDocumentEntry.sourcePatientInfo</p>
            <dl class="space-y-1">
              <template v-for="(label, k) in PID" :key="k">
                <div v-if="viewing.document.source_patient_info[k]">
                  <dt class="text-muted-foreground">{{ label }}</dt>
                  <dd class="break-all font-mono">{{ viewing.document.source_patient_info[k] }}</dd>
                </div>
              </template>
            </dl>
            <template v-if="viewing.document.cda_header">
              <p class="pt-2 font-semibold text-foreground">Encabezado CDA</p>
              <dl class="space-y-1">
                <div v-for="(v, k) in viewing.document.cda_header" :key="k"><dt class="text-muted-foreground">{{ CDA[k] || k }}</dt><dd>{{ v }}</dd></div>
              </dl>
            </template>
            <p class="pt-2 text-muted-foreground">Subió {{ viewing.document.uploaded_by }} · {{ fmtDate(viewing.document.uploaded_at) }}</p>
          </aside>
        </div>
      </div>
    </div>
  </div>
</template>
