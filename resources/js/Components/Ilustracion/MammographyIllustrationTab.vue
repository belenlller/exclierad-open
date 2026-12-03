<script setup>
// Pestaña «Ilustración para paciente» (mastografía).
//
// El radiólogo elige una vista del estudio, marca la zona con un círculo, elige el tipo de hallazgo
// y hasta tres etapas, y genera una ILUSTRACIÓN de cómo suele verse ese tipo de hallazgo en esas
// etapas, para explicárselo a la paciente. Es apoyo para explicar, no diagnóstico: no se escribe en
// la interpretación ni en el informe, no entra al estudio ni al PACS y no llega al portal.
//
// Todo lo que importa lo decide el servidor (permiso, consentimiento, vista válida, recorte, deriva,
// rótulo). Esta pantalla solo arma la petición y enseña lo que el servidor devuelve. Cada etapa es una
// petición: tres etapas con reintento no caben en el tiempo de una sola.
//
// Si una petición se cae a medias (red, 502 por una recarga del servidor), la pantalla recarga la lista
// para ver qué quedó, ofrece «Reintentar esta etapa» y sigue con las demás: lo ya generado se conserva.
// Los lotes anteriores siguen a la vista, agrupados, hasta que el médico los descarte.
import { ref, computed, watch, onUnmounted } from 'vue';
import {
  AlertTriangle, Check, CheckCircle2, FileSignature, ImageOff, Info, Loader2, Lock, Maximize2, Printer,
  RotateCcw, ShieldCheck, Sparkles, Trash2,
} from 'lucide-vue-next';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Dialog } from '@/Components/ui/dialog';
import { Input } from '@/Components/ui/input';
import { Select } from '@/Components/ui/select';
import { Textarea } from '@/Components/ui/textarea';
// Diálogos de la app (no los nativos del navegador): NativeDialogsTest.
import { confirmDialog } from '@/composables/useDialogs';

const props = defineProps({
  study: { type: Object, required: true },
  formatDate: { type: Function, required: true },
  csrfToken: { type: Function, required: true },
});

// ── Estado del servidor ─────────────────────────────────────────────────────
const loading = ref(false);
const blocked = ref(null); // texto cuando la pestaña no está disponible (404/403)
const availability = ref({ available: false, reason: null, reasons: [] });
const consent = ref(null);
const views = ref([]);
const pacsError = ref(null);
const pacsLinked = ref(false);
const findings = ref([]);
const maxStages = ref(3);
const processingTimeout = ref(180);
const illustrations = ref([]);
const creditsUrl = ref(null);

// ── Formulario ──────────────────────────────────────────────────────────────
const viewKey = ref(null);
const findingKey = ref(null);
const stageKeys = ref(['inicial', 'intermedia', 'avanzada']);
const notes = ref('');
const witness = ref('');
const region = ref({ cx: 0.5, cy: 0.5, radius: 0.08 });

const generating = ref(false);
const progress = ref('');
const message = ref('');
const consentBusy = ref(false);
const consentOpen = ref(false);
const selected = ref(null);
const currentBatch = ref(null);
// Etapas cuya petición se cayó (red o 5xx) en esta sesión: { key, stage_label, payload, replaceId }.
const failures = ref([]);
// «Ver en grande»: la misma imagen rotulada (misma ruta autorizada, `it.url`) en un diálogo al
// máximo tamaño que quepa en la ventana, para leer el rótulo completo. Sin descarga ni enlace nuevo.
const bigView = ref(null);
const bigOpen = computed({
  get: () => !!bigView.value,
  set: (v) => { if (!v) bigView.value = null; },
});
function openBig(it) {
  if (it?.url) bigView.value = it;
}

const headers = (json = false) => ({
  'X-XSRF-TOKEN': props.csrfToken(),
  Accept: 'application/json',
  ...(json ? { 'Content-Type': 'application/json' } : {}),
});

const base = computed(() => `/studies/${props.study.id}/ilustraciones`);
const view = computed(() => views.value.find((v) => v.key === viewKey.value) || null);
const finding = computed(() => findings.value.find((f) => f.key === findingKey.value) || null);
const consentSigned = computed(() => !!consent.value?.signed);
const approvedAll = computed(() => illustrations.value.filter((i) => i.status === 'approved'));

// Lotes: lo que no se ha descartado, agrupado por lote, el más reciente primero. Un lote nuevo NO
// borra los anteriores; cada tarjeta lista se queda hasta que el médico la aprueba o la descarta.
const batches = computed(() => {
  const groups = new Map();
  for (const it of illustrations.value) {
    if (it.status === 'discarded') continue;
    if (!groups.has(it.batch_uid)) groups.set(it.batch_uid, []);
    groups.get(it.batch_uid).push(it);
  }
  return [...groups.entries()].map(([uid, items]) => {
    const sorted = [...items].sort((a, b) => a.stage_no - b.stage_no || a.id - b.id);
    const first = items.reduce((m, x) => (x.id < m.id ? x : m), items[0]);
    return {
      uid,
      items: sorted,
      startedAt: first.created_at,
      findingLabel: first.finding_label,
      viewLabel: first.source_label,
      newest: Math.max(...items.map((x) => x.id)),
    };
  }).sort((a, b) => b.newest - a.newest);
});

// ── Fechas con hora (dos aprobaciones del mismo día no deben verse iguales) ───
const formatDateTime = (iso) => {
  if (!iso) return '';
  return new Date(iso).toLocaleString('es-MX', {
    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
  });
};
const formatTime = (iso) => (iso ? new Date(iso).toLocaleTimeString('es-MX', { hour: '2-digit', minute: '2-digit' }) : '');

