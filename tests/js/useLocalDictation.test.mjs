// Dictado local en vivo (resources/js/composables/useLocalDictation.js) con las APIs del navegador
// simuladas: MediaRecorder, AudioContext, getUserMedia y fetch. Sin micrófono real ni red.
// Correr desde la raíz del repo:  node --test tests/js/useLocalDictation.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { useLocalDictation, shouldCut, CUT } from '../../resources/js/composables/useLocalDictation.js';

const REAL_CUT = { ...CUT };
const SHORT_CUT = { longPauseFrom: 500, longPause: 300, shortPauseFrom: 2000, shortPause: 200, max: 3000, minSpeech: 200 };

test('cortes: tope de 30 s, pausas largas en fragmentos cortos y breves desde 15 s', (t) => {
  Object.assign(CUT, REAL_CUT);
  t.after(() => Object.assign(CUT, SHORT_CUT));
  assert.equal(shouldCut({ elapsedMs: 30000, speechMs: 0, silenceMs: 0 }), true);
  assert.equal(shouldCut({ elapsedMs: 20000, speechMs: 0, silenceMs: 20000 }), false);
  assert.equal(shouldCut({ elapsedMs: 3000, speechMs: 2000, silenceMs: 2000 }), false);
  assert.equal(shouldCut({ elapsedMs: 6000, speechMs: 3000, silenceMs: 1000 }), false);
  assert.equal(shouldCut({ elapsedMs: 6000, speechMs: 3000, silenceMs: 1500 }), true);
  assert.equal(shouldCut({ elapsedMs: 15000, speechMs: 9000, silenceMs: 500 }), false);
  assert.equal(shouldCut({ elapsedMs: 15000, speechMs: 9000, silenceMs: 600 }), true);
});

// El resto usa cortes en escala corta para que las pruebas duren segundos.
Object.assign(CUT, SHORT_CUT);

let level = () => 0;                 // nivel RMS en función del tiempo desde el inicio
let t0 = 0;
let calls = [];
let segmentReply = () => null;       // null = respuesta normal
globalThis.window = globalThis;
window.location = { host: 'sistema.ejemplo.test' };
window.isSecureContext = true;
let micError = null;
Object.defineProperty(globalThis.navigator, 'mediaDevices', { configurable: true, value: {
  getUserMedia: async () => { if (micError) throw micError; return { getTracks: () => [{ stop() {} }] }; },
} });
class FakeRecorder {
  static isTypeSupported(t) { return t === 'audio/webm;codecs=opus'; }
  constructor(stream, opts) { this.mimeType = opts?.mimeType || ''; this.state = 'inactive'; }
  start() { this.state = 'recording'; }
  stop() { this.state = 'inactive'; setTimeout(() => { this.ondataavailable({ data: new Blob(['audio']) }); this.onstop(); }, 5); }
}
window.MediaRecorder = FakeRecorder;
window.AudioContext = class {
  constructor() { this.state = 'running'; }
  resume() { return Promise.resolve(); }
  close() { return Promise.resolve(); }
  createAnalyser() { return { fftSize: 2048, getFloatTimeDomainData(a) { a.fill(level(Date.now() - t0)); } }; }
  createMediaStreamSource() { return { connect() {} }; }
};
globalThis.fetch = async (url, opts) => {
  if (url.endsWith('/segment')) {
    const i = Number(opts.body.get('segment'));
    calls.push({ url, i, dictation: opts.body.get('dictation'), file: opts.body.get('audio').name });
    await new Promise((r) => setTimeout(r, 20 + Math.random() * 200));
    const custom = segmentReply(i);
    if (custom) return new Response(JSON.stringify(custom.body), { status: custom.status });
    return new Response(JSON.stringify({ segment: i, text: 'frase' + i + '.' }), { status: 200 });
  }
  calls.push({ url, text: JSON.parse(opts.body).text });
  return new Response(JSON.stringify({ structured: { tecnica: '', hallazgos: JSON.parse(opts.body).text, impresion: '', diagnoses: [] } }), { status: 200 });
};
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
// Habla 1 s, pausa 0.5 s, en ciclo.
const talking = (ms) => (ms % 1500 < 1000 ? 0.1 : 0.0005);
function setup() {
  calls = []; segmentReply = () => null; micError = null; level = talking;
  let finished = null;
  const d = useLocalDictation({ csrfToken: () => 'tok', onFinished: (r) => { finished = r; } });
  return { d, done: () => finished };
}
async function waitFor(fn, ms = 5000) { const end = Date.now() + ms; while (!fn() && Date.now() < end) await sleep(20); return fn(); }

