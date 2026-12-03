<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { cn } from '@/lib/utils';

// Pestañas del módulo de informes; cada una se muestra solo con su permiso (la regla real vive en el servidor).
const page = usePage();
const can = computed(() => page.props.auth?.can ?? {});
const current = computed(() => page.url.split('?')[0]);
const items = computed(() => [
  { href: '/informes', label: 'Administración de informes', show: can.value.consultar_interpretaciones },
  { href: '/informes/plantillas', label: 'Plantillas y frases', show: can.value.consultar_interpretaciones },
  { href: '/informes/formularios', label: 'Generador de formularios', show: can.value.catalogos },
  { href: '/informes/reportes', label: 'Reportes personalizados', show: can.value.reportes },
  // Matriz 2, renglón 69.
  { href: '/informes/formato', label: 'Formato del informe', show: can.value.catalogos },
  // Matriz 2, renglón 33.
  { href: '/informes/avisos-remitente', label: 'Avisos al médico remitente', show: can.value.es_admin },
].filter((i) => i.show));
</script>

<template>
  <nav class="flex flex-wrap gap-1 border-b border-border" aria-label="Secciones de informes">
    <Link
      v-for="i in items" :key="i.href" :href="i.href"
      :class="cn('-mb-px border-b-2 px-3 py-2 text-sm transition-colors duration-150 ease-out',
                 current === i.href ? 'border-primary font-medium text-foreground' : 'border-transparent text-muted-foreground hover:text-foreground')"
    >{{ i.label }}</Link>
  </nav>
</template>