// ── Carga ───────────────────────────────────────────────────────────────────
async function fetchState() {
  const r = await fetch(base.value, { headers: headers(), credentials: 'same-origin' });
  if (!r.ok) return { status: r.status, data: null };
  return { status: r.status, data: await r.json() };
}

function applyList(d) {
  illustrations.value = d.illustrations || [];
  processingTimeout.value = d.processing_timeout || processingTimeout.value;
}

async function load() {
  if (!props.study?.id) return;
  loading.value = true;
  blocked.value = null;
  try {
    const { status, data: d } = await fetchState();
    if (status === 404) { blocked.value = 'La ilustración para paciente no está disponible en esta instalación.'; return; }
    if (status === 403) { blocked.value = 'Solo el radiólogo asignado a este estudio o un administrador pueden generar ilustraciones.'; return; }
    if (!d) { blocked.value = 'No se pudo cargar la pestaña. Intente de nuevo.'; return; }
    availability.value = d.availability || availability.value;
    consent.value = d.consent;
    views.value = d.views || [];
    pacsError.value = d.pacs_error;
    pacsLinked.value = !!d.pacs_linked;
    findings.value = d.findings || [];
    maxStages.value = d.max_stages || 3;
    creditsUrl.value = d.credits_url || null;
    applyList(d);
    if (!viewKey.value && views.value.length) viewKey.value = views.value[0].key;
    if (!findingKey.value && findings.value.length) findingKey.value = findings.value[0].key;
    if (!currentBatch.value && batches.value.length) currentBatch.value = batches.value[0].uid;
    selected.value = firstServable();
  } catch {
    blocked.value = 'Error de red al cargar la pestaña.';
  } finally {
    loading.value = false;
  }
}

/** Recarga solo la lista (tras una falla) sin mover la vista, la zona ni la selección. */
async function reloadList() {
  try {
    const { data } = await fetchState();
    if (data) applyList(data);
  } catch {
    // Sin red: se queda lo que hay; el aviso de la falla ya está en pantalla.
  }
  if (selected.value) selected.value = illustrations.value.find((i) => i.id === selected.value.id && i.url) || firstServable();
}

function firstServable() {
  for (const b of batches.value) {
    const it = b.items.find((i) => i.url);
    if (it) return it;
  }
  return approvedAll.value[0] || null;
}

// ── Zona marcada sobre la vista ─────────────────────────────────────────────
// El círculo tiene centro relativo (cx, cy) y radio relativo al LADO MENOR de la imagen: la misma
// geometría con la que el servidor recorta. Se mueve tocando o arrastrando, o con las flechas.
const img = ref(null);
const box = ref({ w: 0, h: 0 });
const imgLoading = ref(false);
let dragging = false;
let observer = null;

function measure() {
  const el = img.value;
  if (!el) return;
  box.value = { w: el.clientWidth, h: el.clientHeight };
  imgLoading.value = false;
  if (!observer && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(measure);
    observer.observe(el);
  }
}

// ── Tejido contra fondo ─────────────────────────────────────────────────────
// Misma cuenta que IllustrationImaging::tissueMap en el servidor (si se cambia allá, se cambia aquí):
// miniatura de lado mayor 160; el fondo es la moda del cuarto más oscuro y solo cuenta si es plano
// (≥ 15 % de la imagen en ±4 niveles); tejido = más de 12 niveles sobre el fondo. El fondo de la
// vista del demo vale 30, no 0: por eso no hay un umbral fijo.
const TISSUE_SIDE = 160;
const TISSUE_DELTA = 12;
const BACKGROUND_SHARE = 0.15;
// La pantalla no deja generar por debajo de esto; el servidor rechaza por debajo de 0.20.
const MIN_TISSUE = 0.25;
const tissue = ref(null);
let placedFor = null;

function tissueMap(el) {
  const s = Math.min(1, TISSUE_SIDE / Math.max(el.naturalWidth, el.naturalHeight));
  const w = Math.max(1, Math.round(el.naturalWidth * s));
  const h = Math.max(1, Math.round(el.naturalHeight * s));
  const canvas = document.createElement('canvas');
  canvas.width = w;
  canvas.height = h;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(el, 0, 0, w, h);
  const px = ctx.getImageData(0, 0, w, h).data;
  const n = w * h;
  const lum = new Uint8Array(n);
  const hist = new Array(256).fill(0);
  for (let i = 0; i < n; i++) {
    const l = Math.round(0.299 * px[4 * i] + 0.587 * px[4 * i + 1] + 0.114 * px[4 * i + 2]);
    lum[i] = l;
    hist[l]++;
  }
  let p25 = 255;
  for (let i = 0, acc = 0; i < 256; i++) {
    acc += hist[i];
    if (acc >= 0.25 * n) { p25 = i; break; }
  }
  let bg = 0;
  for (let i = 0; i <= p25; i++) if (hist[i] > hist[bg]) bg = i;
  let flat = 0;
  for (let i = Math.max(0, bg - 4); i <= Math.min(255, bg + 4); i++) flat += hist[i];
  return { w, h, lum, threshold: bg + TISSUE_DELTA, hasBackground: flat / n >= BACKGROUND_SHARE };
}

/** Centro del tejido (centroide); si cae fuera de él (silueta cóncava), el píxel de tejido más cercano. */
function tissueCenter(m) {
  let sx = 0; let sy = 0; let k = 0;
  for (let i = 0; i < m.lum.length; i++) {
    if (m.lum[i] > m.threshold) { sx += i % m.w; sy += Math.floor(i / m.w); k++; }
  }
  if (!k) return null;
  let x = Math.round(sx / k);
  let y = Math.round(sy / k);
  if (m.lum[y * m.w + x] <= m.threshold) {
    let best = Infinity;
    for (let i = 0; i < m.lum.length; i++) {
      if (m.lum[i] <= m.threshold) continue;
      const d = (i % m.w - x) ** 2 + (Math.floor(i / m.w) - y) ** 2;
      if (d < best) { best = d; x = i % m.w; y = Math.floor(i / m.w); }
    }
  }
  return { cx: (x + 0.5) / m.w, cy: (y + 0.5) / m.h };
}

