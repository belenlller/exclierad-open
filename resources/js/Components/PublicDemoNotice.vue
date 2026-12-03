<template>
  <!-- Aviso del demo público (App\Support\PublicDemoNotice). `detailed`: la versión larga de la pantalla de acceso;
       sin él, una línea discreta para toda la app. Sin guiones largos. -->
  <section v-if="demo && detailed" aria-labelledby="aviso-demo-titulo"
    class="rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950">
    <h2 id="aviso-demo-titulo" class="flex items-center gap-2 font-semibold">
      <Info class="h-4 w-4 shrink-0" aria-hidden="true" /> Esto es una demostración
    </h2>
    <ul class="mt-2 list-disc space-y-1 pl-5 text-amber-900">
      <li>No es un sistema en operación: nada de lo que hagas aquí llega a un paciente ni a un hospital.</li>
      <li>Los pacientes, médicos, estudios e informes son ficticios. Las imágenes son de colecciones públicas de
        investigación (<a :href="demo.creditos_url" class="font-medium underline">créditos</a>).</li>
      <li>Puedes agregar pacientes, citas, informes y archivos de prueba. Los ven otros visitantes y se borran
        <template v-if="demo.proxima_texto">en la siguiente limpieza ({{ demo.proxima_texto }}).</template>
        <template v-else>en cada limpieza.</template>
        Las subidas tienen topes diarios pequeños.</li>
      <li class="font-medium">No captures datos reales de pacientes ni subas archivos con información personal.</li>
    </ul>
  </section>
  <p v-else-if="demo" role="note"
    class="flex flex-wrap items-center gap-x-2 gap-y-1 border-b border-amber-200 bg-amber-50 px-6 py-1.5 text-xs text-amber-900">
    <Info class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
    <span>{{ demo.corto }}</span>
    <a :href="demo.creditos_url" class="font-medium underline">Créditos de las imágenes</a>
    <a v-if="demo.nodo_url" :href="demo.nodo_url" class="font-medium underline">Nodo DICOM del demo</a>
  </p>
</template>

<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Info } from 'lucide-vue-next';

defineProps({ detailed: { type: Boolean, default: false } });

const page = usePage();
// null fuera del demo público.
const demo = computed(() => page.props.demoPublico ?? null);
</script>
