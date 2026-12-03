// Texto del informe (matriz 2, renglón 60): el editor enriquecido guarda HTML; las plantillas, las
// frases y el dictado siguen llegando como texto llano. Estas funciones juntan los dos mundos sin
// perder saltos de línea. El servidor vuelve a sanear todo con lista blanca (App\Support\ReportHtml).

const HTML_RE = /<\/?[a-z][a-z0-9:]*[\s>/]|&(?:[a-z]+|#\d+|#x[0-9a-f]+);/i;

/** ¿El texto trae marcado HTML? (mismo criterio que ReportHtml::isHtml en el servidor). */
export function isHtml(text) {
  return typeof text === 'string' && HTML_RE.test(text);
}

export function escapeHtml(text) {
  return String(text ?? '')
    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/** Texto llano a párrafos: una línea en blanco separa párrafos; un salto simple, renglón nuevo. */
export function plainToHtml(text) {
  const clean = String(text ?? '').replace(/\r\n?/g, '\n').trim();
  if (!clean) return '';
  return clean.split(/\n{2,}/)
    .map((p) => `<p>${p.split('\n').map(escapeHtml).join('<br>')}</p>`)
    .join('');
}

/** Lo que sea (HTML o texto llano) como HTML para el editor. */
export function toEditorHtml(text) {
  return isHtml(text) ? String(text) : plainToHtml(text);
}

/**
 * Agrega texto llano al final del informe. Si el informe ya es HTML, el texto entra como párrafos
 * nuevos; si es texto llano, se concatena como antes con el separador dado.
 */
export function appendPlain(current, text, separator = '\n') {
  const cur = String(current ?? '');
  const add = String(text ?? '');
  if (!add.trim()) return cur;
  if (isHtml(cur)) return cur + plainToHtml(add);
  return cur.trim() ? `${cur.replace(/\s+$/, '')}${separator}${add}` : add;
}

/** El informe sin marcado, para contar palabras o comparar. */
export function htmlToPlain(text) {
  if (!isHtml(text)) return String(text ?? '');
  // DOMParser no ejecuta scripts ni carga imágenes (innerHTML en un nodo suelto sí dispara onerror).
  const doc = new DOMParser().parseFromString(
    String(text).replace(/<\/(p|h[1-6]|li|tr)>/gi, '$&\n').replace(/<br\s*\/?>/gi, '\n'), 'text/html');
  return (doc.body.textContent || '').replace(/\n{3,}/g, '\n\n').trim();
}
