<script setup>
import { ref, watch } from 'vue';
import { FileSignature, Check, Circle } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { requestJson } from '@/lib/http';
import { confirmDialog } from '@/composables/useDialogs';

// Triple firma por servicio (matriz 2, renglón 60): muestra qué firmas pide el informe, cuáles ya
// tiene esta versión y ofrece firmar la que toca. La regla vive en el servidor (SigningProfile).
const props = defineProps({
  interpretationId: { type: [Number, null], default: null },
  approved: Boolean,
  dirty: Boolean,
});
const emit = defineEmits(['changed']);
const state = ref(null);
const error = ref('');
const busy = ref(false);

async function load() {
  state.value = null;
  error.value = '';
  if (!props.interpretationId) return;
  const res = await requestJson(`/interpretations/${props.interpretationId}/firmas`);
  state.value = res.ok ? res.data : null;
}
watch(() => [props.interpretationId, props.approved], load, { immediate: true });

const fmt = (iso) => (iso ? new Date(iso).toLocaleString('es-MX', { dateStyle: 'short', timeStyle: 'short' }) : '');

async function sign(level) {
  const label = level === 'elaboracion' ? 'elaboración' : 'revisión';
  if (props.dirty) { error.value = 'Guarda el informe antes de firmar: se firma la versión guardada.'; return; }
  if (!(await confirmDialog({ title: `Firmar ${label}`, message: `Firmas la ${label} de esta versión del informe. Si después se corrige, la versión nueva pide sus firmas otra vez.`, confirmText: 'Firmar' }))) return;
  busy.value = true;
  const res = await requestJson(`/interpretations/${props.interpretationId}/firmas/${level}`, { method: 'POST', body: { signature_ack: true } });
  busy.value = false;
  if (!res.ok) { error.value = res.message || res.errors.signature_ack; return; }
  await load();
  emit('changed');
}
</script>

<template>
  <div v-if="state && state.required > 1" class="space-y-2 rounded-md border border-border bg-muted/20 px-3 py-2">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs">
      <span class="font-medium text-foreground">Firmas del informe ({{ state.required }})</span>
      <span class="inline-flex items-center gap-1" :class="state.elaboracion ? 'text-emerald-700' : 'text-muted-foreground'">
        <Check v-if="state.elaboracion" class="h-3.5 w-3.5" /><Circle v-else class="h-3 w-3" />
        Elaboró<template v-if="state.elaboracion">: {{ state.elaboracion.user }} · <span class="font-mono tabular-nums">{{ fmt(state.elaboracion.at) }}</span></template>
      </span>
      <span v-if="state.required >= 3" class="inline-flex items-center gap-1" :class="state.revision ? 'text-emerald-700' : 'text-muted-foreground'">
        <Check v-if="state.revision" class="h-3.5 w-3.5" /><Circle v-else class="h-3 w-3" />
        Revisó<template v-if="state.revision">: {{ state.revision.user }} · <span class="font-mono tabular-nums">{{ fmt(state.revision.at) }}</span></template>
      </span>
      <span class="inline-flex items-center gap-1" :class="approved ? 'text-emerald-700' : 'text-muted-foreground'">
        <Check v-if="approved" class="h-3.5 w-3.5" /><Circle v-else class="h-3 w-3" /> Aprobó
      </span>
    </div>
    <div v-if="!approved && (state.can.elaboracion || state.can.revision)" class="flex flex-wrap gap-2">
      <Button v-if="state.can.elaboracion" type="button" size="sm" variant="secondary" :disabled="busy" @click="sign('elaboracion')">
        <FileSignature class="h-3.5 w-3.5" /> Firmar elaboración
      </Button>
      <Button v-if="state.can.revision" type="button" size="sm" variant="secondary" :disabled="busy" @click="sign('revision')">
        <FileSignature class="h-3.5 w-3.5" /> Firmar revisión
      </Button>
    </div>
    <p v-if="!approved && state.approval_blocker" class="text-xs text-amber-700">{{ state.approval_blocker }}</p>
    <p v-if="error" role="alert" class="text-xs text-rose-600">{{ error }}</p>
  </div>
</template>
