<script setup>
import { computed, ref } from 'vue';
import { Folder, FileText, Quote, Globe, Lock } from 'lucide-vue-next';

// Árbol de plantillas y frases (cédula 117): tres grupos (institucionales, mías y públicas de colegas)
// y, dentro, las carpetas que cada quien escribe como «Mama/Tamizaje».
const props = defineProps({
  templates: { type: Array, default: () => [] },
  selectedId: { type: [Number, null], default: null },
  kind: { type: String, default: '' }, // '' = todas; 'plantilla' o 'frase'
});
const emit = defineEmits(['select']);
const filter = ref('');

const groups = computed(() => {
  const term = filter.value.trim().toLowerCase();
  const list = props.templates.filter((t) => (!props.kind || t.kind === props.kind)
    && (!term || `${t.name} ${t.folder || ''} ${t.body || ''}`.toLowerCase().includes(term)));
  const defs = [
    ['Institucionales', list.filter((t) => t.scope === 'global')],
    ['Mías', list.filter((t) => t.mine)],
    ['Públicas de colegas', list.filter((t) => t.scope === 'personal' && !t.mine)],
  ];
  return defs.filter(([, items]) => items.length).map(([label, items]) => ({ label, nodes: buildTree(items) }));
});

// Árbol plano en filas con profundidad, para pintarlo sin recursión de componentes.
function buildTree(items) {
  const root = { folders: {}, items: [] };
  for (const t of items) {
    let node = root;
    for (const part of (t.folder || '').split('/').map((p) => p.trim()).filter(Boolean)) {
      node.folders[part] ??= { folders: {}, items: [] };
      node = node.folders[part];
    }
    node.items.push(t);
  }
  const rows = [];
  const walk = (node, depth) => {
    for (const name of Object.keys(node.folders).sort((a, b) => a.localeCompare(b, 'es'))) {
      rows.push({ type: 'folder', name, depth, key: `${depth}-${name}-${rows.length}` });
      walk(node.folders[name], depth + 1);
    }
    for (const t of node.items.sort((a, b) => a.name.localeCompare(b.name, 'es'))) rows.push({ type: 'item', t, depth, key: `t-${t.id}` });
  };
  walk(root, 0);
  return rows;
}
</script>

<template>
  <div class="space-y-2">
    <input v-model="filter" placeholder="Buscar en plantillas y frases" aria-label="Buscar en plantillas y frases"
           class="h-8 w-full rounded-md border border-input bg-card px-2 text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
    <p v-if="!groups.length" class="text-xs text-muted-foreground">Sin plantillas ni frases.</p>
    <div v-for="g in groups" :key="g.label">
      <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ g.label }}</p>
      <ul class="text-sm" role="tree">
        <li v-for="row in g.nodes" :key="row.key" :style="{ paddingLeft: `${row.depth * 14}px` }" role="treeitem">
          <span v-if="row.type === 'folder'" class="flex items-center gap-1.5 py-0.5 text-xs font-medium text-muted-foreground">
            <Folder class="h-3.5 w-3.5" /> {{ row.name }}
          </span>
          <button v-else type="button"
                  :class="['flex w-full items-center gap-1.5 rounded-md px-1.5 py-1 text-left hover:bg-muted', selectedId === row.t.id ? 'bg-teal-50 text-foreground' : 'text-foreground']"
                  @click="emit('select', row.t)">
            <Quote v-if="row.t.kind === 'frase'" class="h-3.5 w-3.5 shrink-0 text-sky-600" />
            <FileText v-else class="h-3.5 w-3.5 shrink-0 text-muted-foreground" />
            <span class="truncate">{{ row.t.name }}</span>
            <span v-if="row.t.codes?.length" class="ml-auto shrink-0 font-mono text-[10px] text-sky-700">{{ row.t.codes.map((c) => `${c.system} ${c.code}`).join(', ') }}</span>
            <Globe v-if="row.t.scope === 'personal' && row.t.is_public" class="h-3 w-3 shrink-0 text-muted-foreground" aria-label="Pública" />
            <Lock v-else-if="row.t.scope === 'personal'" class="h-3 w-3 shrink-0 text-muted-foreground" aria-label="Privada" />
          </button>
        </li>
      </ul>
    </div>
  </div>
</template>
