<script setup>
import { Head, router } from '@inertiajs/vue3';
import { Network, RefreshCw, ExternalLink, CheckCircle2, Clock, ShieldAlert } from 'lucide-vue-next';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Badge } from '@/Components/ui/badge';

// Nodo DICOM del demo público (App\Support\DemoDicomNode, la nota de diseño interna): datos para conectar una estación
// o un equipo al PACS del demo y los estudios que han llegado. Sin nombre ni fecha de nacimiento del paciente: lo que
// manda un visitante lo ven todos.
const props = defineProps({
  conexion: { type: Object, required: true },
  llegadas: { type: Array, default: () => [] },
  puedeLigar: { type: Boolean, default: false },
});

const estados = { linked: 'Ligado a un paciente de prueba', review: 'En la bandeja de ligado', unmatched: 'Sin paciente que coincida', ignored: 'Descartado' };

function fmt(iso) {
  if (!iso) return '';
  return new Date(iso).toLocaleString('es-MX', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
}

const recargar = () => router.reload({ only: ['llegadas'] });
const verVisor = (uid) => window.open(`/ohif/viewer?StudyInstanceUIDs=${encodeURIComponent(uid)}`, '_blank', 'noopener');
</script>

<template>
  <Head title="Nodo DICOM del demo" />
  <AppLayout>
    <div class="mx-auto max-w-[1100px] space-y-5">
      <div>
        <h1 class="flex items-center gap-2 text-lg font-semibold text-foreground"><Network class="h-5 w-5" /> Nodo DICOM del demo</h1>
        <p class="text-sm text-muted-foreground">Conecta tu estación o tu equipo al PACS del demo, manda un estudio y míralo llegar a la lista.</p>
      </div>

      <Card>
        <CardContent class="grid gap-4 p-5 md:grid-cols-2">
          <dl class="grid grid-cols-[9rem_1fr] gap-x-3 gap-y-2 text-sm">
            <dt class="text-muted-foreground">AE Title del demo</dt><dd class="font-mono font-semibold">{{ conexion.aet }}</dd>
            <dt class="text-muted-foreground">Servidor</dt><dd class="font-mono">{{ conexion.host }}</dd>
            <dt class="text-muted-foreground">Puerto</dt><dd class="font-mono">{{ conexion.puerto }}</dd>
            <dt class="text-muted-foreground">Cifrado</dt><dd>{{ conexion.tls ? 'DICOM con TLS' : 'DICOM clásico, sin cifrar' }}</dd>
            <dt class="text-muted-foreground">Tu AE Title</dt>
            <dd><span v-if="conexion.aet_llamante" class="font-mono">{{ conexion.aet_llamante }}</span><span v-else>El de tu estación</span></dd>
          </dl>
          <div class="space-y-2 text-sm">
            <p class="font-medium">Servicios</p>
            <ul class="list-disc space-y-0.5 pl-5 text-muted-foreground">
              <li v-for="s in conexion.servicios" :key="s">{{ s }}</li>
            </ul>
            <p class="text-muted-foreground">Hasta {{ conexion.max_estudio_mb }} MB por estudio. Lo que llega se borra en la
              limpieza del demo<span v-if="conexion.horas">, cada {{ conexion.horas }} horas</span>.</p>
          </div>
        </CardContent>
      </Card>

      <div class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
        <ShieldAlert class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
        <div>
          <p class="font-medium">Manda solo estudios ficticios o anonimizados.</p>
          <p>{{ conexion.tls ? 'La conexión va cifrada' : 'DICOM clásico viaja sin cifrar por internet' }} y lo que llegue lo pueden ver otros
            visitantes. Para que el estudio caiga solo en un paciente de prueba, pon como PatientID su número de expediente, su
            nombre como aparece en el sistema y la fecha de un estudio que tenga agendado; si algo no coincide, queda en la
            bandeja de ligado para ligarlo a mano.</p>
        </div>
      </div>

      <div class="flex items-center justify-between">
        <h2 class="text-base font-semibold">Lo que ha llegado</h2>
        <Button size="sm" variant="secondary" @click="recargar"><RefreshCw class="h-4 w-4" /> Actualizar</Button>
      </div>
      <p class="text-xs text-muted-foreground">Un estudio aparece aquí unos minutos después de llegar, cuando el PACS lo termina de recibir y el sistema lo lee.</p>

      <Card>
        <CardContent class="p-0">
          <p v-if="!llegadas.length" class="px-5 py-8 text-center text-sm text-muted-foreground">Todavía no llega ningún estudio desde la última limpieza.</p>
          <table v-else class="w-full text-sm">
            <thead class="border-b border-border bg-muted/50 text-left text-xs uppercase tracking-wide text-muted-foreground">
              <tr>
                <th class="px-4 py-2">Llegó</th><th class="px-4 py-2">Desde (AE)</th><th class="px-4 py-2">Modalidad</th>
                <th class="px-4 py-2">Imágenes</th><th class="px-4 py-2">Estado</th><th class="px-4 py-2"></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="l in llegadas" :key="l.id" class="border-b border-border last:border-0">
                <td class="px-4 py-2 whitespace-nowrap">{{ fmt(l.llego) }}</td>
                <td class="px-4 py-2 font-mono">{{ l.aet || 'Sin AE' }}</td>
                <td class="px-4 py-2">{{ l.modalidades || 'Sin dato' }}<span v-if="l.descripcion" class="block text-xs text-muted-foreground">{{ l.descripcion }}</span></td>
                <td class="px-4 py-2">{{ l.imagenes }} en {{ l.series }} series</td>
                <td class="px-4 py-2">
                  <Badge :tone="l.ligado ? 'emerald' : 'amber'" class="gap-1">
                    <CheckCircle2 v-if="l.ligado" class="h-3 w-3" /><Clock v-else class="h-3 w-3" />
                    {{ l.ligado ? estados.linked : (estados[l.estado] || 'Recibido') }}
                  </Badge>
                </td>
                <td class="px-4 py-2 text-right whitespace-nowrap">
                  <Button v-if="l.ligado" size="sm" variant="ghost" @click="verVisor(l.study_uid)"><ExternalLink class="h-4 w-4" /> Ver</Button>
                  <a v-else-if="puedeLigar" href="/imagenes/revision" class="text-xs font-medium text-primary hover:underline">Ligar a mano</a>
                </td>
              </tr>
            </tbody>
          </table>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
