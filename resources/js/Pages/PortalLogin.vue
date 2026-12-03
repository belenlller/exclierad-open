<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import { Mail, KeyRound, ArrowRight } from 'lucide-vue-next';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

const props = defineProps({ status: String, error: String, otpEmail: String });

const email = ref(props.otpEmail || '');
const code = ref('');
const password = ref('');
const usePassword = ref(false);
const codeSent = ref(props.status === 'code_sent');
const busy = ref(false);

function sendCode() {
  if (!email.value) return;
  busy.value = true;
  router.post('/portal/login/code', { email: email.value }, {
    onSuccess: () => { codeSent.value = true; },
    onFinish: () => { busy.value = false; },
  });
}
// En la captura del código: otro código al mismo correo, sin recargar ni reescribirlo (29-nov-2026).
function resendCode() {
  code.value = '';
  sendCode();
}
function verify() {
  busy.value = true;
  router.post('/portal/login/verify', { email: email.value, code: code.value }, { onFinish: () => { busy.value = false; } });
}
function loginPassword() {
  busy.value = true;
  router.post('/portal/login/password', { email: email.value, password: password.value }, { onFinish: () => { busy.value = false; } });
}
</script>

<template>
  <Head title="Entrar · Portal de pacientes"><meta name="robots" content="noindex, nofollow" /></Head>

  <div class="font-sans flex min-h-screen items-center justify-center bg-background px-4 text-foreground">
    <div class="w-full max-w-md">
      <div class="mb-6">
        <BrandMark :title="brand.clinic_name" subtitle="Portal de pacientes · Mi cuenta" />
      </div>

      <div class="rounded-xl border border-border bg-card p-6 shadow-sm">
        <h1 class="mb-1 text-base font-semibold">Entre a su cuenta</h1>
        <p class="mb-5 text-sm text-muted-foreground">Le enviamos un código a su correo. Sin contraseñas que recordar.</p>

        <div class="space-y-4">
          <div class="space-y-1.5">
            <Label>Correo electrónico</Label>
            <Input v-model="email" type="email" placeholder="nombre@correo.com" :disabled="codeSent && !usePassword" />
          </div>

          <template v-if="!usePassword">
            <div v-if="codeSent" class="space-y-1.5">
              <Label>Código de 6 dígitos</Label>
              <Input v-model="code" inputmode="numeric" maxlength="6" placeholder="••••••" class="tracking-widest" />
            </div>
            <p v-if="status === 'code_sent'" class="text-xs text-emerald-600">Si el correo está registrado, le llegó un código (válido 10 min).</p>
            <Button v-if="!codeSent" class="w-full" :disabled="!email || busy" @click="sendCode"><Mail class="mr-1.5 h-4 w-4" />{{ busy ? 'Enviando…' : 'Enviarme un código' }}</Button>
            <Button v-else class="w-full" :disabled="code.length < 6 || busy" @click="verify"><ArrowRight class="mr-1.5 h-4 w-4" />{{ busy ? 'Verificando…' : 'Entrar' }}</Button>
            <button v-if="codeSent" type="button" class="w-full text-center text-xs text-teal-600 hover:underline disabled:opacity-50" :disabled="busy" @click="resendCode">Pedir otro código</button>
          </template>

          <template v-else>
            <div class="space-y-1.5"><Label>Contraseña</Label><Input v-model="password" type="password" /></div>
            <Button class="w-full" :disabled="!email || !password || busy" @click="loginPassword"><KeyRound class="mr-1.5 h-4 w-4" />Entrar con contraseña</Button>
          </template>

          <p v-if="error" class="text-sm text-rose-600">{{ error }}</p>

          <button type="button" class="w-full text-center text-xs text-teal-600 hover:underline" @click="usePassword = !usePassword">
            {{ usePassword ? 'Prefiero un código por correo' : '¿Tiene contraseña? Entre con ella' }}
          </button>
        </div>
      </div>

      <p class="mt-4 text-center text-xs text-muted-foreground">
        ¿Recibió un enlace de resultados? Ábralo desde el <a href="/resultados" class="font-medium text-teal-600 hover:underline">portal de resultados</a>.
      </p>

      <PortalPrivacyNotice class="mt-6" />
    </div>
  </div>
</template>
