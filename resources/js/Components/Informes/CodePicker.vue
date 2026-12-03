<script setup>
import { ref, watch } from 'vue';
import { X } from 'lucide-vue-next';
import { requestJson } from '@/lib/http';

// Códigos ligados a una plantilla o frase (cédula 125 y 142): BI-RADS, CIE-10, CIE-11 o ACR.
const props = defineProps({ modelValue: { type: Array, default: () => [] }, disabled: Boolean });
const emit = defineEmits(['update:modelValue']);
const system = ref('BIRADS');
const q = ref('');
const results = ref([]);
const notLoaded = ref(false);
let timer = null;

async function search() {
  const res = await requestJson(`/report-codes/search?system=${system.value}&q=${encodeURIComponent(q.value.trim())}`);
  results.value = res.ok ? res.data.results : [];
  notLoaded.value = res.ok && !res.data.loaded;
}
watch([system, q], () => { clearTimeout(timer); timer = setTimeout(search, 250); }, { immediate: true });

function add(c) {
  const list = props.modelValue || [];
  if (list.some((x) => x.system === c.system && x.code === c.code)) return;
  emit('update:modelValue', [...list, c]);
}
const remove = (i) => emit('update:modelValue', (props.modelValue || []).filter((_, idx) => idx !== i));
</script>

<template>
  <div class="space-y-2">
    <div class="flex flex-wrap gap-1.5">
      <span v-for="(c, i) in modelValue" :key="`${c.system}-${c.code}`" class="inline-flex items-center gap-1 rounded-md bg-sky-50 px-2 py-0.5 text-xs text-sky-700">
        <span class="font-medium">{{ c.system }} {{ c.code }}</span><span class="text-sky-700/80">{{ c.description }}</span>
        <button v-if="!disabled" type="button" :aria-label="`Quitar ${c.system} ${c.code}`" @click="remove(i)"><X class="h-3 w-3" /></button>
      </span>
      <span v-if="!modelValue?.length" class="text-xs text-muted-foreground">Sin códigos ligados.</span>
    </div>
    <div v-if="!disabled" class="flex gap-2">
      <select v-model="system" class="h-8 rounded-md border border-input bg-card px-2 text-xs" aria-label="Sistema de codificación">
        <option value="BIRADS">BI-RADS</option><option value="CIE10">CIE-10</option><option value="CIE11">CIE-11</option><option value="ACR">ACR</option>
      </select>
      <input v-model="q" placeholder="Buscar código o descripción" class="h-8 w-full rounded-md border border-input bg-card px-2 text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
    </div>
    <p v-if="!disabled && notLoaded" class="text-xs text-amber-700">
      El catálogo ACR no viene incluido por su licencia. Se carga con el archivo del hospital (php artisan informes:cargar-codigos ACR archivo.csv).
    </p>
    <ul v-if="!disabled && results.length" class="max-h-40 overflow-y-auto rounded-md border border-border text-xs">
      <li v-for="r in results" :key="r.code">
        <button type="button" class="flex w-full gap-2 px-2 py-1 text-left hover:bg-muted" @click="add(r)">
          <span class="font-mono">{{ r.code }}</span><span class="text-muted-foreground">{{ r.description }}</span>
        </button>
      </li>
    </ul>
  </div>
</template>
