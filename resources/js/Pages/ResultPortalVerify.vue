<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { ShieldCheck } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

defineProps({ error: String, attemptsLeft: Number });

const birthDate = ref('');
const submitting = ref(false);

function submit() {
  if (!birthDate.value) return;
  submitting.value = true;
  router.post('/resultados/verificar', { birth_date: birthDate.value }, {
    onFinish: () => { submitting.value = false; },
  });
}
</script>

<template>
  <Head title="Verifique su identidad">
    <meta name="robots" content="noindex, nofollow" />
  </Head>

  <div class="font-sans flex min-h-screen flex-col items-center justify-center bg-background px-4 text-foreground">
    <div class="w-full max-w-md">
      <div class="mb-6">
        <BrandMark :title="brand.clinic_name" subtitle="Portal de pacientes" />
      </div>

      <div class="rounded-xl border border-border bg-card p-6 shadow-sm">
        <div class="mb-4 flex items-center gap-2">
          <ShieldCheck class="h-5 w-5 text-teal-600" />
          <h1 class="text-base font-semibold">Verifique su identidad</h1>
        </div>
        <p class="mb-5 text-sm text-muted-foreground">
          Por su seguridad, confirme su <strong>fecha de nacimiento</strong> para ver su resultado.
          Se la pediremos cada vez que abra el enlace o escanee el código QR.
        </p>

        <form class="space-y-4" @submit.prevent="submit">
          <div class="space-y-1.5">
            <Label>Fecha de nacimiento</Label>
            <Input v-model="birthDate" type="date" required />
          </div>

          <p v-if="error" class="text-sm text-rose-600" role="alert">{{ error }}</p>
          <p v-else-if="attemptsLeft !== undefined && attemptsLeft < 5" class="text-sm text-amber-700">
            Le {{ attemptsLeft === 1 ? 'queda 1 intento' : `quedan ${attemptsLeft} intentos` }}; después el enlace se bloquea.
          </p>

          <Button type="submit" class="w-full" :disabled="!birthDate || submitting">
            <ShieldCheck class="mr-1.5 h-4 w-4" />
            {{ submitting ? 'Verificando…' : 'Continuar' }}
          </Button>
        </form>
      </div>

      <p class="mt-4 text-center text-xs text-muted-foreground">
        ¿Problemas para entrar? Solicite un enlace nuevo desde el
        <a href="/resultados" class="font-medium text-teal-600 hover:underline">portal de resultados</a>
        o en recepción con una identificación oficial.
      </p>

      <PortalPrivacyNotice class="mt-6" />
    </div>
  </div>
</template>
