<script setup>
import { ref, reactive, watch } from 'vue';
import { Search, UserPlus, Check, X, User } from 'lucide-vue-next';

const DEFAULT_REGIMES = [
  { value: '616', label: '616 - Sin obligaciones fiscales' },
  { value: '612', label: '612 - Personas Físicas Actividad Empresarial y Profesional' },
  { value: '605', label: '605 - Sueldos y Salarios' },
  { value: '601', label: '601 - General de Ley Personas Morales' },
  { value: '626', label: '626 - Régimen Simplificado de Confianza (RESICO)' },
  { value: '603', label: '603 - Personas Morales con Fines no Lucrativos' },
];
const DEFAULT_USES = [
  { value: 'G03', label: 'G03 - Gastos en general' },
  { value: 'D01', label: 'D01 - Honorarios médicos y gastos hospitalarios' },
  { value: 'S01', label: 'S01 - Sin efectos fiscales' },
  { value: 'P01', label: 'P01 - Por definir' },
];

const props = defineProps({
  regimes: { type: Array, default: () => [] },
  cfdiUses: { type: Array, default: () => [] },
  // Paciente para prellenar (cliente = paciente): { full_name, id, email }
  patient: { type: Object, default: null },
  payerId: { type: Number, default: null },
});

const regimes = props.regimes.length ? props.regimes : DEFAULT_REGIMES;
const cfdiUses = props.cfdiUses.length ? props.cfdiUses : DEFAULT_USES;

// v-model: { client_id } | { client: {...} } | null
const selection = defineModel({ default: null });

const mode = ref('search'); // 'search' | 'new'
const query = ref('');
const results = ref([]);
const searching = ref(false);
const chosen = ref(null);

const form = reactive({
  legal_name: '',
  tax_id: '',
  tax_system: '616',
  zip: '',
  email: '',
  default_cfdi_use: 'G03',
  patient_id: props.patient?.id ?? null,
  payer_id: props.payerId ?? null,
});

let timer = null;
function onSearch() {
  clearTimeout(timer);
  timer = setTimeout(async () => {
    if (query.value.trim().length < 2) { results.value = []; return; }
    searching.value = true;
    try {
      const r = await fetch(`/clients?q=${encodeURIComponent(query.value)}`, { headers: { Accept: 'application/json' } });
      results.value = await r.json();
    } finally { searching.value = false; }
  }, 250);
}

function pick(c) {
  chosen.value = c;
  selection.value = { client_id: c.id };
}

function clearChosen() {
  chosen.value = null;
  selection.value = null;
}

function usePatientData() {
  if (!props.patient) return;
  form.legal_name = (props.patient.full_name || '').toUpperCase();
  form.email = props.patient.email || '';
  form.patient_id = props.patient.id;
}

// Al editar el formulario nuevo, emite el payload de cliente nuevo.
watch(form, () => {
  if (mode.value === 'new') {
    selection.value = { client: { ...form } };
  }
}, { deep: true });

function setMode(m) {
  mode.value = m;
  if (m === 'new') { chosen.value = null; selection.value = { client: { ...form } }; }
  else { selection.value = chosen.value ? { client_id: chosen.value.id } : null; }
}
</script>

<template>
  <div class="space-y-3">
    <!-- Conmutador -->
    <div class="flex gap-2">
      <button type="button" @click="setMode('search')"
        :class="['flex-1 rounded-md border px-3 py-2 text-sm font-medium transition-colors', mode === 'search' ? 'border-primary bg-teal-50 text-primary' : 'border-border text-muted-foreground hover:border-primary']">
        <Search class="mr-1 inline h-4 w-4" /> Cliente existente
      </button>
      <button type="button" @click="setMode('new')"
        :class="['flex-1 rounded-md border px-3 py-2 text-sm font-medium transition-colors', mode === 'new' ? 'border-primary bg-teal-50 text-primary' : 'border-border text-muted-foreground hover:border-primary']">
        <UserPlus class="mr-1 inline h-4 w-4" /> Nuevo cliente
      </button>
    </div>

    <!-- Buscar existente -->
    <div v-if="mode === 'search'">
      <div v-if="chosen" class="flex items-center justify-between rounded-md border border-primary bg-teal-50/60 px-3 py-2">
        <div class="flex items-center gap-2 text-sm">
          <Check class="h-4 w-4 text-primary" />
          <span class="font-medium text-foreground">{{ chosen.legal_name }}</span>
          <span class="font-mono text-xs text-muted-foreground">{{ chosen.tax_id }}</span>
        </div>
        <button type="button" @click="clearChosen" class="text-muted-foreground hover:text-foreground"><X class="h-4 w-4" /></button>
      </div>
      <template v-else>
        <div class="relative">
          <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
          <input v-model="query" @input="onSearch" type="text" placeholder="Buscar por RFC o razón social…"
            class="h-9 w-full rounded-md border border-input bg-card pl-9 pr-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
        </div>
        <div v-if="results.length" class="mt-1 max-h-44 overflow-auto rounded-md border border-border">
          <button v-for="c in results" :key="c.id" type="button" @click="pick(c)"
            class="flex w-full items-center justify-between border-b border-border/60 px-3 py-2 text-left last:border-0 hover:bg-muted">
            <span class="text-sm text-foreground">{{ c.legal_name }}</span>
            <span class="font-mono text-xs text-muted-foreground">{{ c.tax_id }}</span>
          </button>
        </div>
        <p v-else-if="query.length >= 2 && !searching" class="mt-1 text-xs text-muted-foreground">Sin resultados. Usa "Nuevo cliente".</p>
      </template>
    </div>

    <!-- Nuevo cliente -->
    <div v-else class="space-y-2">
      <button v-if="patient" type="button" @click="usePatientData"
        class="flex items-center gap-1 text-xs font-medium text-primary hover:underline">
        <User class="h-3.5 w-3.5" /> Usar datos del paciente ({{ patient.full_name }})
      </button>
      <div class="grid grid-cols-2 gap-2">
        <label class="col-span-2 block">
          <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Razón social (como en el SAT)</span>
          <input v-model="form.legal_name" type="text" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
        </label>
        <label class="block">
          <span class="mb-0.5 block text-xs font-medium text-muted-foreground">RFC</span>
          <input v-model="form.tax_id" type="text" maxlength="13" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm uppercase focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
        </label>
        <label class="block">
          <span class="mb-0.5 block text-xs font-medium text-muted-foreground">CP fiscal</span>
          <input v-model="form.zip" type="text" maxlength="5" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
        </label>
        <label class="block">
          <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Régimen fiscal</span>
          <select v-model="form.tax_system" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
            <option v-for="r in regimes" :key="r.value" :value="r.value">{{ r.label }}</option>
          </select>
        </label>
        <label class="block">
          <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Uso CFDI</span>
          <select v-model="form.default_cfdi_use" class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
            <option v-for="u in cfdiUses" :key="u.value" :value="u.value">{{ u.label }}</option>
          </select>
        </label>
        <label class="col-span-2 block">
          <span class="mb-0.5 block text-xs font-medium text-muted-foreground">Correo (para enviar el CFDI)</span>
          <input v-model="form.email" type="email" class="h-9 w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
        </label>
      </div>
    </div>
  </div>
</template>
