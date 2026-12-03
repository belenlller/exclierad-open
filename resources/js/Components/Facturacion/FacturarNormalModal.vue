<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ReceiptText, X } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import ClienteSelector from '@/Components/Facturacion/ClienteSelector.vue';

const props = defineProps({
  paymentId: { type: Number, default: null },
  patient: { type: Object, default: null },
});
const open = defineModel('open', { default: false });

const clientSel = ref(null);
const submitting = ref(false);

function submit() {
  if (!props.paymentId || !clientSel.value) return;
  submitting.value = true;
  router.post('/facturas/normal', {
    payment_id: props.paymentId,
    ...clientSel.value,
  }, {
    preserveScroll: true,
    onFinish: () => { submitting.value = false; },
    onSuccess: () => { open.value = false; clientSel.value = null; },
  });
}
</script>

<template>
  <div v-if="open" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/40 p-4">
    <div class="my-8 w-full max-w-lg rounded-xl border border-border bg-card shadow-xl">
      <div class="flex items-center justify-between border-b border-border px-5 py-3">
        <h3 class="flex items-center gap-2 text-base font-semibold text-foreground">
          <ReceiptText class="h-[18px] w-[18px] text-primary" /> Generar factura (CFDI)
        </h3>
        <button @click="open = false" class="text-muted-foreground hover:text-foreground"><X class="h-5 w-5" /></button>
      </div>
      <div class="space-y-3 p-5">
        <p class="text-xs text-muted-foreground">
          Cobro #{{ paymentId }} · CFDI PUE del mes en curso. Selecciona o crea el cliente fiscal.
        </p>
        <ClienteSelector v-model="clientSel" :patient="patient" />
      </div>
      <div class="flex items-center justify-end gap-2 border-t border-border px-5 py-3">
        <Button variant="ghost" @click="open = false">Cancelar</Button>
        <Button variant="primary" :disabled="!clientSel || submitting" @click="submit">
          {{ submitting ? 'Timbrando…' : 'Timbrar CFDI' }}
        </Button>
      </div>
    </div>
  </div>
</template>
