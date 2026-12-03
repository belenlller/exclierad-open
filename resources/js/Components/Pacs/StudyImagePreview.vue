<script setup>
// Segunda matriz, renglones 11 y 23: vista previa de las imágenes de un estudio desde la lista, con miniatura y
// datos de cada estudio del PACS, y atajos al visor y al expediente radiológico (comparar estudios del paciente).
// Se carga al pasar el ratón o al pulsar; la miniatura la da el servidor con el mismo permiso que «Ver imágenes».
import { ref } from 'vue';
import { Images, ExternalLink, Columns2 } from 'lucide-vue-next';
import { requestJson } from '@/lib/http';
import { openViewer } from '@/lib/viewerWindow';

const props = defineProps({
  studyId: { type: Number, required: true },
});

const open = ref(false);
const btn = ref(null);
// La tabla corta lo que se sale de ella (overflow-hidden): el panel va fijo a la ventana, junto al botón.
const pos = ref({});
const data = ref(null);
const error = ref(null);
const loading = ref(false);
let closeTimer = null;

async function load() {
  if (data.value || loading.value) return;
  loading.value = true;
  const res = await requestJson(`/imagenes/estudios/${props.studyId}/vista-previa`);
  loading.value = false;
  if (res.ok) data.value = res.data;
  else error.value = res.status === 404 ? 'Sin imágenes que puedas ver.' : res.message;
}

function show() {
  clearTimeout(closeTimer);
  const r = btn.value?.getBoundingClientRect();
  if (r) {
    const below = r.bottom + 230 < window.innerHeight;
    pos.value = {
      left: Math.max(8, Math.min(window.innerWidth - 328, r.right - 320)) + 'px',
      ...(below ? { top: r.bottom + 4 + 'px' } : { bottom: window.innerHeight - r.top + 4 + 'px' }),
    };
  }
  open.value = true;
  load();
}

function hideLater() {
  clearTimeout(closeTimer);
  closeTimer = setTimeout(() => { open.value = false; }, 250);
}

function modalitiesOf(e) {
  return (e.modalities || []).join('/') || 'DICOM';
}
</script>

<template>
  <span class="relative inline-flex" @mouseenter="show" @mouseleave="hideLater" @click.stop>
    <button
      ref="btn"
      type="button"
      class="inline-flex h-7 w-7 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
      title="Vista previa de las imágenes"
      aria-label="Vista previa de las imágenes"
      :aria-expanded="open"
      data-preview-button
      @click="show"
      @keydown.esc="open = false"
    >
      <Images class="h-4 w-4" />
    </button>
    <!-- Fuera de la tabla: su contenedor anima con transform y corta lo que se sale. -->
    <Teleport to="body">
    <div
      v-if="open"
      class="fixed z-50 w-80 rounded-lg border border-border bg-card p-3 text-left shadow-xl"
      :style="pos"
      data-preview-panel
      @mouseenter="show"
      @mouseleave="hideLater"
    >
      <p v-if="loading" class="text-xs text-muted-foreground">Cargando vista previa…</p>
      <p v-else-if="error" class="text-xs text-muted-foreground">{{ error }}</p>
      <template v-else-if="data">
        <p v-if="!data.entries.length" class="text-xs text-muted-foreground">
          {{ data.linked_uids ? 'Las imágenes están ligadas pero el PACS no tiene miniatura.' : 'Este estudio no tiene imágenes en el PACS.' }}
        </p>
        <div v-for="e in data.entries" :key="e.uid" class="mb-2 flex gap-3 last:mb-0">
          <img :src="e.thumb_url" alt="" loading="lazy" class="h-24 w-24 shrink-0 rounded-md bg-black object-contain" />
          <div class="min-w-0 text-xs">
            <p class="font-medium text-foreground">{{ modalitiesOf(e) }} · <span class="font-mono tabular-nums">{{ e.date || 's/f' }}</span></p>
            <p class="truncate text-muted-foreground" :title="e.description">{{ e.description || 'Sin descripción' }}</p>
            <p class="font-mono tabular-nums text-muted-foreground">{{ e.series }} series · {{ e.images }} imágenes</p>
          </div>
        </div>
        <div class="mt-2 flex flex-wrap gap-1.5">
          <button
            v-if="data.viewer_url"
            type="button"
            class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs hover:bg-muted"
            @click="openViewer(data.viewer_url, { modality: data.entries[0]?.modalities?.[0] })"
          ><ExternalLink class="h-3.5 w-3.5" /> Ver imágenes</button>
          <a
            v-if="data.expediente_url"
            :href="data.expediente_url"
            target="_blank"
            class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-1 text-xs hover:bg-muted"
          ><Columns2 class="h-3.5 w-3.5" /> Comparar con sus {{ data.patient_pacs_count - 1 }} previos</a>
        </div>
      </template>
    </div>
    </Teleport>
  </span>
</template>
