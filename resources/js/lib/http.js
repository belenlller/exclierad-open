// Cliente JSON único para los `fetch` de la app que NO son visitas de Inertia (autocompletes,
// altas rápidas, catálogos en línea). Siempre pide JSON (`Accept` + `X-Requested-With`), así el
// servidor responde 422 con los errores por campo en vez de redirigir con 302 (que el navegador
// seguía en silencio y terminaba en "Error de red"). Nunca lanza por un estado HTTP: devuelve
// { ok, status, data, errors, message } para que la pantalla muestre el mensaje real.

/** Token CSRF de la cookie XSRF-TOKEN (Laravel la renueva en cada respuesta). */
export function xsrfToken() {
  const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return m ? decodeURIComponent(m[1]) : '';
}

/** Errores de validación de Laravel ({ campo: [mensajes] }) → { campo: primer mensaje }. */
export function fieldErrors(errors) {
  return Object.fromEntries(Object.entries(errors || {}).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v]));
}

const FALLBACK = {
  0: 'Sin conexión con el servidor. Revisa la red e intenta de nuevo.',
  401: 'Tu sesión terminó. Vuelve a iniciar sesión.',
  403: 'No tienes permiso para esta acción.',
  404: 'No se encontró lo que buscabas.',
  419: 'La página caducó. Recárgala e intenta de nuevo.',
  429: 'Demasiados intentos seguidos. Espera un momento.',
  500: 'Error del servidor. Intenta de nuevo; si persiste, avisa a sistemas.',
};

// Mensajes genéricos (en inglés) del framework: se cambian por el texto de FALLBACK.
const FRAMEWORK_DEFAULTS = new Set([
  'Unauthenticated.', 'This action is unauthorized.', 'Forbidden', 'Not Found', 'CSRF token mismatch.',
  'Too Many Attempts.', 'Server Error',
]);

/**
 * @param {string} url
 * @param {{ method?: string, body?: object|FormData, headers?: object, signal?: AbortSignal }} [options]
 * @returns {Promise<{ ok: boolean, status: number, data: any, errors: Record<string, string>, message: string|null }>}
 */
export async function requestJson(url, { method = 'GET', body, headers = {}, signal } = {}) {
  const isForm = typeof FormData !== 'undefined' && body instanceof FormData;
  let res;
  try {
    res = await fetch(url, {
      method,
      credentials: 'same-origin',
      signal,
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(method !== 'GET' ? { 'X-XSRF-TOKEN': xsrfToken() } : {}),
        ...(body !== undefined && !isForm ? { 'Content-Type': 'application/json' } : {}),
        ...headers,
      },
      body: body === undefined ? undefined : (isForm ? body : JSON.stringify(body)),
    });
  } catch (e) {
    if (e?.name === 'AbortError') throw e;
    return { ok: false, status: 0, data: null, errors: {}, message: FALLBACK[0] };
  }

  const data = await res.json().catch(() => null);
  if (res.ok) return { ok: true, status: res.status, data, errors: {}, message: null };

  return {
    ok: false,
    status: res.status,
    data,
    errors: res.status === 422 ? fieldErrors(data?.errors) : {},
    message: messageFor(res.status, data),
  };
}

function messageFor(status, data) {
  const own = data?.error || data?.message;
  if (own && !FRAMEWORK_DEFAULTS.has(own)) return own;
  return FALLBACK[status] || FALLBACK[500];
}
