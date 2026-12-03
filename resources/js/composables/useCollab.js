import { ref } from 'vue';
import { requestJson } from '@/lib/http';

// Colaboración en tiempo real (docs/COLABORACION.md). Apagada en el servidor (COLLAB_ENABLED), sus rutas dan 404
// y los botones no se muestran. Una sola consulta por página para saber si está encendida y qué invitaciones hay.
const enabled = ref(false);
const invitations = ref([]);
let pending = null;

export async function refreshCollab() {
  const r = await requestJson('/colaboracion/invitaciones');
  enabled.value = r.ok && !!r.data?.enabled;
  invitations.value = r.ok ? r.data.sessions || [] : [];
  return enabled.value;
}

export function useCollab() {
  if (!pending) pending = refreshCollab().catch(() => false);
  return { enabled, invitations, ready: pending, refresh: refreshCollab };
}
