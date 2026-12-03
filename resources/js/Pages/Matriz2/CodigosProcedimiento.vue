<script setup>
// Códigos de procedimientos CIE-9-MC y CIE-10 (matriz 2, renglón 59): carga del catálogo por archivo CSV (código,
// descripción) y códigos por omisión de cada tipo de estudio. El catálogo no viene en el sistema: lo carga la
// institución con la edición que tenga.
import { ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { ListOrdered } from 'lucide-vue-next';

const props = defineProps({ systems: { type: Array, default: () => [] }, studyTypes: { type: Array, default: () => [] } });
const importForm = useForm({ system: props.systems[0]?.value ?? 'CIE9MC', file: null });
const doImport = () => importForm.post('/catalogos/procedimientos-cie/importar', { forceFormData: true, preserveScroll: true });
const drafts = ref(Object.fromEntries(props.studyTypes.map((t) => [t.id, t.codes.join(', ')])));
function saveType(t) {
  const codes = drafts.value[t.id].split(/[\s,;]+/).map((c) => c.trim().toUpperCase()).filter(Boolean)
    .map((c) => (c.includes(':') ? c : `CIE9MC:${c}`));
  router.put(`/catalogos/procedimientos-cie/tipos/${t.id}`, { codes }, { preserveScroll: true });
}
</script>

<template>
  <Head title="Códigos de procedimientos" />
  <AppLayout>
    <div class="mx-auto max-w-5xl space-y-4 p-4">
      <Card>
        <CardHeader><CardTitle class="flex items-center gap-2"><ListOrdered class="h-[18px] w-[18px] text-primary" /> Catálogo de procedimientos CIE-9-MC y CIE-10</CardTitle></CardHeader>
        <CardContent class="space-y-3 text-sm">
          <p class="text-xs text-muted-foreground">Carga un archivo CSV con dos columnas: código y descripción. Cada carga agrega o actualiza códigos; no borra los anteriores.</p>
          <ul class="text-xs"><li v-for="s in systems" :key="s.value">{{ s.label }}: <span class="font-mono tabular-nums">{{ s.count }}</span> códigos</li></ul>
          <form class="flex flex-wrap items-end gap-2" @submit.prevent="doImport">
            <div><Label for="pc-system" class="text-xs">Sistema</Label><Select id="pc-system" v-model="importForm.system"><option v-for="s in systems" :key="s.value" :value="s.value">{{ s.label }}</option></Select></div>
            <div><Label for="pc-file" class="text-xs">Archivo CSV</Label><input id="pc-file" type="file" accept=".csv,text/csv,text/plain" class="block text-xs" @change="importForm.file = $event.target.files?.[0] ?? null" /></div>
            <Button type="submit" size="sm" :disabled="!importForm.file || importForm.processing">Cargar</Button>
          </form>
          <p v-if="Object.keys(importForm.errors).length" class="text-xs text-rose-600">{{ Object.values(importForm.errors)[0] }}</p>
        </CardContent>
      </Card>
      <Card>
        <CardHeader><CardTitle class="text-sm">Códigos por tipo de estudio</CardTitle></CardHeader>
        <CardContent>
          <p class="mb-2 text-xs text-muted-foreground">Escribe los códigos separados por coma, con su sistema (CIE9MC:88.01 o CIE10PCS:BW00ZZZ). Sin sistema se toma CIE-9-MC. Se proponen al registrar cada estudio.</p>
          <ul class="divide-y divide-border">
            <li v-for="t in studyTypes" :key="t.id" class="flex flex-wrap items-center gap-2 py-1.5 text-sm">
              <span class="w-64 shrink-0 truncate">{{ t.name }}</span>
              <Input v-model="drafts[t.id]" class="min-w-0 flex-1" :aria-label="`Códigos de ${t.name}`" />
              <Button size="sm" variant="secondary" @click="saveType(t)">Guardar</Button>
            </li>
          </ul>
        </CardContent>
      </Card>
    </div>
  </AppLayout>
</template>
