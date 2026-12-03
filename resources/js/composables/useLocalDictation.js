// Dictado en vivo con el proveedor local (whisper.cpp en el servidor, sin nube).
//
// Graba con getUserMedia + MediaRecorder (requiere https). Corta el audio en FRAGMENTOS en las pausas
// del médico (o a los 30 s): cada fragmento es un archivo completo, porque se usa un MediaRecorder nuevo
// por fragmento (Chrome entrega webm/opus, Safari mp4/aac). Los fragmentos se suben EN ORDEN, uno a la
// vez, a /interpretations/dictate/segment y el texto va apareciendo mientras se dicta. Al detener, el
// texto completo se separa en secciones (/interpretations/dictate/structure) y se abre la vista previa.
import { ref, computed, onBeforeUnmount } from 'vue';

// Cortes (ms). Fragmentos cortos solo en pausas largas; desde 15 s, en cualquier pausa; tope de 30 s.
export const CUT = {
  tick: 100,
  longPauseFrom: 4000,
  longPause: 1500,
  shortPauseFrom: 15000,
  shortPause: 600,
  max: 30000,
  minSpeech: 300, // con menos voz que esto, las pausas no cortan (solo el tope)
};
// Un fragmento cuyo pico no llega a esto es silencio de verdad y no se sube. Es un umbral muy bajo a
// propósito: con un micrófono flojo es mejor subir de más (el VAD del servidor descarta el silencio en
// ~0.1 s) que perder dictado.
const SILENCE_PEAK = 0.003;
const REQUEST_TIMEOUT_MS = 60000;
const MIME_TYPES = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4;codecs=mp4a.40.2', 'audio/mp4', 'audio/ogg;codecs=opus'];

/** ¿Hay que cerrar el fragmento actual? Pura, para poder probarla sin navegador. */
export function shouldCut({ elapsedMs, speechMs, silenceMs }) {
  if (elapsedMs >= CUT.max) return true;
  if (speechMs < CUT.minSpeech) return false;
  if (elapsedMs >= CUT.shortPauseFrom && silenceMs >= CUT.shortPause) return true;
  return elapsedMs >= CUT.longPauseFrom && silenceMs >= CUT.longPause;
}

/** Mensaje para cuando el navegador no da el micrófono, con cómo habilitarlo en Chrome y en Safari. */
export function microphoneError(err) {
  const name = err?.name || '';
  if (name === 'insecure') {
    return {
      title: 'El dictado necesita una conexión segura',
      message: `Abre el sistema con https://${window.location.host} (no con la IP ni con http).`,
      help: [],
    };
  }
  if (name === 'unsupported') {
    return {
      title: 'Este navegador no puede grabar audio',
      message: 'Usa Chrome o Safari actualizados para dictar.',
      help: [],
    };
  }
  if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') {
    return {
      title: 'No se encontró un micrófono',
      message: 'Conecta un micrófono (o revisa que esté encendido) y vuelve a pulsar Dictar.',
      help: [],
    };
  }
  if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') {
    return {
      title: 'El micrófono está ocupado',
      message: 'Otra aplicación lo está usando (Zoom, Teams, otra pestaña) o el sistema lo bloqueó. Ciérrala y vuelve a intentar.',
      help: [],
    };
  }
  return {
    title: 'El navegador no tiene permiso para usar el micrófono',
    message: 'Habilítalo para este sitio, recarga la página y vuelve a pulsar Dictar:',
    help: [
      'Chrome: clic en el ícono a la izquierda de la dirección (candado o controles) → Micrófono → Permitir.',
      'Safari: menú Safari → Configuración… → Sitios web → Micrófono → elige «Permitir» para este sitio.',
      'Si sigue sin funcionar en Mac: Configuración del Sistema → Privacidad y seguridad → Micrófono → activa tu navegador.',
    ],
  };
}

