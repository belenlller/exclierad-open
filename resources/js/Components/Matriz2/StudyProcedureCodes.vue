<script setup>
// Códigos de procedimientos del estudio (matriz 2, renglón 59): CIE-9-MC y CIE-10 del catálogo cargado, con los
// del tipo de estudio como propuesta. Se agregan con búsqueda por código o descripción.
import { ref, watch } from 'vue';
import { requestJson } from '@/lib/http';
import { Badge } from '@/Components/ui/badge';
import { Input } from '@/Components/ui/input';
import { ListOrdered, X, Plus } from 'lucide-vue-next';

const props = defineProps({ studyId: { type: Number, required: true }, readOnly: { type: Boolean, default: false } });
const data = ref(null);
const q = ref('');
const results = ref([]);

async function load() {
  const res = await requestJson(`/estudios/${props.studyId}/procedimientos-cie`);
  if (res.ok) data.value = res.data;
}
watch(() => props.studyId, load, { immediate: true });
let t = null;
watch(q, (v) => {
  clearTimeout(t);
  if (v.trim().length < 2) { results.value = []; return; }
  t = setTimeout(async () => {
    const res = await requestJson(`/catalogos/procedimientos-cie/buscar?q=${encodeURIComponent(v.trim())}`);
    results.value = res.ok ? res.data : [];
  }, 250);
});
async function add(c) {
  const res = await requestJson(`/estudios/${props.studyId}/procedimientos-cie`, { method: 'POST', body: { system: c.system, code: c.code } });
  if (res.ok) { data.value = res.data; q.value = ''; results.value = []; }
}
async function remove(c) {
  const res = await requestJson(`/estudios/${props.studyId}/procedimientos-cie/${c.id}`, { method: 'DELETE' });
  if (res.ok) data.value = res.data;
}
</script>

<template>
  <section v-if="data" class="rounded-md border border-border p-3 text-sm" data-procedure-codes>
    <div class="mb-2 flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><ListOrdered class="h-3.5 w-3.5" /> Códigos de procedimiento (CIE-9-MC y CIE-10)</div>
    <p v-if="!data.catalog_loaded" class="text-xs text-muted-foreground">El catálogo de procedimientos aún no se carga (Catálogos, Códigos de procedimientos).</p>
    <div class="flex flex-wrap gap-1">
      <Badge v-for="c in data.codes" :key="c.id" tone="teal" class="gap-1">{{ c.system === 'CIE9MC' ? 'CIE-9' : 'CIE-10' }} {{ c.code }} <span class="font-normal">{{ c.description }}</span>
        <button v-if="!readOnly" type="button" :aria-label="`Quitar ${c.code}`" @click="remove(c)"><X class="h-3 w-3" /></button>
      </Badge>
      <span v-if="!data.codes.length" class="text-xs text-muted-foreground">Sin códigos registrados.</span>
    </div>
    <div v-if="!readOnly && data.suggested.filter((s) => !data.codes.some((c) => c.code === s.code && c.system === s.system)).length" class="mt-2 flex flex-wrap items-center gap-1 text-xs">
      <span class="text-muted-foreground">Propuestos por el tipo de estudio:</span>
      <button v-for="s in data.suggested.filter((s) => !data.codes.some((c) => c.code === s.code && c.system === s.system))" :key="s.system + s.code" type="button"
        class="inline-flex items-center gap-1 rounded-md border border-border px-1.5 py-0.5 hover:bg-muted" @click="add(s)"><Plus class="h-3 w-3" /> {{ s.code }}</button>
    </div>
    <div v-if="!readOnly && data.catalog_loaded" class="relative mt-2">
      <Input v-model="q" placeholder="Buscar código o procedimiento…" aria-label="Buscar código de procedimiento" />
      <ul v-if="results.length" class="absolute z-10 mt-1 max-h-48 w-full overflow-y-auto rounded-md border border-border bg-card shadow-[0_8px_24px_rgba(15,23,42,0.12)]">
        <li v-for="r in results" :key="r.system + r.code"><button type="button" class="w-full px-3 py-1.5 text-left text-xs hover:bg-muted" @click="add(r)"><span class="font-mono">{{ r.code }}</span> {{ r.description }} <span class="text-muted-foreground">({{ r.system }})</span></button></li>
      </ul>
    </div>
  </section>
</template>