function onImgLoad() {
  measure();
  const el = img.value;
  try {
    tissue.value = el?.naturalWidth ? tissueMap(el) : null;
  } catch {
    tissue.value = null; // sin lienzo no se juzga: el servidor mantiene su propio candado
  }
  // Por omisión, el círculo va sobre el tejido de ESTA vista (no al centro, que suele ser fondo negro).
  if (tissue.value?.hasBackground && placedFor !== viewKey.value) {
    const c = tissueCenter(tissue.value);
    if (c) region.value = { ...region.value, cx: Number(c.cx.toFixed(4)), cy: Number(c.cy.toFixed(4)) };
  }
  placedFor = viewKey.value;
}

/** Parte del círculo que es tejido (0 a 1), o null si no se puede juzgar. Igual que el servidor. */
const tissueFraction = computed(() => {
  const m = tissue.value;
  if (!m || !m.hasBackground) return null;
  const r = Math.max(1, region.value.radius * Math.min(m.w, m.h));
  const px = region.value.cx * m.w;
  const py = region.value.cy * m.h;
  let inside = 0; let t = 0;
  for (let y = Math.max(0, Math.floor(py - r)); y <= Math.min(m.h - 1, Math.ceil(py + r)); y++) {
    for (let x = Math.max(0, Math.floor(px - r)); x <= Math.min(m.w - 1, Math.ceil(px + r)); x++) {
      if (Math.hypot(x + 0.5 - px, y + 0.5 - py) > r) continue;
      inside++;
      if (m.lum[y * m.w + x] > m.threshold) t++;
    }
  }
  return inside ? t / inside : null;
});
const zoneOnBackground = computed(() => tissueFraction.value !== null && tissueFraction.value < MIN_TISSUE);

const canGenerate = computed(() => availability.value.available && consentSigned.value && !!view.value
  && !!finding.value && stageKeys.value.length > 0 && !generating.value && !zoneOnBackground.value);

const circleStyle = computed(() => {
  const { w, h } = box.value;
  if (!w || !h) return { display: 'none' };
  const r = region.value.radius * Math.min(w, h);
  return {
    left: `${region.value.cx * w - r}px`,
    top: `${region.value.cy * h - r}px`,
    width: `${2 * r}px`,
    height: `${2 * r}px`,
  };
});

const radiusPct = computed({
  get: () => Math.round(region.value.radius * 100),
  set: (v) => { region.value = { ...region.value, radius: Math.min(25, Math.max(2, Number(v))) / 100 }; },
});

function placeFrom(e) {
  const el = img.value;
  if (!el) return;
  const b = el.getBoundingClientRect();
  region.value = {
    ...region.value,
    cx: Math.min(1, Math.max(0, (e.clientX - b.left) / b.width)),
    cy: Math.min(1, Math.max(0, (e.clientY - b.top) / b.height)),
  };
}
function down(e) { dragging = true; e.currentTarget.setPointerCapture?.(e.pointerId); placeFrom(e); }
function move(e) { if (dragging) placeFrom(e); }
function up() { dragging = false; }
function nudge(e) {
  const step = e.shiftKey ? 0.05 : 0.01;
  const map = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
  const d = map[e.key];
  if (!d) return;
  e.preventDefault();
  region.value = {
    ...region.value,
    cx: Math.min(1, Math.max(0, region.value.cx + d[0])),
    cy: Math.min(1, Math.max(0, region.value.cy + d[1])),
  };
}

// ── Consentimiento en esta misma pestaña ────────────────────────────────────
async function prepareConsent() {
  consentBusy.value = true;
  message.value = '';
  try {
    const r = await fetch(`${base.value}/consentimiento`, { method: 'POST', headers: headers(), credentials: 'same-origin' });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) { message.value = d.message || 'No se pudo preparar el consentimiento.'; return; }
    consent.value = { id: d.id, signed: d.signed, content: d.content };
    consentOpen.value = true;
  } catch {
    message.value = 'Error de red al preparar el consentimiento.';
  } finally {
    consentBusy.value = false;
  }
}

// Impresión con textContent (nunca innerHTML): el texto viene de una plantilla editable.
function printConsent() {
  if (!consent.value?.content) return;
  const w = window.open('', '_blank');
  if (!w) return;
  const doc = w.document;
  doc.title = 'Consentimiento para ilustración';
  const pre = doc.createElement('pre');
  pre.style.cssText = 'white-space:pre-wrap;font:14px/1.5 system-ui,sans-serif;max-width:720px;margin:40px auto;';
  pre.textContent = `${consent.value.content}\n\n\n______________________________\nFirma de la paciente\n\n\n______________________________\nNombre y firma del médico\n\n\n______________________________\nTestigo (opcional)`;
  doc.body.appendChild(pre);
  w.focus();
  w.print();
}

async function signConsent() {
  if (!consent.value?.id) return;
  consentBusy.value = true;
  message.value = '';
  try {
    const r = await fetch(`${base.value}/consentimiento/${consent.value.id}/firmar`, {
      method: 'POST', headers: headers(true), credentials: 'same-origin',
      body: JSON.stringify({ witness: witness.value || null }),
    });
    const d = await r.json().catch(() => ({}));
    if (!r.ok) { message.value = d.message || 'No se pudo marcar como firmado.'; return; }
    consent.value = { ...consent.value, signed: true, signed_at: d.signed_at };
    consentOpen.value = false;
  } catch {
    message.value = 'Error de red al marcar el consentimiento.';
  } finally {
    consentBusy.value = false;
  }
}