test('corta en las pausas, sube en orden y al detener abre la vista previa con todo el texto', async () => {
  const { d, done } = setup();
  t0 = Date.now(); await d.toggle();
  assert.equal(d.status.value, 'recording');
  await sleep(4600);
  assert.ok(d.transcript.value.startsWith('frase0.'), 'el texto aparece mientras se dicta: ' + d.transcript.value);
  await d.toggle();
  assert.ok(await waitFor(done), 'onFinished');
  const segs = calls.filter((c) => c.url.endsWith('/segment'));
  assert.ok(segs.length >= 3, 'varios fragmentos: ' + segs.length);
  assert.deepEqual(segs.map((c) => c.i), segs.map((_, k) => k), 'en orden y sin huecos');
  assert.equal(new Set(segs.map((c) => c.dictation)).size, 1, 'un solo id de dictado');
  assert.equal(segs[0].file, 'fragmento.webm');
  assert.equal(done().text, segs.map((c) => 'frase' + c.i + '.').join(' '));
  assert.equal(d.status.value, 'idle');
});

test('503: deja de grabar, avisa «Dictado local no disponible» y deja usar lo transcrito', async () => {
  const { d, done } = setup();
  segmentReply = (i) => (i === 1 ? { status: 503, body: { error: 'El dictado local no está disponible en este momento.' } } : null);
  t0 = Date.now(); await d.toggle();
  assert.ok(await waitFor(() => d.status.value === 'error', 8000));
  assert.equal(d.error.value.title, 'Dictado local no disponible');
  assert.equal(d.transcript.value, 'frase0.');
  d.salvage();
  assert.ok(await waitFor(done));
  assert.equal(done().text, 'frase0.');
});

test('422 en un fragmento: se omite y el dictado sigue', async () => {
  const { d, done } = setup();
  segmentReply = (i) => (i === 0 ? { status: 422, body: { error: 'No se pudo leer el audio de la grabación.' } } : null);
  t0 = Date.now(); await d.toggle(); await sleep(3200); await d.toggle();
  assert.ok(await waitFor(done));
  assert.equal(d.skipped.value, 1);
  assert.ok(!done().text.includes('frase0'));
  assert.ok(done().text.includes('frase1.'));
});

test('micrófono negado: explica cómo habilitarlo en Chrome y en Safari', async () => {
  const { d } = setup();
  micError = Object.assign(new Error('denied'), { name: 'NotAllowedError' });
  await d.toggle();
  assert.equal(d.status.value, 'error');
  assert.match(d.error.value.title, /permiso/);
  assert.ok(d.error.value.help.some((h) => h.startsWith('Chrome:')));
  assert.ok(d.error.value.help.some((h) => h.startsWith('Safari:')));
});

test('sin https: lo dice con el dominio actual', async () => {
  const { d } = setup();
  window.isSecureContext = false;
  await d.toggle();
  window.isSecureContext = true;
  assert.match(d.error.value.title, /conexión segura/);
  assert.match(d.error.value.message, /https:\/\/sistema\.ejemplo\.test/);
});

test('puro silencio: no sube nada y avisa que no se detectó voz', async () => {
  const { d, done } = setup();
  level = () => 0.0005;
  t0 = Date.now(); await d.toggle(); await sleep(3400); await d.toggle();
  await sleep(100);
  assert.equal(calls.length, 0);
  assert.equal(done(), null);
  assert.equal(d.error.value.title, 'No se detectó voz');
});
