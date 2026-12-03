<script setup>
// Lectura de un reporte (técnica, cuerpo, impresión). Un cuerpo con marcado HTML llega como
// text_html, ya saneado en el servidor con lista blanca (App\Support\ReportHtml): es lo único que
// se pinta con v-html. El texto llano del sistema actual se pinta como texto.
defineProps({
  interpretation: { type: Object, required: true },
});
</script>

<template>
  <div class="space-y-3 text-sm leading-relaxed text-foreground">
    <div v-if="interpretation.tecnica">
      <p class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Técnica / Procedimiento</p>
      <p class="whitespace-pre-wrap">{{ interpretation.tecnica }}</p>
    </div>
    <div v-if="interpretation.text_html" class="report-html" v-html="interpretation.text_html" />
    <div v-else>
      <p v-if="interpretation.tecnica || interpretation.impresion" class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Hallazgos</p>
      <p class="whitespace-pre-wrap">{{ interpretation.text }}</p>
    </div>
    <div v-if="interpretation.impresion">
      <p class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Impresión diagnóstica</p>
      <p class="whitespace-pre-wrap">{{ interpretation.impresion }}</p>
    </div>
    <div v-if="interpretation.diagnoses?.length" class="flex flex-wrap gap-1.5">
      <span
        v-for="(dx, i) in interpretation.diagnoses" :key="i"
        class="inline-flex items-center gap-1 rounded-md border border-border px-2 py-0.5 text-xs"
      >
        <span class="font-mono tabular-nums">{{ dx.code }}</span> {{ dx.description }}
      </span>
    </div>
  </div>
</template>

<style scoped>
/* Tailwind quita márgenes, viñetas y bordes: se devuelven solo para el HTML del reporte. */
.report-html :deep(p) { margin: 0 0 0.5rem; }
.report-html :deep(ul) { list-style: disc; margin: 0 0 0.5rem; padding-left: 1.25rem; }
.report-html :deep(ol) { list-style: decimal; margin: 0 0 0.5rem; padding-left: 1.25rem; }
.report-html :deep(h1),
.report-html :deep(h2),
.report-html :deep(h3),
.report-html :deep(h4),
.report-html :deep(h5),
.report-html :deep(h6) { font-size: 0.875rem; font-weight: 600; margin: 0.75rem 0 0.25rem; }
.report-html :deep(strong) { font-weight: 600; }
.report-html :deep(u) { text-decoration: underline; }
.report-html :deep(s) { text-decoration: line-through; }
.report-html :deep(blockquote) { margin: 0 0 0.5rem 1rem; }
.report-html :deep(hr) { margin: 0.75rem 0; border-color: var(--border); }
.report-html :deep(table) { border-collapse: collapse; margin: 0.25rem 0 0.75rem; }
.report-html :deep(th),
.report-html :deep(td) { border: 1px solid var(--border); padding: 0.25rem 0.5rem; vertical-align: top; }
.report-html :deep(th) { font-weight: 600; background: var(--surface-2, #f1f5f9); }
.report-html :deep(img) { max-width: 100%; max-height: 360px; margin: 0.25rem 0; border-radius: 6px; }
</style>