// ── Generación (una etapa por petición, en orden) ───────────────────────────
function toggleStage(key) {
  stageKeys.value = stageKeys.value.includes(key)
    ? stageKeys.value.filter((k) => k !== key)
    : [...stageKeys.value, key];
}

function upsert(ill) {
  if (!ill) return;
  const i = illustrations.value.findIndex((x) => x.id === ill.id);
  illustrations.value = i >= 0
    ? illustrations.value.map((x) => (x.id === ill.id ? ill : x))
    : [ill, ...illustrations.value];
  if (selected.value?.id === ill.id) selected.value = ill;
}

/**
 * Manda UNA etapa. Respuesta del servidor (lista, rechazada o error) → se pinta. Rechazo de reglas
 * (4xx: consentimiento, lote, saldo) → se avisa y se detiene el lote. Falla de red o del servidor
 * (5xx, respuesta que no es JSON) → la petición pudo morir a medias: se recarga la lista para ver qué
 * quedó y, si la etapa no terminó, se ofrece reintentarla; el lote sigue con las etapas restantes.
 */
async function runStage(payload, stageLabel) {
  const before = illustrations.value.reduce((m, x) => Math.max(m, x.id), 0);
  let r = null;
  let d = null;
  try {
    r = await fetch(base.value, {
      method: 'POST', headers: headers(true), credentials: 'same-origin', body: JSON.stringify(payload),
    });
    d = await r.json().catch(() => null);
  } catch {
    r = null;
  }

  if (r && r.ok && d?.illustration) {
    upsert(d.illustration);
    if (d.illustration.url) selected.value = d.illustration;
    return { batch: d.batch_uid };
  }
  if (r && r.status < 500 && d) {
    message.value = d.message || 'No se pudo generar la ilustración.';
    await reloadList();
    return { stop: true };
  }

  await reloadList();
  const row = illustrations.value
    .filter((i) => i.id > before && i.stage_key === payload.stage && i.finding_key === payload.finding
      && i.source_key === payload.source_key && (!payload.batch_uid || i.batch_uid === payload.batch_uid))
    .sort((a, b) => b.id - a.id)[0];
  if (row && row.status !== 'processing') {
    // El servidor sí terminó; solo se perdió la respuesta.
    if (row.url) selected.value = row;
    return { batch: row.batch_uid };
  }
  failures.value = [
    ...failures.value.filter((f) => f.key !== `${row?.batch_uid ?? payload.batch_uid}:${payload.stage}`),
    {
      key: `${row?.batch_uid ?? payload.batch_uid}:${payload.stage}`,
      stage_label: stageLabel || 'Etapa',
      payload: { ...payload, batch_uid: row?.batch_uid ?? payload.batch_uid ?? null, replace_id: null },
      replaceId: row?.id ?? null,
    },
  ];
  return { batch: row?.batch_uid ?? null };
}

async function generate() {
  if (!canGenerate.value) return;
  const order = (finding.value?.stages || []).map((s) => s.key).filter((k) => stageKeys.value.includes(k)).slice(0, maxStages.value);
  generating.value = true;
  message.value = '';
  failures.value = [];
  const common = {
    source_key: view.value.key,
    finding: finding.value.key,
    region: { ...region.value },
    notes: notes.value || null,
  };
  let batch = null;
  try {
    for (let i = 0; i < order.length; i++) {
      const stage = finding.value.stages.find((s) => s.key === order[i]);
      progress.value = `Generando ${stage?.label?.toLowerCase() || 'etapa'} (${i + 1} de ${order.length})…`;
      const out = await runStage({ ...common, stage: order[i], batch_uid: batch }, stage?.label);
      if (out.batch && !batch) {
        batch = out.batch;
        currentBatch.value = batch;
      }
      if (out.stop) break;
    }
    // Una etapa que falló antes de que el lote existiera se reintenta dentro del lote que sí se abrió.
    if (batch) {
      failures.value = failures.value.map((f) => (f.payload.batch_uid ? f : { ...f, key: `${batch}:${f.payload.stage}`, payload: { ...f.payload, batch_uid: batch } }));
    }
  } finally {
    generating.value = false;
    progress.value = '';
  }
}

async function retryFailure(f) {
  if (generating.value) return;
  generating.value = true;
  message.value = '';
  progress.value = `Reintentando ${f.stage_label.toLowerCase()}…`;
  failures.value = failures.value.filter((x) => x !== f);
  try {
    const out = await runStage({ ...f.payload, replace_id: f.replaceId }, f.stage_label);
    if (out.batch) currentBatch.value = out.batch;
  } finally {
    generating.value = false;
    progress.value = '';
  }
}

/** Una etapa en error (por ejemplo, interrumpida) se puede volver a pedir en su mismo lote. */
function canRetryRow(it) {
  if (it.status !== 'error' || !it.source_key || !it.region) return false;
  const batch = batches.value.find((b) => b.uid === it.batch_uid);
  return !batch?.items.some((x) => x.stage_key === it.stage_key && ['processing', 'ready', 'approved'].includes(x.status));
}

function retryRow(it) {
  retryFailure({
    key: `${it.batch_uid}:${it.stage_key}`,
    stage_label: it.stage_label,
    payload: {
      source_key: it.source_key, finding: it.finding_key, stage: it.stage_key,
      region: it.region, notes: it.notes || null, batch_uid: it.batch_uid,
    },
    replaceId: null,
  });
}

