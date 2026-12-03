<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Disc3, Download, RotateCcw, Upload, AlertTriangle, Info } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';
import { requestJson } from '@/lib/http';

// Cola de discos DICOM (cédula 47-53). Se pide desde el expediente radiológico de cualquier estación; aquí se
// ve el avance, se descarga la ISO para grabarla en la estación (sin robot) o se sigue el trabajo del robot.
const props = defineProps({
  jobs: { type: Array, default: () => [] },
  publisher: { type: String, default: 'descarga' },
  canImport: Boolean,
  pacsWritable: Boolean,
});

const rows = ref(props.jobs.map((j) => ({ ...j })));
const tone = { pendiente: 'neutral', armando: 'sky', lista: 'emerald', en_robot: 'sky', grabada: 'emerald', error: 'rose' };
const active = computed(() => rows.value.some((j) => ['pendiente', 'armando', 'en_robot'].includes(j.status)));

let timer = null;
async function refresh() {
  for (const j of rows.value.filter((r) => ['pendiente', 'armando', 'en_robot'].includes(r.status))) {
    const res = await requestJson(`/medios/discos/${j.id}`);
    if (res.ok && res.data?.job) Object.assign(j, res.data.job);
  }
}
onMounted(() => { timer = setInterval(() => { if (active.value) refresh(); }, 4000); });
onBeforeUnmount(() => clearInterval(timer));

function retry(j) {
  router.post(`/medios/discos/${j.id}/reintentar`, {}, { preserveScroll: true });
}

function fmt(iso) {
  return iso ? new Date(iso).toLocaleString('es-MX', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
}
</script>

<template>
  <Head title="Discos DICOM" />
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h1 class="text-xl font-semibold text-foreground">Discos DICOM</h1>
          <p class="text-sm text-muted-foreground">
            Pide el disco desde el expediente radiológico del paciente: elige uno o varios estudios y pulsa «Grabar disco».
          </p>
        </div>
        <Button v-if="canImport" as="a" href="/medios/importar" variant="secondary" size="sm">
          <Upload class="h-4 w-4" /> Importar CD/DVD
        </Button>
      </div>

      <Card>
        <CardContent class="flex items-start gap-3 text-sm text-muted-foreground">
          <Info class="mt-0.5 h-4 w-4 shrink-0" />
          <p v-if="publisher === 'carpeta'">
            Los discos van al robot de quemado y etiquetado. El estado cambia a «Grabada» cuando el robot termina.
          </p>
          <p v-else>
            Sin robot conectado: cuando el disco esté listo, descarga la imagen y grábala en esta estación
            (Windows: clic derecho sobre el archivo y «Grabar imagen de disco»). El disco trae DICOMDIR, los informes en PDF
            y un visor que abre solo desde el disco.
          </p>
        </CardContent>
      </Card>

      <Card>
        <CardContent class="p-0">
          <table class="w-full text-sm">
            <thead class="border-b border-border text-left text-xs text-muted-foreground">
              <tr>
                <th class="px-3 py-2 font-medium">Folio</th>
                <th class="px-3 py-2 font-medium">Paciente</th>
                <th class="px-3 py-2 font-medium">Contenido</th>
                <th class="px-3 py-2 font-medium">Estado</th>
                <th class="px-3 py-2 font-medium">Pedido</th>
                <th class="px-3 py-2"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="j in rows" :key="j.id" class="border-b border-border last:border-0 hover:bg-muted/50">
                <td class="px-3 py-2 font-mono tabular-nums">#{{ j.id }}</td>
                <td class="px-3 py-2">
                  <a :href="`/imagenes/expediente/${j.patient.id}`" class="text-foreground hover:underline">{{ j.patient.full_name }}</a>
                </td>
                <td class="px-3 py-2 text-muted-foreground">
                  <span class="font-mono tabular-nums">{{ j.studies }}</span> estudio(s) ·
                  <span class="font-mono tabular-nums">{{ j.reports }}</span> informe(s)
                  <template v-if="j.size_mb"> · <span class="font-mono tabular-nums">{{ j.size_mb }}</span> MB</template>
                </td>
                <td class="px-3 py-2">
                  <Badge :tone="tone[j.status] || 'neutral'">{{ j.status_label }}</Badge>
                  <p v-if="j.error" class="mt-1 flex items-start gap-1 text-xs text-rose-700">
                    <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" /> {{ j.error }}
                  </p>
                </td>
                <td class="px-3 py-2 text-xs text-muted-foreground">{{ j.requested_by }}<br><span class="font-mono tabular-nums">{{ fmt(j.created_at) }}</span></td>
                <td class="px-3 py-2 text-right">
                  <Button v-if="j.download_url" as="a" :href="j.download_url" size="sm">
                    <Download class="h-3.5 w-3.5" /> Descargar ISO
                  </Button>
                  <Button v-else-if="j.status === 'error'" variant="secondary" size="sm" @click="retry(j)">
                    <RotateCcw class="h-3.5 w-3.5" /> Reintentar
                  </Button>
                </td>
              </tr>
              <tr v-if="!rows.length">
                <td colspan="6" class="px-3 py-12 text-center text-muted-foreground">
                  <Disc3 class="mx-auto mb-2 h-6 w-6" /> Aún no hay discos en la cola.
                </td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
