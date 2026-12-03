<script setup>
// Aviso de estudio abierto por otra persona (matriz 2, renglón 12): late cada 30 s mientras el estudio está en
// pantalla y avisa quién más lo tiene abierto, dónde y desde cuándo. No bloquea: solo informa.
import { onBeforeUnmount, ref, watch } from 'vue';
import { requestJson, xsrfToken } from '@/lib/http';
import { Users } from 'lucide-vue-next';

const props = defineProps({
  studyId: { type: Number, required: true },
  context: { type: String, default: 'interpretacion' },
});

const others = ref([]);
let timer = null;

async function beat() {
  const res = await requestJson(`/estudios/${props.studyId}/presencia`, { method: 'POST', body: { context: props.context } });
  others.value = res.ok ? res.data.others || [] : [];
}

// Al salir del estudio se avisa al servidor; `keepalive` deja salir la petición aunque la página se cierre.
function leave(id) {
  if (!id) return;
  fetch(`/estudios/${id}/presencia?context=${encodeURIComponent(props.context)}`, {
    method: 'DELETE', credentials: 'same-origin', keepalive: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
  }).catch(() => {});
}

function start() {
  clearInterval(timer);
  others.value = [];
  beat();
  timer = setInterval(beat, 30000);
}

watch(() => props.studyId, (id, old) => { leave(old); start(); }, { immediate: true });
const onUnload = () => leave(props.studyId);
window.addEventListener('pagehide', onUnload);
onBeforeUnmount(() => {
  clearInterval(timer);
  window.removeEventListener('pagehide', onUnload);
  leave(props.studyId);
});

const fmt = (iso) => new Date(iso).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' });
</script>

<template>
  <div
    v-if="others.length"
    class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800"
    role="status"
    data-presence-alert
  >
    <Users class="mt-0.5 h-3.5 w-3.5 shrink-0" />
    <div>
      <span class="font-medium">Este estudio también lo tiene abierto:</span>
      <span v-for="(o, i) in others" :key="`${o.user_id}-${o.context}`">
        {{ i ? '; ' : ' ' }}{{ o.name }}<span v-if="o.role"> ({{ o.role }})</span> en {{ o.context }} desde las <span class="font-mono tabular-nums">{{ fmt(o.since) }}</span>
      </span>.
      <span class="block text-amber-700">Puedes seguir trabajando; coordina con esa persona para no duplicar cambios.</span>
    </div>
  </div>
</template>
