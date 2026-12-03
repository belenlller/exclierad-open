// Segunda matriz, renglones 11, 19 y 34: abrir el visor desde las listas.
//
// Si el usuario eligió un monitor para el visor (panel «Disposición, monitor y previos»), el visor se abre como
// ventana emergente en ese monitor, siempre la misma ventana («exclie-visor»), y ahí el visor se mueve solo al
// monitor de la modalidad del estudio. Sin monitor elegido se abre en una pestaña, como antes. Límite del
// navegador: colocar una ventana en otro monitor necesita Chrome o Edge y el permiso «administración de ventanas»
// del sitio; sin él, el navegador la deja en el monitor actual.
let cache = null;
let loadedAt = 0;

/** Precarga las preferencias del visor (se llama al montar la lista; abrir debe ser síncrono para no ser bloqueado). */
export async function preloadViewerPrefs() {
  if (cache && Date.now() - loadedAt < 60000) return cache;
  try {
    const r = await fetch('/api/viewer/settings', { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    cache = r.ok ? await r.json() : { preferences: {} };
  } catch (_) {
    cache = { preferences: {} };
  }
  loadedAt = Date.now();
  return cache;
}

/** Pantalla elegida para una modalidad, o la general («*»), o la primera elegida. */
export function screenFor(prefs, modality) {
  const p = (prefs && prefs.preferences) || {};
  return (modality && p[modality]?.screen) || p['*']?.screen || Object.values(p).map((x) => x && x.screen).find(Boolean) || null;
}

/** Abre el visor: en el monitor elegido si lo hay; si no, en una pestaña nueva. */
export function openViewer(url, { modality = null } = {}) {
  const s = screenFor(cache, modality);
  if (!s) return window.open(url, '_blank');
  const features = `popup=yes,left=${s.left},top=${s.top},width=${s.width},height=${s.height}`;
  return window.open(url, 'exclie-visor', features);
}
