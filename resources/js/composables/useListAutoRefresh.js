import { onBeforeUnmount, onMounted, ref } from 'vue';

// Segunda matriz, renglón 10: la lista de estudios se actualiza sola cada `intervalMs`, con F5 (sin recargar la
// página: conserva filtros, selección y desplazamiento) y al pulsar el encabezado de una columna. Pausa con la
// pestaña oculta, con un diálogo abierto o mientras el usuario escribe. El usuario puede apagarla; se recuerda en
// este navegador.
export function useListAutoRefresh(reload, { intervalMs = 30000, storageKey = 'exclie-lista-auto' } = {}) {
  const enabled = ref(true);
  const lastSync = ref(new Date());
  const busy = ref(false);
  let timer = null;

  try {
    enabled.value = localStorage.getItem(storageKey) !== '0';
  } catch (_) { /* sin almacenamiento local: encendida */ }

  function blocked() {
    if (document.hidden) return true;
    if (document.querySelector('[role="dialog"][data-state="open"], dialog[open]')) return true;
    const a = document.activeElement;
    return !!a && ['INPUT', 'TEXTAREA', 'SELECT'].includes(a.tagName) && a.type !== 'checkbox';
  }

  async function refresh(force = false) {
    if (busy.value || (!force && blocked())) return;
    busy.value = true;
    try {
      await reload();
      lastSync.value = new Date();
    } finally {
      busy.value = false;
    }
  }

  function onKey(e) {
    // F5 solo: actualiza la lista. Ctrl, Cmd o Mayús con F5 siguen recargando la página completa.
    if (e.key === 'F5' && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) {
      e.preventDefault();
      refresh(true);
    }
  }

  function setEnabled(v) {
    enabled.value = !!v;
    try { localStorage.setItem(storageKey, v ? '1' : '0'); } catch (_) { /* nada */ }
  }

  onMounted(() => {
    timer = setInterval(() => { if (enabled.value) refresh(false); }, intervalMs);
    window.addEventListener('keydown', onKey);
  });
  onBeforeUnmount(() => {
    clearInterval(timer);
    window.removeEventListener('keydown', onKey);
  });

  return { enabled, lastSync, busy, refresh, setEnabled, intervalMs };
}

/** Recarga parcial de Inertia como promesa (solo las props pedidas). */
export function inertiaReload(router, only) {
  return new Promise((resolve) => {
    router.reload({ only, preserveScroll: true, preserveState: true, onFinish: () => resolve() });
  });
}
