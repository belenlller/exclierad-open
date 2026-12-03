<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Lock, Mail, Send, Building2, MailCheck } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

// Flujo de reemisión: el enlace se bloqueó tras 5 fechas incorrectas. Sin PHI: no dice de quién
// es el enlace ni qué estudio abre.
const brand = useBrand();

defineProps({ error: String, status: String, maxAttempts: Number });

const email = ref('');
const sending = ref(false);

function requestLink() {
  sending.value = true;
  router.post('/resultados/solicitar-enlace', { email: email.value }, {
    onSuccess: () => { email.value = ''; },
    onFinish: () => { sending.value = false; },
  });
}
</script>

<template>
  <Head title="Enlace bloqueado">
    <meta name="robots" content="noindex, nofollow" />
  </Head>

  <div class="font-sans flex min-h-screen flex-col items-center justify-center bg-background px-4 py-10 text-foreground">
    <div class="w-full max-w-md">
      <div class="mb-6">
        <BrandMark :title="brand.clinic_name" subtitle="Portal de pacientes" />
      </div>

      <div class="rounded-lg border border-border bg-card p-6 shadow-sm">
        <div class="mb-3 flex items-center gap-2">
          <Lock class="h-5 w-5 text-rose-600" />
          <h1 class="text-base font-semibold">Este enlace se bloqueó</h1>
        </div>
        <p v-if="error" class="mb-3 text-sm text-rose-600" role="alert">{{ error }}</p>
        <p v-else class="mb-3 text-sm text-muted-foreground">
          Por su seguridad, después de {{ maxAttempts }} fechas de nacimiento incorrectas el enlace deja de
          funcionar. Su resultado sigue a salvo; solo necesita un enlace nuevo.
        </p>

        <div v-if="status" class="mb-4 flex items-start gap-2 rounded-md border border-teal-200 bg-teal-50 px-3 py-2.5 text-sm text-teal-800" role="status">
          <MailCheck class="mt-0.5 h-4 w-4 shrink-0" />
          <span>{{ status }}</span>
        </div>

        <section class="space-y-3 border-t border-border pt-4">
          <h2 class="flex items-center gap-2 text-sm font-medium"><Mail class="h-4 w-4 text-teal-600" />Pedir un enlace nuevo por correo</h2>
          <form class="space-y-3" @submit.prevent="requestLink">
            <div class="space-y-1.5">
              <Label for="email">Correo registrado en la clínica</Label>
              <Input id="email" v-model="email" type="email" required autocomplete="email" placeholder="nombre@correo.com" />
              <p v-if="$page.props.errors.email" class="text-sm text-rose-600">{{ $page.props.errors.email }}</p>
            </div>
            <Button type="submit" class="w-full" :disabled="sending">
              <Send class="h-4 w-4" />
              {{ sending ? 'Enviando…' : 'Enviarme un enlace nuevo' }}
            </Button>
          </form>
        </section>

        <section class="mt-5 space-y-1.5 border-t border-border pt-4">
          <h2 class="flex items-center gap-2 text-sm font-medium"><Building2 class="h-4 w-4 text-teal-600" />O acuda a recepción</h2>
          <p class="text-sm text-muted-foreground">
            Presente una identificación oficial (INE) y le entregaremos una ficha con un código QR nuevo.
            <span v-if="brand.contact_phone"> Teléfono: {{ brand.contact_phone }}.</span>
          </p>
        </section>
      </div>

      <PortalPrivacyNotice class="mt-6" />
    </div>
  </div>
</template>
