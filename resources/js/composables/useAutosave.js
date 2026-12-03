// Autoguardado transversal de formularios (healthcare: nunca perder captura).
// Doble respaldo: servidor (form_drafts, sobrevive logout/cambio de equipo) +
// localStorage (sobrevive pérdida de red). Uso:
//
//   const draft = useAutosave('agenda.cita', formRef);
//   draft.start()                  → vigila el form y guarda con debounce
//   draft.restoreAvailable         → ref(bool): hay borrador para ofrecer
//   draft.restore() / discard()    → aplicar o descartar el borrador
//   draft.clear()                  → tras envío exitoso (borra server + local)
import { ref, watch, onBeforeUnmount } from 'vue';

const DEBOUNCE_MS = 1500;

function xsrfToken() {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return m ? decodeURIComponent(m[1]) : '';
}

function jsonHeaders() {
  return {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-XSRF-TOKEN': xsrfToken(),
    'X-Requested-With': 'XMLHttpRequest',
  };
}

export function useAutosave(formKey, formRef) {
  const localKey = `ris.draft.${formKey}`;
  const restoreAvailable = ref(false);
  const lastSavedAt = ref(null);
  let pendingDraft = null;
  let timer = null;
  let watching = false;
  let stopWatch = null;

  // Guarda en ambos respaldos. localStorage es síncrono (sobrevive beforeunload);
  // el server es fire-and-forget (keepalive para que sobreviva al cierre de pestaña).
  function persist(payload) {
    try { localStorage.setItem(localKey, JSON.stringify(payload)); } catch { /* lleno/privado */ }
    fetch(`/drafts/${encodeURIComponent(formKey)}`, {
      method: 'PUT',
      headers: jsonHeaders(),
      body: JSON.stringify({ payload }),
      keepalive: true,
    }).then(() => { lastSavedAt.value = new Date(); }).catch(() => { /* queda el respaldo local */ });
  }

  function scheduleSave(payload) {
    clearTimeout(timer);
    timer = setTimeout(() => persist(payload), DEBOUNCE_MS);
  }

  // Busca borrador previo: el servidor manda; localStorage es fallback.
  // `validate(payload)` opcional: solo se ofrece restaurar si devuelve true
  // (p. ej. que el borrador pertenezca al mismo estudio seleccionado).
  async function check(validate = null) {
    restoreAvailable.value = false;
    pendingDraft = null;
    let serverPayload = null;
    try {
      const res = await fetch(`/drafts/${encodeURIComponent(formKey)}`, { headers: jsonHeaders() });
      if (res.ok) serverPayload = (await res.json()).payload;
    } catch { /* sin red: probamos local */ }
    if (!serverPayload) {
      try {
        const raw = localStorage.getItem(localKey);
        if (raw) serverPayload = JSON.parse(raw);
      } catch { /* corrupto */ }
    }
    if (serverPayload && typeof serverPayload === 'object' && (!validate || validate(serverPayload))) {
      pendingDraft = serverPayload;
      restoreAvailable.value = true;
    }
    return restoreAvailable.value;
  }

  function restore() {
    if (pendingDraft && formRef?.value && typeof formRef.value === 'object') {
      Object.assign(formRef.value, pendingDraft);
    }
    restoreAvailable.value = false;
  }

  function discard() {
    pendingDraft = null;
    restoreAvailable.value = false;
    clear();
  }

  // Vigilancia del form (deep) con debounce.
  function start() {
    if (watching || !formRef) return;
    watching = true;
    stopWatch = watch(formRef, (val) => scheduleSave({ ...val }), { deep: true });
  }

  function stop() {
    clearTimeout(timer);
    if (stopWatch) { stopWatch(); stopWatch = null; }
    watching = false;
  }

  // Tras envío exitoso: borrar ambos respaldos.
  function clear() {
    stop();
    try { localStorage.removeItem(localKey); } catch { /* noop */ }
    fetch(`/drafts/${encodeURIComponent(formKey)}`, {
      method: 'DELETE',
      headers: jsonHeaders(),
      keepalive: true,
    }).catch(() => {});
  }

  // Último flush si el usuario cierra la pestaña con cambios sin guardar.
  function flushNow() {
    clearTimeout(timer);
    if (watching && formRef?.value) persist({ ...formRef.value });
  }
  window.addEventListener('beforeunload', flushNow);
  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', flushNow);
    stop();
  });

  return { check, restore, discard, start, stop, clear, restoreAvailable, lastSavedAt };
}