async function approve(ill) {
  const ok = await confirmDialog({
    title: 'Aprobar ilustración',
    message: '¿Aprobar esta ilustración para enseñarla a la paciente? Queda archivada y sellada; ya no se podrá modificar ni descartar.',
    confirmText: 'Aprobar',
  });
  if (!ok) return;
  const r = await fetch(`${base.value}/${ill.id}/aprobar`, { method: 'POST', headers: headers(), credentials: 'same-origin' });
  const d = await r.json().catch(() => ({}));
  if (!r.ok) { message.value = d.message || 'No se pudo aprobar.'; return; }
  upsert(d.illustration);
}

async function discard(ill) {
  const ok = await confirmDialog({
    title: 'Descartar ilustración',
    message: `¿Descartar la ilustración folio ${ill.id} (${ill.stage_label})? Deja de mostrarse en esta pestaña; el registro y la bitácora se conservan.`,
    confirmText: 'Descartar',
    tone: 'destructive',
  });
  if (!ok) return;
  const r = await fetch(`${base.value}/${ill.id}/descartar`, { method: 'POST', headers: headers(), credentials: 'same-origin' });
  const d = await r.json().catch(() => ({}));
  if (!r.ok) { message.value = d.message || 'No se pudo descartar.'; return; }
  upsert(d.illustration);
  failures.value = failures.value.filter((f) => f.replaceId !== ill.id);
  if (selected.value?.id === ill.id) selected.value = firstServable();
}

const statusTone = (s) => ({ ready: 'sky', approved: 'emerald', rejected: 'amber', error: 'rose', processing: 'neutral' }[s] || 'neutral');
const statusLabel = (s) => ({
  ready: 'Lista para revisar', approved: 'Aprobada', rejected: 'No se muestra', error: 'Falla técnica', processing: 'En proceso',
}[s] || s);
const pct = (v) => `${(Number(v) * 100).toFixed(1)} %`;
const minutes = computed(() => Math.max(1, Math.round(processingTimeout.value / 60)));

watch(() => props.study?.id, () => {
  viewKey.value = null; currentBatch.value = null; selected.value = null; consentOpen.value = false;
  failures.value = []; message.value = ''; tissue.value = null; placedFor = null;
  region.value = { cx: 0.5, cy: 0.5, radius: 0.08 };
  load();
}, { immediate: true });
watch(viewKey, () => { imgLoading.value = true; box.value = { w: 0, h: 0 }; tissue.value = null; });

