<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { UserPlus } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

const props = defineProps({ suggestedEmail: String });

const form = ref({ email: props.suggestedEmail || '', name: '', password: '', password_confirmation: '' });
const setPassword = ref(false);
const busy = ref(false);

function submit() {
  busy.value = true;
  router.post('/portal/crear-cuenta', form.value, { onFinish: () => { busy.value = false; } });
}
</script>

<template>
  <Head title="Crear mi cuenta"><meta name="robots" content="noindex, nofollow" /></Head>

  <div class="font-sans flex min-h-screen items-center justify-center bg-background px-4 text-foreground">
    <div class="w-full max-w-md">
      <div class="mb-6">
        <BrandMark :title="brand.clinic_name" subtitle="Cree su cuenta de paciente" />
      </div>

      <div class="rounded-xl border border-border bg-card p-6 shadow-sm">
        <div class="mb-4 flex items-center gap-2"><UserPlus class="h-5 w-5 text-teal-600" /><h1 class="text-base font-semibold">Guarde su historial</h1></div>
        <p class="mb-5 text-sm text-muted-foreground">Con una cuenta verá <strong>todos sus estudios</strong> cuando quiera y sabrá quién accedió a ellos. Entrará con un código a su correo (sin contraseñas).</p>

        <form class="space-y-4" @submit.prevent="submit">
          <div class="space-y-1.5"><Label>Su nombre</Label><Input v-model="form.name" placeholder="Como quiere que le llamemos" /></div>
          <div class="space-y-1.5"><Label>Correo electrónico</Label><Input v-model="form.email" type="email" required /></div>

          <label class="flex items-center gap-2 text-sm text-muted-foreground">
            <input type="checkbox" v-model="setPassword" class="h-4 w-4 rounded border-border" />
            También quiero una contraseña (opcional)
          </label>
          <template v-if="setPassword">
            <div class="space-y-1.5"><Label>Contraseña (mín. 8)</Label><Input v-model="form.password" type="password" /></div>
            <div class="space-y-1.5"><Label>Confirmar contraseña</Label><Input v-model="form.password_confirmation" type="password" /></div>
          </template>

          <Button type="submit" class="w-full" :disabled="!form.email || busy"><UserPlus class="mr-1.5 h-4 w-4" />{{ busy ? 'Creando…' : 'Crear mi cuenta' }}</Button>
        </form>
      </div>

      <PortalPrivacyNotice class="mt-6" />
    </div>
  </div>
</template>
