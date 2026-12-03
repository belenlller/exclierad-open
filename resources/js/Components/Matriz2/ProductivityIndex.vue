<script setup>
// Índice de productividad del usuario (matriz 2, renglón 46): barras con los estudios de hoy por estado de la
// prueba. La persona elige qué estados ve y si cuenta lo suyo o lo de su unidad; se guarda en el servidor.
import { ref, watch } from 'vue';
import { requestJson } from '@/lib/http';
import { Button } from '@/Components/ui/button';
import { Settings2 } from 'lucide-vue-next';

const props = defineProps({ data: { type: Object, default: null } });
const current = ref(props.data);
watch(() => props.data, (d) => { current.value = d; });
const editing = ref(false);
const form = ref({ states: [], scope: 'mine' });
function edit() {
  form.value = { states: [...(current.value?.config?.states || [])], scope: current.value?.config?.scope || 'mine' };
  editing.value = true;
}
async function save() {
  const res = await requestJson('/inicio/productividad', { method: 'PUT', body: form.value });
  if (res.ok) { current.value = res.data; editing.value = false; }
}
const max = () => Math.max(1, ...(current.value?.serie || []).map((r) => r.count));
</script>

<template>
  <div data-productivity-index>
    <div class="mb-2 flex items-center justify-between text-[11px] text-muted-foreground">
      <span>Hoy · {{ current?.config?.scope === 'mine' ? 'mis estudios' : 'mi unidad' }}</span>
      <Button variant="ghost" size="sm" aria-label="Configurar índice" @click="editing ? (editing = false) : edit()"><Settings2 class="h-3.5 w-3.5" /></Button>
    </div>
    <form v-if="editing" class="mb-3 space-y-2 rounded-md border border-border p-2 text-xs" @submit.prevent="save">
      <div class="flex flex-wrap gap-2">
        <label v-for="o in current?.options || []" :key="o.value" class="inline-flex items-center gap-1">
          <input v-model="form.states" type="checkbox" :value="o.value" class="h-3.5 w-3.5 accent-teal-600" /> {{ o.label }}
        </label>
      </div>
      <div class="flex gap-3">
        <label class="inline-flex items-center gap-1"><input v-model="form.scope" type="radio" value="mine" /> Mis estudios</label>
        <label class="inline-flex items-center gap-1"><input v-model="form.scope" type="radio" value="unit" /> Mi unidad</label>
      </div>
      <div class="flex justify-end"><Button type="submit" size="sm" :disabled="!form.states.length">Guardar</Button></div>
    </form>
    <div class="space-y-1.5 py-1">
      <div v-for="r in current?.serie || []" :key="r.state" class="flex items-center gap-2 text-xs">
        <span class="w-28 shrink-0 truncate text-foreground">{{ r.name }}</span>
        <div class="h-3 flex-1 rounded bg-muted"><div class="h-full rounded bg-primary" :style="{ width: (r.count / max()) * 100 + '%' }" /></div>
        <span class="w-8 shrink-0 text-right font-mono tabular-nums text-muted-foreground">{{ r.count }}</span>
      </div>
    </div>
  </div>
</template>