onUnmounted(() => observer?.disconnect());
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-2">
      <div>
        <h3 class="text-sm font-semibold text-foreground">Ilustración para paciente</h3>
        <p class="text-xs text-muted-foreground">
          Cómo suele verse un hallazgo de este tipo en etapas más avanzadas, para explicárselo a la paciente.
          No es una predicción de su caso ni un diagnóstico.
        </p>
      </div>
    </div>

    <div v-if="loading" class="py-10 text-center"><Loader2 class="mx-auto h-5 w-5 animate-spin text-muted-foreground" /></div>

    <!-- Bandera apagada, sin permiso o error de carga: se explica, no revienta. -->
    <div v-else-if="blocked" class="flex items-start gap-2 rounded-md border border-border bg-muted/30 px-3 py-3 text-sm text-muted-foreground">
      <Info class="mt-0.5 h-4 w-4 shrink-0" />
      <span>{{ blocked }}</span>
    </div>

    <template v-else>
      <!-- No disponible (sin llave de Gemini, sin modelo en el catálogo, base en vivo, estudio no MG) -->
      <div v-if="!availability.available" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900">
        <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
        <div>
          <div class="font-medium">No se pueden generar ilustraciones por ahora</div>
          <p v-for="(r, i) in availability.reasons" :key="i" class="text-xs">{{ r }}</p>
        </div>
      </div>

      <!-- Consentimiento: candado duro, resuelto en esta misma pestaña -->
      <div v-if="!consentSigned" class="space-y-3 rounded-md border border-rose-200 bg-rose-50 p-3 text-rose-900">
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="flex items-start gap-3">
            <Lock class="mt-0.5 h-4 w-4 shrink-0" />
            <div class="text-sm">
              <div class="font-medium">Falta el consentimiento firmado de la paciente</div>
              <p class="max-w-xl text-xs">
                Sin él no se genera nada. Prepárelo, imprímalo, recabe la firma en papel y márquelo firmado aquí mismo.
              </p>
            </div>
          </div>
          <div class="flex shrink-0 items-center gap-2">
            <Button type="button" size="sm" variant="secondary" :disabled="consentBusy" @click="consent ? (consentOpen = !consentOpen) : prepareConsent()">
              <FileSignature class="h-3.5 w-3.5" /> {{ consent ? (consentOpen ? 'Ocultar texto' : 'Ver consentimiento') : 'Preparar consentimiento' }}
            </Button>
          </div>
        </div>
        <div v-if="consent && consentOpen" class="space-y-3 rounded-md border border-rose-200 bg-white p-3 text-slate-800">
          <p class="max-h-56 overflow-auto whitespace-pre-wrap text-xs leading-relaxed">{{ consent.content }}</p>
          <div class="flex flex-wrap items-end gap-2">
            <div class="min-w-[220px] flex-1 space-y-1">
              <label class="text-xs font-medium text-muted-foreground" for="ilu-testigo">Testigo (opcional)</label>
              <Input id="ilu-testigo" v-model="witness" maxlength="255" placeholder="Nombre del testigo" />
            </div>
            <Button type="button" size="sm" variant="secondary" @click="printConsent">
              <Printer class="h-3.5 w-3.5" /> Imprimir para firma
            </Button>
            <Button type="button" size="sm" :disabled="consentBusy" @click="signConsent">
              <Check class="h-3.5 w-3.5" /> Marcar firmado
            </Button>
          </div>
        </div>
      </div>
      <div v-else class="flex items-center gap-2 text-xs text-emerald-700">
        <CheckCircle2 class="h-3.5 w-3.5" />
        Consentimiento firmado<span v-if="consent?.signed_at"> · <span class="font-mono tabular-nums">{{ formatDate(consent.signed_at) }}</span></span>
      </div>

      <p v-if="message" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-700" role="alert">{{ message }}</p>

      <!-- Etapas cuya petición se cayó: lo ya generado se conserva y cada una se puede reintentar -->
      <div v-if="failures.length" class="space-y-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" role="alert">
        <div v-for="f in failures" :key="f.key" class="flex flex-wrap items-center justify-between gap-2">
          <div class="flex min-w-0 items-start gap-2">
            <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0" />
            <span>
              <span class="font-medium">{{ f.stage_label }}: no terminó.</span>
              Se cortó la comunicación con el servidor. Las etapas que ya estaban generadas se conservan.
            </span>
          </div>
          <Button type="button" size="sm" variant="secondary" :disabled="generating" @click="retryFailure(f)">
            <RotateCcw class="h-3.5 w-3.5" /> Reintentar esta etapa
          </Button>
        </div>
      </div>

      <!-- Sin vistas -->
      <div v-if="!views.length" class="rounded-md border border-dashed border-border px-4 py-10 text-center">
        <ImageOff class="mx-auto h-6 w-6 text-muted-foreground" />
        <p class="mt-2 text-sm text-muted-foreground">No hay vistas de mastografía disponibles para este estudio.</p>
        <p class="text-xs text-muted-foreground">
          {{ pacsError || (pacsLinked ? 'El PACS no devolvió vistas MG para este estudio.' : 'Vincule el estudio del PACS o suba las imágenes en la pestaña Imágenes.') }}
        </p>
      </div>

      <template v-else>
        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <!-- Izquierda: la vista real con la zona marcada -->
          <div class="space-y-2">
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Mastografía del estudio</span>
              <label class="flex items-center gap-2">
                <span class="sr-only">Vista</span>
                <Select v-model="viewKey" class="h-8 w-48 text-sm">
                  <option v-for="v in views" :key="v.key" :value="v.key">{{ v.label }}</option>
                </Select>
              </label>
            </div>
            <div
              class="relative flex min-h-[260px] justify-center overflow-hidden rounded-md border border-border bg-black focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
              tabindex="0"
              aria-label="Zona a ilustrar: toque la imagen o use las flechas para moverla"
              style="touch-action:none"
              @pointerdown="down" @pointermove="move" @pointerup="up" @pointercancel="up" @keydown="nudge"
            >
              <div v-if="view" class="relative cursor-crosshair">
                <img ref="img" :src="view.preview_url" class="block max-h-[480px] max-w-full select-none" draggable="false"
                  alt="Vista de mastografía del estudio" @load="onImgLoad" @error="imgLoading = false" />
                <div class="pointer-events-none absolute rounded-full border-2 border-dashed bg-teal-400/10" :style="circleStyle"
                  :class="zoneOnBackground ? 'border-amber-400' : 'border-teal-400'">
                  <span class="absolute left-1/2 top-1/2 h-1.5 w-1.5 -translate-x-1/2 -translate-y-1/2 rounded-full"
                    :class="zoneOnBackground ? 'bg-amber-300' : 'bg-teal-300'" />
                </div>
              </div>
              <div v-if="imgLoading" class="absolute inset-0 flex items-center justify-center">
                <span class="flex items-center gap-2 rounded-md bg-black/70 px-3 py-1.5 text-xs text-white">
                  <Loader2 class="h-3.5 w-3.5 animate-spin" /> Cargando la vista…
                </span>
              </div>
            </div>
            <div class="flex items-center gap-2 text-xs text-muted-foreground">
              <label for="ilu-radio" class="shrink-0 font-medium">Tamaño de la zona</label>
              <input id="ilu-radio" v-model.number="radiusPct" type="range" min="2" max="25" step="1"
                class="h-1.5 w-full cursor-pointer appearance-none rounded-full bg-muted accent-primary" />
              <span class="w-10 shrink-0 text-right font-mono tabular-nums">{{ radiusPct }} %</span>
            </div>
            <p v-if="zoneOnBackground" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900" role="status">
              <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
              <span>
                La zona marcada es casi toda fondo (<span class="font-mono tabular-nums">{{ Math.round(tissueFraction * 100) }} %</span> de tejido).
                Muévala sobre la mama para poder generar.
              </span>
            </p>
          </div>

          <!-- Derecha: la ilustración (siempre la versión rotulada que sirve el servidor) -->
          <div class="space-y-2">
            <div class="flex items-center justify-between gap-2">
              <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Ilustración</span>
              <div class="flex items-center gap-1">
                <Badge v-if="selected" :tone="statusTone(selected.status)" class="gap-1">
                  <ShieldCheck v-if="selected.status === 'approved'" class="h-3 w-3" />
                  {{ statusLabel(selected.status) }} · folio {{ selected.id }}
                </Badge>
                <!-- Fuera de la imagen: un botón encima taparía la etiqueta quemada de la esquina. -->
                <Button v-if="selected?.url" type="button" size="sm" variant="ghost" class="h-7 px-2 text-xs" @click="openBig(selected)">
                  <Maximize2 class="h-3.5 w-3.5" /> Ver en grande
                </Button>
              </div>
            </div>
            <!-- Alto máximo 560: con la franja del rótulo, la imagen de 1709 px se ve a 386 px de ancho
                 (IllustrationStamp::PREVIEW_WIDTH) sin encogerse por alto. -->
            <div class="relative flex min-h-[260px] items-center justify-center overflow-hidden rounded-md border border-border bg-black">
              <img v-if="selected?.url" :src="selected.url" class="max-h-[560px] w-full object-contain" draggable="false"
                oncontextmenu="return false" style="user-select:none" alt="Ilustración generada (no es diagnóstico)" />
              <p v-else-if="!generating" class="px-6 py-16 text-center text-sm text-white/60">
                Marque la zona, elija el tipo de hallazgo y las etapas, y genere.
              </p>
              <div v-if="generating" class="absolute inset-0 flex items-center justify-center">
                <span class="flex items-center gap-2 rounded-md bg-black/70 px-3 py-1.5 text-sm text-white">
                  <Loader2 class="h-4 w-4 animate-spin" /> {{ progress || 'Generando…' }}
                </span>
              </div>
            </div>
            <p v-if="selected?.typical" class="text-xs text-muted-foreground">
              <span class="font-medium text-foreground">{{ selected.finding_label }} · {{ selected.stage_label }}.</span>
              {{ selected.typical }}
            </p>

            <!-- Lotes: el más reciente primero; los anteriores se quedan hasta que el médico los descarte -->
            <div v-for="b in batches" :key="b.uid" class="space-y-1.5">
              <div class="flex flex-wrap items-center gap-x-2 gap-y-1 pt-1 text-[11px] text-muted-foreground">
                <span class="font-medium uppercase tracking-wide">Lote de las <span class="font-mono tabular-nums">{{ formatTime(b.startedAt) }}</span></span>
                <span>· {{ b.findingLabel }}<template v-if="b.viewLabel"> · {{ b.viewLabel }}</template></span>
                <Badge v-if="b.uid === currentBatch" tone="neutral">Último lote</Badge>
              </div>
              <div v-for="it in b.items" :key="it.id"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-xs transition-colors duration-150"
                :class="selected?.id === it.id ? 'border-primary bg-teal-50/60' : 'border-border bg-card'">
                <button type="button" class="flex min-w-0 items-center gap-2 text-left disabled:cursor-default"
                  :disabled="!it.url" @click="selected = it">
                  <Badge :tone="statusTone(it.status)" class="gap-1">
                    <Loader2 v-if="it.status === 'processing'" class="h-3 w-3 animate-spin" />
                    {{ statusLabel(it.status) }}
                  </Badge>
                  <span class="truncate font-medium text-foreground">{{ it.stage_label }}</span>
                  <span class="font-mono tabular-nums text-muted-foreground">#{{ it.id }}</span>
                </button>
                <div class="flex items-center gap-1">
                  <Button v-if="it.url" type="button" size="sm" variant="ghost" class="w-8 px-0"
                    title="Ver en grande" :aria-label="`Ver en grande: ${it.stage_label}, folio ${it.id}`" @click="openBig(it)">
                    <Maximize2 class="h-3.5 w-3.5" />
                  </Button>
                  <Button v-if="it.status === 'ready'" type="button" size="sm" variant="secondary" @click="approve(it)">
                    <Check class="h-3.5 w-3.5" /> Aprobar
                  </Button>
                  <Button v-if="canRetryRow(it)" type="button" size="sm" variant="secondary" :disabled="generating" @click="retryRow(it)">
                    <RotateCcw class="h-3.5 w-3.5" /> Reintentar esta etapa
                  </Button>
                  <Button v-if="['ready', 'error', 'rejected'].includes(it.status)" type="button" size="sm" variant="ghost" @click="discard(it)">
                    <Trash2 class="h-3.5 w-3.5" /> Descartar
                  </Button>
                </div>
                <div v-if="it.status === 'rejected' || it.status === 'error'" class="flex w-full items-start gap-2 text-amber-900">
                  <AlertTriangle class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                  <span>{{ it.refusal_reason || it.error_message }}</span>
                </div>
                <div v-if="it.status === 'processing'" class="w-full text-[11px] text-muted-foreground">
                  En proceso desde las <span class="font-mono tabular-nums">{{ formatTime(it.created_at) }}</span>. Si no termina en
                  {{ minutes }} {{ minutes === 1 ? 'minuto' : 'minutos' }}, se marcará como interrumpida y se podrá volver a generar.
                </div>
                <div v-if="it.drift_scores?.length" class="w-full text-[11px] text-muted-foreground">
                  Cambio fuera de la zona: <span class="font-mono tabular-nums">{{ it.drift_scores.map(pct).join(' → ') }}</span>
                  (máximo <span class="font-mono tabular-nums">{{ pct(it.drift_threshold) }}</span>)
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Controles -->
        <div class="space-y-3 rounded-md border border-border p-3">
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
            <!-- La etiqueta envuelve al control: Select pasa sus atributos al div raíz, no al <select>. -->
            <label class="block space-y-1.5">
              <span class="text-xs font-medium text-muted-foreground">Tipo de hallazgo</span>
              <Select v-model="findingKey" class="text-sm">
                <option v-for="f in findings" :key="f.key" :value="f.key">{{ f.label }}</option>
              </Select>
            </label>
            <div class="space-y-1.5 sm:col-span-2">
              <span class="text-xs font-medium text-muted-foreground">Etapas (evolución típica, hasta {{ maxStages }})</span>
              <div class="flex flex-wrap gap-2">
                <label v-for="s in finding?.stages || []" :key="s.key"
                  class="flex cursor-pointer items-center gap-2 rounded-md border px-3 py-1.5 text-sm transition-colors duration-150"
                  :class="stageKeys.includes(s.key) ? 'border-primary bg-teal-50/60 text-foreground' : 'border-border text-muted-foreground hover:bg-muted'">
                  <input type="checkbox" class="accent-primary" :checked="stageKeys.includes(s.key)" @change="toggleStage(s.key)" />
                  {{ s.label }}
                </label>
              </div>
            </div>
          </div>
          <ul v-if="finding" class="space-y-1 text-xs text-muted-foreground">
            <li v-for="s in finding.stages" :key="s.key" :class="stageKeys.includes(s.key) ? '' : 'opacity-50'">
              <span class="font-medium text-foreground">{{ s.label }}:</span> {{ s.typical }}
            </li>
          </ul>
          <div class="space-y-1.5">
            <label class="text-xs font-medium text-muted-foreground" for="ilu-notas">Notas de la consulta (opcional)</label>
            <Textarea id="ilu-notas" v-model="notes" rows="2" maxlength="500" placeholder="Qué se le explicó a la paciente…" class="text-sm" />
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <Button type="button" :disabled="!canGenerate" @click="generate">
              <Loader2 v-if="generating" class="h-4 w-4 animate-spin" />
              <Sparkles v-else class="h-4 w-4" />
              {{ generating ? (progress || 'Generando…') : `Generar ilustración (${stageKeys.length} ${stageKeys.length === 1 ? 'etapa' : 'etapas'})` }}
            </Button>
            <span v-if="!consentSigned" class="text-xs text-muted-foreground">Sin consentimiento firmado no se genera.</span>
            <span v-else-if="zoneOnBackground" class="text-xs text-amber-800">Mueva la zona sobre la mama para generar.</span>
            <span v-else class="text-xs text-muted-foreground">Cada etapa tarda alrededor de 15 segundos.</span>
          </div>
        </div>

        <!-- Aprobadas: constancia de lo que se le enseñó a la paciente; cada renglón se distingue -->
        <div v-if="approvedAll.length" class="space-y-1 rounded-md border border-border bg-muted/20 p-3">
          <div class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Aprobadas</div>
          <div v-for="a in approvedAll" :key="a.id" class="flex items-center gap-1 rounded-md transition-colors duration-150"
            :class="selected?.id === a.id ? 'bg-muted' : ''">
            <button type="button"
              class="flex min-w-0 flex-1 flex-wrap items-center justify-between gap-x-3 gap-y-0.5 rounded-md px-2 py-1 text-left text-xs transition-colors duration-150 hover:bg-muted"
              @click="selected = a">
              <span class="min-w-0 text-foreground">
                <span class="font-mono tabular-nums text-muted-foreground">Folio {{ a.id }}</span>
                · {{ a.finding_label }} · {{ a.stage_label }} · {{ a.source_label || 'Vista sin nombre' }}
              </span>
              <span class="shrink-0 text-muted-foreground">
                Aprobó {{ a.approved_by_name || '—' }} · <span class="font-mono tabular-nums">{{ formatDateTime(a.approved_at) }}</span>
              </span>
            </button>
            <Button v-if="a.url" type="button" size="sm" variant="ghost" class="w-8 shrink-0 px-0"
              title="Ver en grande" :aria-label="`Ver en grande: folio ${a.id}`" @click="openBig(a)">
              <Maximize2 class="h-3.5 w-3.5" />
            </Button>
          </div>
        </div>
      </template>

      <!-- Aviso permanente, además del quemado en la imagen -->
      <p class="rounded-md border border-border bg-muted/20 px-3 py-2 text-xs text-muted-foreground">
        <strong class="text-foreground">Ilustración generada: no es una predicción de su caso ni un diagnóstico.</strong>
        Muestra cómo suele verse en general un hallazgo de ese tipo. No se escribe en la interpretación ni en el informe,
        no se guarda como imagen del estudio, no entra al PACS y no aparece en el portal de la paciente ni en sus ligas de resultados.
        <template v-if="creditsUrl">
          Las mastografías de demostración son de colecciones públicas (CMMD, CC BY 4.0) y la ilustración es material adaptado:
          <a :href="creditsUrl" target="_blank" rel="noopener" class="font-medium text-primary underline-offset-2 hover:underline">créditos y licencias de las imágenes</a>.
        </template>
      </p>
    </template>

    <!-- «Ver en grande»: la imagen rotulada completa (rótulo incluido) al máximo que quepa en la
         ventana. Misma ruta autorizada que la tarjeta; sin descarga ni enlace. Esc o «Cerrar» cierran. -->
    <Dialog v-model:open="bigOpen" title="Ilustración en grande"
      description="Ilustración generada con su rótulo completo. No es una predicción del caso ni un diagnóstico."
      content-class="w-auto max-w-[98vw] max-h-[98vh] overflow-hidden border-slate-800 bg-black">
      <template v-if="bigView">
        <div class="flex h-12 shrink-0 items-center gap-2 border-b border-border bg-card px-4 pr-14 text-xs">
          <Badge :tone="statusTone(bigView.status)" class="shrink-0 gap-1">
            <ShieldCheck v-if="bigView.status === 'approved'" class="h-3 w-3" />
            {{ statusLabel(bigView.status) }}
          </Badge>
          <span class="min-w-0 truncate text-foreground">
            <span class="font-mono tabular-nums text-muted-foreground">Folio {{ bigView.id }}</span>
            · {{ bigView.finding_label }} · {{ bigView.stage_label }}<template v-if="bigView.source_label"> · {{ bigView.source_label }}</template>
          </span>
        </div>
        <div class="flex items-center justify-center bg-black">
          <!-- Alto fijo al de la ventana menos la cabecera (h-12) y los bordes; el ancho lo limita la
               ventana (object-contain). Así también se agranda una imagen chica. -->
          <img :src="bigView.url" class="block h-[calc(98vh-3rem-3px)] w-auto max-w-[98vw] select-none object-contain"
            draggable="false" oncontextmenu="return false" style="user-select:none"
            alt="Ilustración generada en grande, con su rótulo (no es diagnóstico)" />
        </div>
      </template>
    </Dialog>
  </div>
</template>