function newId() {
  if (window.crypto?.randomUUID) return window.crypto.randomUUID();
  return 'xxxxxxxx-xxxx-4xxx-8xxx-xxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16));
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * @param {{ csrfToken: () => string, onFinished: (r: {structured: object, text: string}) => void }} options
 */
export function useLocalDictation({ csrfToken, onFinished }) {
  // idle | requesting (pidiendo el micrófono) | recording | finishing (terminando de transcribir) | error
  const status = ref('idle');
  const transcript = ref('');
  const pending = ref(0);
  const seconds = ref(0);
  const level = ref(0);
  const skipped = ref(0);
  const error = ref(null);

  let stream = null;
  let audioCtx = null;
  let analyser = null;
  let samples = null;
  let mimeType = '';
  let dictationId = '';
  let nextIndex = 0;
  let current = null; // { recorder, chunks, index, startedAt, speechMs, silenceMs, peak, done }
  let ticker = null;
  let clock = null;
  let noiseFloor = 0.01;
  let texts = [];
  let queue = [];
  let sending = false;

  const elapsedLabel = computed(() => {
    const m = Math.floor(seconds.value / 60);
    return `${String(m).padStart(2, '0')}:${String(seconds.value % 60).padStart(2, '0')}`;
  });

  function headers() {
    return { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' };
  }

  async function start() {
    if (status.value === 'recording' || status.value === 'requesting' || status.value === 'finishing') return;
    error.value = null;
    if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia) {
      error.value = microphoneError({ name: 'insecure' });
      status.value = 'error';
      return;
    }
    if (typeof window.MediaRecorder === 'undefined') {
      error.value = microphoneError({ name: 'unsupported' });
      status.value = 'error';
      return;
    }

    status.value = 'requesting';
    // El AudioContext se crea dentro del clic: Safari lo deja suspendido si nace después de un await.
    const Ctx = window.AudioContext || window.webkitAudioContext;
    audioCtx = Ctx ? new Ctx() : null;
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true },
      });
    } catch (err) {
      releaseMicrophone();
      error.value = microphoneError(err);
      status.value = 'error';
      return;
    }

    mimeType = MIME_TYPES.find((t) => MediaRecorder.isTypeSupported(t)) || '';
    if (audioCtx) {
      audioCtx.resume().catch(() => {});
      analyser = audioCtx.createAnalyser();
      analyser.fftSize = 2048;
      audioCtx.createMediaStreamSource(stream).connect(analyser);
      samples = new Float32Array(analyser.fftSize);
    }


    dictationId = newId();
    nextIndex = 0;
    texts = [];
    queue = [];
    transcript.value = '';
    pending.value = 0;
    skipped.value = 0;
    seconds.value = 0;
    noiseFloor = 0.01;
    status.value = 'recording';
    current = beginSegment();
    ticker = setInterval(tick, CUT.tick);
    clock = setInterval(() => { seconds.value += 1; }, 1000);
  }

  function beginSegment() {
    const segment = { recorder: null, chunks: [], index: nextIndex++, startedAt: Date.now(), speechMs: 0, silenceMs: 0, peak: 0, done: null };
    const recorder = new MediaRecorder(stream, mimeType ? { mimeType, audioBitsPerSecond: 48000 } : undefined);
    segment.recorder = recorder;
    segment.done = new Promise((resolve) => {
      recorder.ondataavailable = (e) => { if (e.data && e.data.size > 0) segment.chunks.push(e.data); };
      recorder.onstop = () => {
        if (segment.peak >= SILENCE_PEAK && status.value !== 'error' && status.value !== 'idle') {
          const blob = new Blob(segment.chunks, { type: recorder.mimeType || mimeType || 'audio/webm' });
          enqueue(segment.index, blob);
        }
        resolve();
      };
    });
    recorder.start();
    return segment;
  }

  // Cada 100 ms: nivel de voz (RMS) contra un piso de ruido que se adapta despacio. Si el navegador no
  // da el medidor (AudioContext suspendido), todo cuenta como voz: se corta solo por el tope de 30 s.
  function tick() {
    if (!current) return;
    let voiced = true;
    if (analyser && audioCtx?.state === 'running') {
      analyser.getFloatTimeDomainData(samples);
      let sum = 0;
      for (let i = 0; i < samples.length; i++) sum += samples[i] * samples[i];
      const rms = Math.sqrt(sum / samples.length);
      noiseFloor = rms < noiseFloor ? rms : noiseFloor + (rms - noiseFloor) * 0.005;
      voiced = rms > Math.max(0.005, noiseFloor * 3);
      current.peak = Math.max(current.peak, rms);
      level.value = Math.min(1, rms * 8);
    } else {
      current.peak = 1;
    }

    if (voiced) {
      current.speechMs += CUT.tick;
      current.silenceMs = 0;
    } else {
      current.silenceMs += CUT.tick;
    }

    if (shouldCut({ elapsedMs: Date.now() - current.startedAt, speechMs: current.speechMs, silenceMs: current.silenceMs })) {
      // El nuevo arranca antes de cerrar el anterior: sin hueco aunque el corte caiga a media palabra.
      const previous = current;
      current = beginSegment();
      previous.recorder.stop();
    }
  }

  function enqueue(index, blob) {
    queue.push({ index, blob, tries: 0 });
    pending.value += 1;
    pump();
  }

  async function pump() {
    if (sending || !queue.length) return;
    sending = true;
    const item = queue[0];
    const outcome = await send(item);
    sending = false;
    if (status.value === 'error' || status.value === 'idle') return;

    if (outcome === 'retry') {
      pump();
      return;
    }
    queue.shift();
    pending.value = Math.max(0, pending.value - 1);
    pump();
    maybeFinish();
  }

  /** Sube un fragmento. Devuelve 'ok', 'skip' (audio ilegible) o 'retry'; los errores graves paran todo. */
  async function send(item) {
    const fd = new FormData();
    const ext = item.blob.type.includes('mp4') ? 'm4a' : item.blob.type.includes('ogg') ? 'ogg' : 'webm';
    fd.append('audio', item.blob, `fragmento.${ext}`);
    fd.append('segment', String(item.index));
    fd.append('dictation', dictationId);

    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
    let res;
    try {
      res = await fetch('/interpretations/dictate/segment', {
        method: 'POST', headers: headers(), credentials: 'same-origin', body: fd, signal: controller.signal,
      });
    } catch (err) {
      clearTimeout(timer);
      item.tries += 1;
      if (item.tries <= 1) { await sleep(1500); return 'retry'; }
      fail(err?.name === 'AbortError'
        ? { title: 'La transcripción tardó demasiado', message: 'El servidor no respondió en 60 segundos. Revisa tu conexión y vuelve a dictar.' }
        : { title: 'Se perdió la conexión con el servidor', message: 'Revisa tu conexión a internet y vuelve a dictar.' });
      return 'stop';
    }
    clearTimeout(timer);

    const data = await res.json().catch(() => ({}));
    if (res.ok) {
      texts[item.index] = (data.text || '').trim();
      transcript.value = texts.filter(Boolean).join(' ');
      return 'ok';
    }
    if (res.status === 422) { skipped.value += 1; return 'skip'; }
    if (res.status === 429 && item.tries < 5) { item.tries += 1; await sleep(3000); return 'retry'; }
    if (res.status === 503) {
      fail({ title: 'Dictado local no disponible', message: data.error || 'El servicio de dictado del servidor no responde. Avisa a sistemas.' });
      return 'stop';
    }
    if (res.status === 401 || res.status === 419) {
      fail({ title: 'Tu sesión expiró', message: 'Recarga la página e inicia sesión de nuevo.' });
      return 'stop';
    }
    if (res.status >= 500 && item.tries < 1) { item.tries += 1; await sleep(1500); return 'retry'; }
    fail({ title: 'No se pudo transcribir el dictado', message: data.error || data.message || `El servidor respondió ${res.status}.` });
    return 'stop';
  }

  /** Detener: cierra el último fragmento, espera a que terminen los pendientes y separa en secciones. */
  async function stop() {
    if (status.value !== 'recording') return;
    status.value = 'finishing';
    clearInterval(ticker);
    clearInterval(clock);
    const last = current;
    current = null;
    if (last && last.recorder.state !== 'inactive') {
      last.recorder.stop();
      await last.done;
    }
    releaseMicrophone();
    maybeFinish();
  }

  function maybeFinish() {
    if (status.value === 'finishing' && pending.value === 0 && !sending) finish();
  }

  async function finish() {
    const text = transcript.value.trim();
    if (!text) {
      status.value = 'idle';
      error.value = { title: 'No se detectó voz', message: 'No se escuchó nada en la grabación. Revisa el micrófono y vuelve a intentar.', help: [] };
      return;
    }
    try {
      const res = await fetch('/interpretations/dictate/structure', {
        method: 'POST',
        headers: { ...headers(), 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ text }),
      });
      const data = await res.json().catch(() => ({}));
      // Si la separación falla, el texto no se pierde: todo va a Hallazgos.
      const structured = res.ok && data.structured
        ? data.structured
        : { tecnica: '', hallazgos: text, impresion: '', diagnoses: [] };
      onFinished({ structured, text });
    } catch {
      onFinished({ structured: { tecnica: '', hallazgos: text, impresion: '', diagnoses: [] }, text });
    }
    status.value = 'idle';
    transcript.value = '';
  }

  /** Error grave: deja de grabar y descarta la cola. Lo ya transcrito se conserva (salvage()). */
  function fail({ title, message }) {
    status.value = 'error';
    error.value = { title, message, help: [] };
    clearInterval(ticker);
    clearInterval(clock);
    if (current && current.recorder.state !== 'inactive') current.recorder.stop();
    current = null;
    queue = [];
    pending.value = 0;
    releaseMicrophone();
  }

  /** Tras un error, lleva lo que sí se transcribió a la vista previa. */
  function salvage() {
    if (!transcript.value.trim()) return;
    error.value = null;
    status.value = 'finishing';
    finish();
  }

  function dismissError() {
    error.value = null;
    if (status.value === 'error') status.value = 'idle';
    transcript.value = '';
  }

  function releaseMicrophone() {
    if (stream) { stream.getTracks().forEach((t) => t.stop()); stream = null; }
    if (audioCtx) { audioCtx.close().catch(() => {}); audioCtx = null; analyser = null; }
    level.value = 0;
  }

  function toggle() {
    if (status.value === 'recording') return stop();
    return start();
  }

  onBeforeUnmount(() => {
    status.value = 'idle';
    clearInterval(ticker);
    clearInterval(clock);
    if (current && current.recorder.state !== 'inactive') current.recorder.stop();
    current = null;
    queue = [];
    releaseMicrophone();
  });

  return { status, transcript, pending, elapsedLabel, level, skipped, error, toggle, salvage, dismissError };
}
