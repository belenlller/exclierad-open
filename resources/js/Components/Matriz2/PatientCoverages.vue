<script setup>
// Coberturas del paciente (matriz 2, renglones 57 y 58): convenio, número de la credencial del asegurado y el
// titular del seguro cuando no es el paciente. Con la credencial capturada, el lector de códigos de la lista
// de trabajo encuentra al paciente; con el titular, la búsqueda de personas lo encuentra por el nombre del titular.
import { ref, watch } from 'vue';
import { requestJson } from '@/lib/http';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select } from '@/Components/ui/select';
import { IdCard, Trash2 } from 'lucide-vue-next';

const props = defineProps({ patientId: { type: Number, required: true } });

const coverages = ref([]);
const payers = ref([]);
const relationships = ref([]);
const form = ref({ payer_id: null, member_number: '', holder_name: '', holder_relationship: 'titular', holder_curp: '', valid_until: '' });
const error = ref('');

async function load() {
  const res = await requestJson(`/pacientes/${props.patientId}/coberturas`);
  if (res.ok) { coverages.value = res.data.coverages; payers.value = res.data.payers; relationships.value = res.data.relationships; }
}
watch(() => props.patientId, load, { immediate: true });

async function add() {
  error.value = '';
  const body = Object.fromEntries(Object.entries(form.value).map(([k, v]) => [k, v === '' ? null : v]));
  const res = await requestJson(`/pacientes/${props.patientId}/coberturas`, { method: 'POST', body });
  if (!res.ok) { error.value = Object.values(res.errors)[0] || res.message; return; }
  form.value = { payer_id: null, member_number: '', holder_name: '', holder_relationship: 'titular', holder_curp: '', valid_until: '' };
  load();
}
async function remove(c) {
  await requestJson(`/pacientes/${props.patientId}/coberturas/${c.id}`, { method: 'DELETE' });
  load();
}
</script>

<template>
  <section class="space-y-2 rounded-md border border-border p-3" data-patient-coverages>
    <div class="flex items-center gap-1.5 text-xs font-medium uppercase tracking-wide text-muted-foreground"><IdCard class="h-3.5 w-3.5" /> Seguro y titular</div>
    <ul v-if="coverages.length" class="space-y-1">
      <li v-for="c in coverages" :key="c.id" class="flex items-center justify-between gap-2 rounded-md border border-border px-2 py-1 text-xs">
        <span>{{ c.payer || 'Sin convenio' }}<template v-if="c.member_number"> · credencial <span class="font-mono">{{ c.member_number }}</span></template> · {{ c.holder_label }}</span>
        <Button type="button" variant="ghost" size="icon" :aria-label="`Quitar cobertura ${c.member_number || ''}`" @click="remove(c)"><Trash2 class="h-3.5 w-3.5" /></Button>
      </li>
    </ul>
    <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
      <div>
        <Label for="cov-payer" class="text-xs">Convenio</Label>
        <Select id="cov-payer" v-model="form.payer_id">
          <option :value="null">Sin convenio</option>
          <option v-for="p in payers" :key="p.id" :value="p.id">{{ p.name }}</option>
        </Select>
      </div>
      <div>
        <Label for="cov-member" class="text-xs">Número de credencial</Label>
        <Input id="cov-member" v-model="form.member_number" maxlength="60" />
      </div>
      <div>
        <Label for="cov-rel" class="text-xs">El paciente es</Label>
        <Select id="cov-rel" v-model="form.holder_relationship">
          <option v-for="r in relationships" :key="r.value" :value="r.value">{{ r.label }}</option>
        </Select>
      </div>
      <div class="sm:col-span-2">
        <Label for="cov-holder" class="text-xs">Nombre del titular del seguro</Label>
        <Input id="cov-holder" v-model="form.holder_name" maxlength="160" />
      </div>
      <div>
        <Label for="cov-curp" class="text-xs">CURP del titular</Label>
        <Input id="cov-curp" v-model="form.holder_curp" maxlength="18" />
      </div>
    </div>
    <p v-if="error" class="text-xs text-rose-600" role="alert">{{ error }}</p>
    <div class="flex justify-end"><Button type="button" size="sm" variant="secondary" @click="add">Agregar cobertura</Button></div>
  </section>
</template>
