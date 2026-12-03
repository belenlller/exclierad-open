<script setup>
import { computed, ref, watch } from 'vue';
import { Layers, Unlink, Link2 } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { requestJson } from '@/lib/http';
import { confirmDialog } from '@/composables/useDialogs';

// Estudios combinados bajo un mismo informe (matriz 2, renglones 14 y 25): combinar este servicio con
// otros del mismo paciente (otra modalidad u otro folio) y dividirlos. La regla vive en el servidor
// (App\Domain\Informes\ReportGroups); al firmar el principal, cada servicio combinado recibe su versión.
const props = defineProps({
  studyId: { type: Number, required: true },
  studyTypeId: { type: [Number, String], required: true },
  approved: Boolean,
});
const emit = defineEmits(['changed']);
const data = ref(null);
const open = ref(false);
const picked = ref([]);
const error = ref('');
const busy = ref(false);

async function load() {
  data.value = null; picked.value = []; error.value = '';
  const res = await requestJson(`/studies/${props.studyId}/report-group?study_type_id=${props.studyTypeId}`);
  data.value = res.ok ? res.data : null;
}
watch(() => [props.studyId, props.studyTypeId], load, { immediate: true });

const key = (c) => `${c.study_id}-${c.study_type_id}`;
const toggle = (c) => {
  const i = picked.value.findIndex((p) => key(p) === key(c));
  if (i >= 0) picked.value.splice(i, 1); else picked.value.push(c);
};

async function combine() {
  if (!picked.value.length) return;
  busy.value = true;
  const res = await requestJson(`/studies/${props.studyId}/report-group`, {
    method: 'POST',
    body: { study_type_id: Number(props.studyTypeId), members: picked.value.map((c) => ({ study_id: c.study_id, study_type_id: c.study_type_id })) },
  });
  busy.value = false;
  if (!res.ok) { error.value = res.errors.members || res.message; return; }
  open.value = false;
  await load();
  emit('changed');
}
async function separate(m) {
  if (!(await confirmDialog({ title: 'Separar del informe', message: `El folio ${m.folio} (${m.service}) se informará por separado. Lo ya firmado se conserva.`, confirmText: 'Separar' }))) return;
  const res = await requestJson(`/informes/combinaciones/${data.value.group.id}/separar`, { method: 'POST', body: { study_id: m.study_id, study_type_id: m.study_type_id } });
  if (!res.ok) { error.value = res.message; return; }
  await load();
  emit('changed');
}
async function dissolve() {
  if (!(await confirmDialog({ title: 'Deshacer combinación', message: 'Cada servicio se informará por separado. Lo ya firmado se conserva.', confirmText: 'Deshacer' }))) return;
  const res = await requestJson(`/informes/combinaciones/${data.value.group.id}/deshacer`, { method: 'POST' });
  if (!res.ok) { error.value = res.message; return; }
  await load();
  emit('changed');
}
const isMember = computed(() => data.value?.role === 'miembro');
</script>

<template>
  <div v-if="data" class="rounded-md border border-border px-3 py-2 text-sm" :class="isMember ? 'border-sky-200 bg-sky-50/60' : 'bg-card'">
    <!-- Este servicio se informa dentro de otro -->
    <div v-if="isMember" class="flex flex-wrap items-center gap-2 text-sky-800">
      <Layers class="h-4 w-4" />
      <span>Este servicio se informa en el informe combinado del folio <strong class="font-mono">{{ data.group.primary.folio }}</strong> ({{ data.group.primary.service }}).</span>
    </div>

    <!-- Este es el informe principal de una combinación -->
    <div v-else-if="data.role === 'principal'" class="space-y-1.5">
      <div class="flex flex-wrap items-center gap-2">
        <Layers class="h-4 w-4 text-primary" />
        <span class="font-medium text-foreground">Informe combinado</span>
        <span class="text-xs text-muted-foreground">Al firmarlo, cada servicio recibe su versión firmada.</span>
        <Button v-if="data.can_manage" size="sm" variant="ghost" class="ml-auto" @click="dissolve"><Unlink class="h-3.5 w-3.5" /> Deshacer</Button>
      </div>
      <ul class="space-y-1">
        <li v-for="m in data.group.members" :key="`${m.study_id}-${m.study_type_id}`" class="flex items-center gap-2 text-xs">
          <span class="font-mono tabular-nums">{{ m.folio }}</span> <span>{{ m.service }}</span>
          <span class="text-muted-foreground">{{ m.date }}</span>
          <button v-if="data.can_manage" type="button" class="ml-auto text-rose-700 underline-offset-2 hover:underline" @click="separate(m)">Separar</button>
        </li>
      </ul>
    </div>

    <!-- Sin combinación: ofrecer combinar con otros servicios del paciente -->
    <div v-else-if="data.can_manage && !approved" class="space-y-2">
      <button type="button" class="inline-flex items-center gap-1.5 text-xs font-medium text-muted-foreground hover:text-foreground" :aria-expanded="open" @click="open = !open">
        <Link2 class="h-3.5 w-3.5" /> Combinar con otro estudio del paciente en un mismo informe
      </button>
      <div v-if="open" class="space-y-2">
        <p v-if="!data.candidates.length" class="text-xs text-muted-foreground">No hay otros servicios de este paciente sin firmar para combinar.</p>
        <label v-for="c in data.candidates" :key="key(c)" class="flex items-center gap-2 text-xs">
          <input type="checkbox" :checked="picked.some((p) => key(p) === key(c))" @change="toggle(c)" />
          <span class="font-mono tabular-nums">{{ c.folio }}</span>
          <span class="rounded-md border border-border px-1.5 text-[10px]">{{ c.modality }}</span>
          <span>{{ c.service }}</span><span class="text-muted-foreground">{{ c.date }}</span>
        </label>
        <Button v-if="data.candidates.length" size="sm" :disabled="busy || !picked.length" @click="combine">
          <Layers class="h-3.5 w-3.5" /> Combinar en este informe
        </Button>
      </div>
    </div>
    <p v-if="error" role="alert" class="mt-1 text-xs text-rose-600">{{ error }}</p>
  </div>
</template>
