<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { Dialog } from '@/Components/ui/dialog';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import { dialogState as s } from '@/composables/useDialogs';

// Pinta los diálogos de useDialogs (confirmar, pedir un dato, avisar) con el mismo
// formato que «Cancelar cobro»: cabecera, cuerpo y pie con botones siempre visibles.
const field = ref(null);

const blocked = computed(() => s.kind === 'prompt' && (
  (s.required && !String(s.value).trim())
  || (s.minLength > 0 && String(s.value).trim().length < s.minLength)
));

function accept() {
  if (!s.resolve) return;
  if (s.kind === 'prompt') {
    if (blocked.value) return;
    const err = s.validate ? s.validate(String(s.value)) : null;
    if (err) { s.error = err; return; }
    s.resolve(String(s.value));
  } else {
    s.resolve(s.kind === 'confirm' ? true : undefined);
  }
}

// Cerrar con Escape, la X o el fondo equivale a cancelar.
function onOpen(v) {
  if (!v && s.resolve) s.resolve(undefined);
}

watch(() => s.value, () => { s.error = ''; });
watch(() => s.open, async (v) => {
  if (v && s.kind === 'prompt') {
    await nextTick();
    field.value?.$el?.focus?.();
  }
});
</script>

<template>
  <Dialog :open="s.open" variant="modal" :title="s.title || 'Confirmar'" content-class="max-w-[480px]" @update:open="onOpen">
    <form class="flex min-h-0 flex-col" @submit.prevent="accept">
      <div class="shrink-0 border-b border-border px-5 py-4 pr-12">
        <h2 class="text-base font-semibold text-foreground">{{ s.title || (s.kind === 'alert' ? 'Aviso' : 'Confirmar') }}</h2>
      </div>
      <div class="min-h-0 flex-1 space-y-3 overflow-y-auto px-5 py-4">
        <p v-if="s.message" class="whitespace-pre-line text-sm text-foreground">{{ s.message }}</p>
        <div v-if="s.kind === 'prompt'">
          <Label v-if="s.label" for="app-dialog-field" class="mb-1 block text-xs">{{ s.label }}{{ s.required ? ' *' : '' }}</Label>
          <Textarea v-if="s.multiline" id="app-dialog-field" ref="field" v-model="s.value" rows="3" :placeholder="s.placeholder" />
          <Input v-else id="app-dialog-field" ref="field" v-model="s.value" :inputmode="s.inputmode" :placeholder="s.placeholder" autocomplete="off" />
          <p v-if="s.minLength > 0" class="mt-1 text-[11px] text-muted-foreground">Mínimo {{ s.minLength }} caracteres.</p>
        </div>
        <div v-if="s.error" class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ s.error }}</div>
      </div>
      <div class="flex shrink-0 justify-end gap-2 border-t border-border px-5 py-3">
        <Button v-if="s.kind !== 'alert'" type="button" variant="secondary" @click="s.resolve && s.resolve(undefined)">{{ s.cancelText }}</Button>
        <Button type="submit" :variant="s.tone === 'destructive' ? 'destructive' : 'primary'" :disabled="blocked">{{ s.confirmText }}</Button>
      </div>
    </form>
  </Dialog>
</template>
