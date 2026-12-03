<script setup>
import { ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { ClipboardCheck } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import BrandMark from '@/Components/BrandMark.vue';
import FormRenderer from '@/Components/Informes/FormRenderer.vue';

// Cuestionario que el paciente contesta desde su teléfono (cédula 103). Sin sesión y sin datos del
// paciente ni del estudio en pantalla: el enlace sirve una vez y caduca.
const props = defineProps({
  expired: Boolean,
  done: Boolean,
  token: String,
  title: String,
  fields: { type: Array, default: () => [] },
});
const page = usePage();
const data = ref({});
const sending = ref(false);
function submit() {
  sending.value = true;
  router.post(`/cuestionario/${props.token}`, { data: data.value }, { onFinish: () => { sending.value = false; } });
}
</script>

<template>
  <Head :title="title || 'Cuestionario'" />
  <div class="min-h-screen bg-background px-4 py-8">
    <div class="mx-auto max-w-xl space-y-5">
      <BrandMark />
      <div v-if="expired" class="rounded-lg border border-border bg-card p-5 text-sm text-muted-foreground">
        Este enlace ya se usó o caducó. Pide uno nuevo en recepción.
      </div>
      <div v-else-if="done" class="rounded-lg border border-border bg-card p-5 text-sm">
        <p class="flex items-center gap-2 font-medium text-foreground"><ClipboardCheck class="h-5 w-5 text-[var(--success)]" /> Gracias, recibimos tus respuestas.</p>
        <p class="mt-1 text-muted-foreground">Ya puedes cerrar esta página.</p>
      </div>
      <form v-else class="space-y-5 rounded-lg border border-border bg-card p-5" @submit.prevent="submit">
        <h1 class="text-lg font-semibold text-foreground">{{ title }}</h1>
        <FormRenderer v-model="data" :fields="fields" :errors="page.props.errors || {}" />
        <Button type="submit" class="w-full" :disabled="sending">{{ sending ? 'Enviando…' : 'Enviar respuestas' }}</Button>
      </form>
    </div>
  </div>
</template>
