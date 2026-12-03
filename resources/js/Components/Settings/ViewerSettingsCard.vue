<script setup>
// Segunda matriz, renglón 28: el administrador decide que el visor nunca reciba imágenes con compresión con
// pérdida, aunque el servidor tenga configurada una para poco ancho de banda. Queda en la bitácora.
import { onMounted, ref } from 'vue';
import { Card, CardHeader, CardTitle, CardContent } from '@/Components/ui/card';
import { requestJson } from '@/lib/http';

const losslessOnly = ref(false);
const loaded = ref(false);
const saving = ref(false);
const message = ref(null);

onMounted(async () => {
  const res = await requestJson('/configuracion/visor');
  if (res.ok) losslessOnly.value = !!res.data.lossless_only;
  loaded.value = res.ok;
});

async function save(value) {
  saving.value = true;
  const res = await requestJson('/configuracion/visor', { method: 'PUT', body: { lossless_only: value } });
  saving.value = false;
  if (res.ok) {
    losslessOnly.value = !!res.data.lossless_only;
    message.value = losslessOnly.value
      ? 'Todos los estudios se cargan y se ven sin compresión con pérdida.'
      : 'El visor usa la compresión que tenga configurada el servidor.';
  } else {
    message.value = res.message;
  }
}
</script>

<template>
  <Card v-if="loaded" data-viewer-settings>
    <CardHeader>
      <CardTitle>Visor de imágenes</CardTitle>
    </CardHeader>
    <CardContent class="space-y-2 text-sm">
      <label class="flex cursor-pointer items-start gap-2">
        <input type="checkbox" class="mt-0.5 h-4 w-4 accent-[var(--primary)]" :checked="losslessOnly" :disabled="saving" @change="save($event.target.checked)" />
        <span>
          <span class="font-medium text-foreground">Cargar y ver todos los estudios sin compresión con pérdida</span>
          <span class="block text-xs text-muted-foreground">
            Con esto encendido, el servidor no manda al visor ningún cuadro con compresión con pérdida (JPEG, JPEG-LS casi
            sin pérdida, JPEG 2000 con pérdida), aunque esté configurado para poco ancho de banda. Las imágenes que el
            equipo ya mandó comprimidas con pérdida se avisan en el visor.
          </span>
        </span>
      </label>
      <p v-if="message" class="text-xs text-muted-foreground">{{ message }}</p>
    </CardContent>
  </Card>
</template>
