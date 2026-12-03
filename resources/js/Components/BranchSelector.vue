<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Building2 } from 'lucide-vue-next';

/**
 * Selector global de unidad de la barra superior (tomado de otro sistema de la familia). Guarda la selección en
 * sesión (POST /ui/unidad-activa; '' = todas) y recarga la página ya filtrada: ApplyActiveBranch
 * la aplica en cada GET. Solo quien ve todas y tiene más de una unidad ve el selector; los demás
 * ven su unidad como etiqueta, con su logotipo si la unidad tiene uno.
 */
const props = defineProps({
  branches: { type: Array, default: () => [] }, // [{ id, code, name, short_name, logo_url }]
  activeId: { type: [String, Number, null], default: null },
  allowAll: { type: Boolean, default: false },
});

const resolve = (v) => (v === '' || v === null || v === undefined ? '' : Number(v));
const selected = ref(resolve(props.activeId));
watch(() => props.activeId, (v) => { selected.value = resolve(v); });

const showSelect = computed(() => props.allowAll && props.branches.length > 1);
const current = computed(() => props.branches.find((b) => b.id === resolve(props.activeId)) ?? props.branches[0] ?? null);

function change() {
  router.post('/ui/unidad-activa', { branch_id: selected.value === '' ? null : selected.value }, { preserveScroll: true });
}
</script>

<template>
  <div v-if="showSelect" class="relative">
    <Building2 class="pointer-events-none absolute left-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--text-subtle)]" aria-hidden="true" />
    <select
      id="selector-unidad"
      v-model="selected"
      aria-label="Unidad activa"
      class="h-9 max-w-[240px] appearance-none rounded-md border border-input bg-card pl-8 pr-8 text-sm text-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
      @change="change"
    >
      <option value="">Todas las unidades</option>
      <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}{{ b.active === false ? ' (histórica, solo consulta)' : '' }}</option>
    </select>
  </div>
  <span
    v-else
    class="inline-flex h-9 items-center gap-1.5 rounded-md bg-teal-50 px-2.5 text-xs font-medium text-teal-700"
    :title="current?.name"
  >
    <img v-if="current?.logo_url" :src="current.logo_url" alt="" class="h-4 w-auto max-w-[64px] object-contain" />
    <Building2 v-else class="h-3.5 w-3.5" aria-hidden="true" />
    {{ current?.short_name ?? 'Sin unidad asignada' }}
  </span>
</template>
