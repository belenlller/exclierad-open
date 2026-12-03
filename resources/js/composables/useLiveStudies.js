import { onBeforeUnmount, onMounted, ref } from 'vue';
import { requestJson } from '@/lib/http';

// Estado en línea de los estudios de la bandeja (cédula 68): cada `intervalMs` pregunta al servidor
// por el estado actual y las notas nuevas de los estudios visibles. Pausa con la pestaña oculta.
export function useLiveStudies(getIds, { intervalMs = 20000 } = {}) {
  const statuses = ref({});   // id → { status, label }
  const newNotes = ref({});   // id → número de notas nuevas desde la última consulta
  const lastSync = ref(null);
  let since = new Date().toISOString();
  let timer = null;

  async function tick() {
    if (document.hidden) return;
    const ids = getIds();
    if (!ids.length) return;
    const qs = ids.slice(0, 500).map((id) => `ids[]=${encodeURIComponent(id)}`).join('&');
    const res = await requestJson(`/informes/feed?${qs}&since=${encodeURIComponent(since)}`);
    if (!res.ok) return;
    const map = { ...statuses.value };
    for (const s of res.data.studies || []) map[s.id] = { status: s.status, label: s.label };
    statuses.value = map;
    const notes = { ...newNotes.value };
    for (const [id, n] of Object.entries(res.data.new_notes || {})) notes[id] = (notes[id] || 0) + Number(n);
    newNotes.value = notes;
    since = res.data.server_time || new Date().toISOString();
    lastSync.value = new Date();
  }
  const clearNotes = (id) => { const n = { ...newNotes.value }; delete n[id]; newNotes.value = n; };

  onMounted(() => { timer = setInterval(tick, intervalMs); });
  onBeforeUnmount(() => clearInterval(timer));

  return { statuses, newNotes, lastSync, tick, clearNotes };
}
