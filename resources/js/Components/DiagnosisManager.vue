<script setup>
import { ref, watch, computed } from 'vue';
import { Search, X, Plus, Stethoscope } from 'lucide-vue-next';
import { requestJson } from '@/lib/http';

// Diagnósticos CIE-10/CIE-11/PERSONAL ilimitados (código + título).
const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

// Solo objetos válidos (con code): blinda contra data legacy mal formada (strings, etc.)
// que antes se iteraba carácter por carácter y pintaba chips rotos.
const items = computed(() =>
  (Array.isArray(props.modelValue) ? props.modelValue : []).filter((d) => d && typeof d === 'object' && d.code)
);

const query = ref('');
const results = ref([]);
const loading = ref(false);
const open = ref(false);
const error = ref(''); // mensaje real del servidor (validación, permisos, red)
let timer = null;

const badgeClass = (t) => t === 'CIE10'
  ? 'bg-sky-50 text-sky-700'
  : t === 'CIE11' ? 'bg-emerald-50 text-emerald-700' : 'bg-muted text-muted-foreground';

watch(query, (val) => {
  clearTimeout(timer);
  if (!val || val.trim().length < 2) { results.value = []; open.value = false; return; }
  loading.value = true;
  timer = setTimeout(async () => {
    const res = await requestJson(`/medical-catalogs/search?q=${encodeURIComponent(val.trim())}&limit=25`);
    results.value = res.ok ? (res.data?.results ?? []) : [];
    error.value = res.ok ? '' : res.message;
    open.value = true;
    loading.value = false;
  }, 300);
});

function add(item) {
  const list = props.modelValue ?? [];
  if (list.some((d) => d.medical_catalog_id === item.id || (d.code === item.code && d.code_system))) return;
  const sys = item.type === 'CIE10' ? 'icd10' : item.type === 'CIE11' ? 'icd11' : 'custom';
  emit('update:modelValue', [...list, {
    medical_catalog_id: item.id, code: item.code, description: item.description,
    code_system: sys, type: item.type, is_primary: list.length === 0,
  }]);
  query.value = ''; results.value = []; open.value = false;
}
function remove(i) {
  const list = [...props.modelValue];
  list.splice(i, 1);
  if (list.length && !list.some((d) => d.is_primary)) list[0].is_primary = true;
  emit('update:modelValue', list);
}
function setPrimary(i) {
  emit('update:modelValue', props.modelValue.map((d, idx) => ({ ...d, is_primary: idx === i })));
}
async function createPersonal() {
  if (query.value.trim().length < 2) return;
  const res = await requestJson('/medical-catalogs', { method: 'POST', body: { description: query.value.trim() } });
  error.value = res.ok ? '' : (res.errors.description || res.message);
  if (res.ok && res.data?.catalog) add(res.data.catalog);
}
</script>

<template>
  <div class="space-y-2">
    <div class="relative">
      <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
      <input
        v-model="query" :disabled="disabled" placeholder="Buscar diagnóstico CIE-10 / CIE-11 (ej. cefalea)…"
        class="h-9 w-full rounded-md border border-input bg-card pl-9 pr-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
        @focus="results.length && (open = true)"
      />
      <div v-if="open && (results.length || query.trim().length >= 2)" class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border border-border bg-card shadow-lg">
        <button
          v-for="r in results" :key="r.id" type="button"
          class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-muted"
          @click="add(r)"
        >
          <span :class="['shrink-0 rounded px-1.5 py-0.5 text-[10px] font-semibold', badgeClass(r.type)]">{{ r.type === 'PERSONAL' ? 'PERS' : r.type.replace('CIE', 'CIE-') }}</span>
          <span class="shrink-0 font-mono text-xs font-semibold text-foreground">{{ r.code }}</span>
          <span class="truncate text-muted-foreground">{{ r.description }}</span>
        </button>
        <div v-if="!loading && !results.length" class="px-3 py-2">
          <button type="button" class="flex items-center gap-1.5 text-sm text-primary hover:underline" @click="createPersonal">
            <Plus class="h-3.5 w-3.5" /> Guardar "{{ query.trim() }}" como diagnóstico personal
          </button>
        </div>
        <div v-if="loading" class="px-3 py-2 text-xs text-muted-foreground">Buscando…</div>
      </div>
    </div>
    <p v-if="error" class="text-xs text-rose-600">{{ error }}</p>

    <div v-if="items.length" class="space-y-1.5">
      <div class="flex items-center gap-1.5 text-[11px] font-medium text-muted-foreground">
        <Stethoscope class="h-3.5 w-3.5" /> {{ items.length }} diagnóstico{{ items.length === 1 ? '' : 's' }}
      </div>
      <div class="flex flex-wrap content-start gap-1.5 overflow-y-auto rounded-md border border-border/60 bg-muted/20 p-2" :class="items.length > 8 ? 'max-h-44' : ''">
        <span
          v-for="(d, i) in items" :key="d.code + '-' + i"
          class="inline-flex max-w-full items-center gap-1.5 rounded-md border border-border bg-card px-2 py-1 text-xs"
          :class="d.is_primary ? 'border-primary/50 ring-1 ring-primary/20' : ''"
        >
          <span :class="['shrink-0 rounded px-1 py-0.5 text-[9px] font-semibold', badgeClass(d.type)]">{{ d.type === 'PERSONAL' ? 'PERS' : (d.type || '').replace('CIE', 'CIE-') }}</span>
          <span class="shrink-0 font-mono font-semibold text-foreground">{{ d.code }}</span>
          <span class="truncate text-muted-foreground">{{ d.description }}</span>
          <button v-if="!d.is_primary && !disabled" type="button" title="Marcar como principal" class="shrink-0 text-[10px] text-muted-foreground hover:text-primary" @click="setPrimary(i)">★</button>
          <span v-if="d.is_primary" class="shrink-0 text-[10px] font-medium text-primary">principal</span>
          <button v-if="!disabled" type="button" class="shrink-0 text-muted-foreground hover:text-rose-600" @click="remove(i)"><X class="h-3 w-3" /></button>
        </span>
      </div>
    </div>
    <p v-else class="text-xs text-muted-foreground">Sin diagnósticos. Busca y selecciona (ilimitados).</p>
  </div>
</template>
