<script setup>
// Copiar permisos (matriz 2, renglón 67): los ajustes de vistas de otra persona, y si se quiere su rol, pasan a
// esta cuenta y, opcionalmente, a más cuentas a la vez (grupo). Solo el Administrador; queda en bitácora.
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { Button } from '@/Components/ui/button';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { Copy } from 'lucide-vue-next';

const props = defineProps({
  target: { type: Object, required: true },
  users: { type: Array, default: () => [] },
});
const emit = defineEmits(['done']);

const sourceId = ref(null);
const copyRole = ref(false);
const extra = ref([]);
const busy = ref(false);
const others = computed(() => props.users.filter((u) => u.id !== props.target.id));

function copy() {
  if (!sourceId.value) return;
  busy.value = true;
  const targets = [props.target.id, ...extra.value].filter((id) => id !== sourceId.value);
  router.post('/configuracion/permisos/copiar', { source_user_id: sourceId.value, target_user_ids: targets, copy_role: copyRole.value }, {
    preserveScroll: true,
    onSuccess: () => emit('done'),
    onFinish: () => { busy.value = false; },
  });
}
</script>

<template>
  <details class="rounded-md border border-border p-3 text-xs" data-copy-permissions>
    <summary class="flex cursor-pointer items-center gap-1.5 font-medium text-foreground"><Copy class="h-3.5 w-3.5" /> Copiar permisos de otro usuario</summary>
    <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2">
      <div>
        <Label for="copy-source" class="text-xs">Copiar de</Label>
        <Select id="copy-source" v-model="sourceId">
          <option :value="null">Elegir…</option>
          <option v-for="u in others" :key="u.id" :value="u.id">{{ u.name }} · {{ u.role_label }}</option>
        </Select>
      </div>
      <div>
        <Label for="copy-extra" class="text-xs">Aplicar también a (grupo, opcional)</Label>
        <select id="copy-extra" v-model="extra" multiple class="h-20 w-full rounded-md border border-input bg-card px-2 text-xs">
          <option v-for="u in others" :key="u.id" :value="u.id" :disabled="u.id === sourceId">{{ u.name }}</option>
        </select>
      </div>
      <label class="flex items-center gap-2 sm:col-span-2"><input v-model="copyRole" type="checkbox" class="h-3.5 w-3.5 accent-teal-600" /> Copiar también el rol (nunca el de Administrador)</label>
      <p class="text-muted-foreground sm:col-span-2">Reemplaza los ajustes propios de {{ target.name }}<template v-if="extra.length"> y de {{ extra.length }} más</template> por los de la persona elegida. Queda en la bitácora.</p>
      <div class="flex justify-end sm:col-span-2"><Button type="button" size="sm" :disabled="busy || !sourceId" @click="copy">Copiar permisos</Button></div>
    </div>
  </details>
</template>
