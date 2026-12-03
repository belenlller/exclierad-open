// Tooltips de toda la app (matriz 2, renglón 42): al dejar el ratón sobre un ícono, botón, paciente o cita que
// tenga `title`, `data-tip` o, si es un botón solo con ícono, `aria-label`, aparece un cuadro pequeño con esa
// información. Se pinta uno solo, sin librerías, y el `title` nativo se guarda en `data-tip` para que el
// navegador no muestre un segundo cuadro. Con teclado aparece al enfocar. Solo texto (nunca HTML).
const DELAY_MS = 450;
let box = null;
let timer = null;
let current = null;

function tipOf(el) {
  if (!(el instanceof Element)) return null;
  const target = el.closest('[data-tip], [title], button[aria-label], a[aria-label], [role="button"][aria-label]');
  if (!target || target.closest('[data-no-tip]')) return null;
  if (target.hasAttribute('title')) {
    const t = target.getAttribute('title');
    target.removeAttribute('title');
    if (t) target.setAttribute('data-tip', t);
  }
  const text = target.getAttribute('data-tip') || target.getAttribute('aria-label');
  return text && text.trim() ? { target, text: text.trim() } : null;
}

function show(found) {
  if (!box) {
    box = document.createElement('div');
    box.setAttribute('role', 'tooltip');
    box.id = 'app-tooltip';
    box.className = 'pointer-events-none fixed z-[100] max-w-xs rounded-md bg-slate-900 px-2 py-1 text-xs leading-snug text-white shadow-lg';
    document.body.appendChild(box);
  }
  box.textContent = found.text;
  box.style.display = 'block';
  const r = found.target.getBoundingClientRect();
  const b = box.getBoundingClientRect();
  let top = r.bottom + 6;
  if (top + b.height > window.innerHeight - 4) top = r.top - b.height - 6;
  const left = Math.min(Math.max(4, r.left + r.width / 2 - b.width / 2), window.innerWidth - b.width - 4);
  box.style.top = `${Math.max(4, top)}px`;
  box.style.left = `${left}px`;
  found.target.setAttribute('aria-describedby', 'app-tooltip');
}

function hide() {
  clearTimeout(timer);
  if (current) current.removeAttribute('aria-describedby');
  current = null;
  if (box) box.style.display = 'none';
}

function enter(e) {
  const found = tipOf(e.target);
  if (!found) return;
  if (found.target === current) return;
  hide();
  current = found.target;
  timer = setTimeout(() => current === found.target && show(found), e.type === 'focusin' ? 0 : DELAY_MS);
}

function leave(e) {
  if (current && (!e.relatedTarget || !current.contains(e.relatedTarget))) hide();
}

export function installTooltips() {
  if (typeof window === 'undefined' || window.__appTooltips) return;
  window.__appTooltips = true;
  document.addEventListener('mouseover', enter);
  document.addEventListener('mouseout', leave);
  document.addEventListener('focusin', enter);
  document.addEventListener('focusout', hide);
  document.addEventListener('keydown', (e) => e.key === 'Escape' && hide());
  window.addEventListener('scroll', hide, true);
  document.addEventListener('inertia:start', hide);
}
