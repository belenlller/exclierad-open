<script setup>
// Adquisición del estudio (matriz 2, renglones 47 y 48): tensión, dosis, producto dosis-área, filtro, foco,
// localización, bobinas y secuencias de RM, transductor y sedación; a mano o importados de la modalidad
// (cabeceras DICOM o MPPS). Muestra las mediciones del SR y los materiales consumidos con cantidad y unidad.
import { ref, watch } from 'vue';
import { requestJson } from '@/lib/http';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Activity, Download } from 'lucide-vue-next';
import AnatomyMap from '@/Components/Informes/AnatomyMap.vue';

const props = defineProps({ studyId: { type: Number, required: true }, readOnly: { type: Boolean, default: false } });
const data = ref(null);
const form = ref({});
const message = ref('');
const busy = ref(false);
const body = ref({ map: 'cuerpo', marks: [], suggested: false });

function apply(d) {
  data.value = d;
  form.value = Object.fromEntries(d.fields.map((f) => [f.key, f.value ?? '']));
  body.value = { ...(d.body || { map: 'cuerpo', marks: [], suggested: false }) };
}
async function load() {
  const res = await requestJson(`/estudios/${props.studyId}/adquisicion`);
  if (res.ok) apply(res.data);
}
watch(() => props.studyId, load, { immediate: true });

async function save() {
  busy.value = true;
  const payload = Object.fromEntries(Object.entries(form.value).map(([k, v]) => [k, v === '' ? null : v]));
  payload.body_map = body.value.map;
  payload.body_marks = body.value.marks;
  const res = await requestJson(`/estudios/${props.studyId}/adquisicion`, { method: 'PUT', body: payload });
  busy.value = false;
  message.value = res.ok ? 'Datos guardados.' : (Object.values(res.errors)[0] || res.message);
  if (res.ok) apply(res.data);
}
async function importDicom() {
  busy.value = true;
  const res = await requestJson(`/estudios/${props.studyId}/adquisicion/importar`, { method: 'POST' });
  busy.value = false;
  message.value = res.ok ? res.data.result.message : res.message;
  if (res.ok) apply(res.data);
}
</script>

<template>
  <details v-if="data" class="rounded-md border border-border p-3 text-sm" data-acquisition-panel>
    <summary class="flex cursor-pointer items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground">
      <Activity class="h-3.5 w-3.5" /> Adquisición, mediciones y materiales
      <span v-if="data.source" class="ml-1 normal-case text-muted-foreground">({{ data.source }})</span>
    </summary>
    <form class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3" @submit.prevent="save">
      <div v-for="f in data.fields" :key="f.key" :class="f.key === 'notes' || f.key === 'mr_sequences' ? 'sm:col-span-3' : ''">
        <Label :for="`acq-${f.key}`" class="text-xs">{{ f.label }}</Label>
        <Input :id="`acq-${f.key}`" v-model="form[f.key]" :disabled="readOnly" />
      </div>
      <div v-if="!readOnly" class="flex flex-wrap justify-end gap-2 sm:col-span-3">
        <Button v-if="data.has_images" type="button" size="sm" variant="secondary" :disabled="busy" @click="importDicom"><Download class="h-3.5 w-3.5" /> Importar de la modalidad</Button>
        <Button type="submit" size="sm" :disabled="busy">Guardar</Button>
      </div>
    </form>
    <p v-if="message" class="mt-1 text-xs text-muted-foreground" role="status">{{ message }}</p>
    <!-- Renglón 53: región corporal del procedimiento, en el mapa anatómico del generador de formularios. -->
    <div class="mt-3" data-body-region>
      <div class="mb-1 flex items-center gap-2 text-xs font-medium text-foreground">
        Región corporal
        <span v-if="body.suggested" class="font-normal text-muted-foreground">(propuesta por el nombre del estudio; guárdala o ajústala)</span>
        <select v-if="!readOnly" v-model="body.map" class="ml-auto h-7 rounded-md border border-input bg-card px-1 text-xs" aria-label="Mapa">
          <option value="cuerpo">Cuerpo</option><option value="mama">Mama</option><option value="mano">Mano</option><option value="pie">Pie</option>
        </select>
      </div>
      <AnatomyMap :map="body.map" :readonly="readOnly" :model-value="body.marks" @update:model-value="body.marks = $event; body.suggested = false" />
    </div>
    <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
      <div>
        <div class="text-xs font-medium text-foreground">Mediciones de la modalidad</div>
        <ul v-if="data.measurements.length" class="mt-1 space-y-0.5 text-xs">
          <li v-for="(m, i) in data.measurements" :key="i">{{ m.name }}: <span class="font-mono tabular-nums">{{ m.value }}</span> {{ m.unit }}</li>
        </ul>
        <p v-else class="mt-1 text-xs text-muted-foreground">Sin mediciones importadas.</p>
      </div>
      <div>
        <div class="text-xs font-medium text-foreground">Materiales consumidos</div>
        <ul v-if="data.materials.length || data.supplies.length" class="mt-1 space-y-0.5 text-xs">
          <li v-for="(m, i) in data.materials" :key="`inv-${i}`">{{ m.name }}: <span class="font-mono tabular-nums">{{ m.quantity }}</span> {{ m.unit }}</li>
          <li v-for="(m, i) in data.supplies" :key="`mpps-${i}`">{{ m.name }}: <span class="font-mono tabular-nums">{{ m.quantity }}</span> {{ m.unit }} <span class="text-muted-foreground">(modalidad)</span></li>
        </ul>
        <p v-else class="mt-1 text-xs text-muted-foreground">Sin materiales registrados.</p>
      </div>
    </div>
  </details>
</template>
