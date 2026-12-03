<script setup>
// Lector de códigos de barras y QR (matriz 2, renglones 41 y 58). Dos caminos:
//  - lector tipo teclado: teclea el código muy rápido y termina con Enter; se reconoce aunque el foco no esté en
//    ningún campo (o en el campo «Escanear»);
//  - cámara del navegador (BarcodeDetector): Chrome y Edge en escritorio y Android. En otros navegadores se avisa
//    y se usa el lector tipo teclado.
// El servidor (/escaneo/resolver) dice a qué estudio o paciente corresponde y devuelve la búsqueda a aplicar.
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { requestJson } from '@/lib/http';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { ScanBarcode, Camera, X } from 'lucide-vue-next';

const emit = defineEmits(['found']);
const code = ref('');
const message = ref('');
const cameraOpen = ref(false);
const video = ref(null);
let stream = null;
let timer = null;

async function resolve(raw) {
  const text = String(raw || '').trim();
  if (!text) return;
  const res = await requestJson('/escaneo/resolver', { method: 'POST', body: { code: text } });
  if (!res.ok) { message.value = res.message || 'No se pudo leer el código.'; return; }
  message.value = res.data.kind === 'none' ? res.data.label : `Leído: ${res.data.label}`;
  if (res.data.query) emit('found', res.data);
  code.value = '';
}

// Lector tipo teclado fuera de cualquier campo: teclas a menos de 35 ms entre sí y Enter al final.
let buffer = '';
let last = 0;
function onKey(e) {
  const t = e.target;
  const editable = t && (t.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName));
  if (editable) return;
  const now = performance.now();
  if (now - last > 35) buffer = '';
  last = now;
  if (e.key === 'Enter') {
    if (buffer.length >= 4) { e.preventDefault(); resolve(buffer); }
    buffer = '';
  } else if (e.key.length === 1) {
    buffer += e.key;
  }
}
onMounted(() => window.addEventListener('keydown', onKey));

const cameraSupported = typeof window !== 'undefined' && 'BarcodeDetector' in window && !!navigator.mediaDevices?.getUserMedia;

async function openCamera() {
  message.value = '';
  if (!cameraSupported) {
    message.value = 'Este navegador no lee códigos con la cámara (sí Chrome y Edge). Usa el lector tipo teclado.';
    return;
  }
  try {
    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
  } catch {
    message.value = 'No se pudo usar la cámara: revisa el permiso del navegador.';
    return;
  }
  cameraOpen.value = true;
  await new Promise((r) => setTimeout(r, 0));
  video.value.srcObject = stream;
  await video.value.play();
  const detector = new window.BarcodeDetector({ formats: ['qr_code', 'code_128', 'code_39', 'ean_13', 'pdf417', 'data_matrix'] });
  timer = setInterval(async () => {
    try {
      const found = await detector.detect(video.value);
      if (found.length) { const value = found[0].rawValue; closeCamera(); resolve(value); }
    } catch { /* cuadro sin código */ }
  }, 300);
}
function closeCamera() {
  clearInterval(timer);
  stream?.getTracks().forEach((t) => t.stop());
  stream = null;
  cameraOpen.value = false;
}
onBeforeUnmount(() => { window.removeEventListener('keydown', onKey); closeCamera(); });
</script>

<template>
  <div class="space-y-1">
    <div class="flex gap-1">
      <div class="relative min-w-0 flex-1">
        <ScanBarcode class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
        <Input
          id="scan-code"
          v-model="code"
          class="pl-9"
          placeholder="Escanear código, credencial o QR…"
          aria-label="Código leído"
          autocomplete="off"
          @keyup.enter="resolve(code)"
        />
      </div>
      <Button type="button" variant="secondary" size="icon" title="Leer con la cámara" aria-label="Leer con la cámara" @click="openCamera"><Camera class="h-4 w-4" /></Button>
    </div>
    <p v-if="message" class="text-xs text-muted-foreground" role="status" data-scan-message>{{ message }}</p>
    <div v-if="cameraOpen" class="relative overflow-hidden rounded-md border border-border bg-black">
      <video ref="video" class="max-h-64 w-full object-contain" muted playsinline />
      <Button type="button" variant="secondary" size="icon" class="absolute right-2 top-2" aria-label="Cerrar cámara" @click="closeCamera"><X class="h-4 w-4" /></Button>
    </div>
  </div>
</template>
