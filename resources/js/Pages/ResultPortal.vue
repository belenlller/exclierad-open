<template>
  <Head title="Portal de resultados">
    <meta name="robots" content="noindex, nofollow" />
  </Head>
  <!-- Standalone: portal público de pacientes, tarjeta centrada sobre slate-900.
       C-1 cerrado: sin login por ID + fecha de nacimiento. Acceso solo por enlace
       tokenizado (QR/correo/WhatsApp) o magic-link solicitado al correo registrado. -->
  <div class="app-shell font-sans min-h-screen flex items-center justify-center bg-slate-900 px-4 py-12">
    <div class="w-full max-w-md cr-rise">
      <!-- Marca -->
      <div class="mb-8 flex flex-col items-center text-center">
        <div class="mb-4">
          <BrandMark surface="dark" size="lg" :with-title="false" />
        </div>
        <h1 class="text-xl font-semibold tracking-tight text-white">Portal de resultados</h1>
        <p class="mt-1 text-sm text-slate-300">{{ brand.clinic_name }}</p>
      </div>

      <Card class="border-slate-700 bg-slate-800/60">
        <CardContent class="p-6">
          <!-- Errores (enlace expirado, sesión vencida) -->
          <div
            v-if="error || $page.props.errors.error"
            class="mb-5 flex items-start gap-2 rounded-md border border-rose-500/30 bg-rose-500/10 px-3 py-2.5 text-sm text-rose-300"
            role="alert"
          >
            <AlertCircle class="mt-0.5 h-4 w-4 shrink-0" />
            <span>{{ error || $page.props.errors.error }}</span>
          </div>

          <!-- Éxito -->
          <div
            v-if="success"
            class="mb-5 flex items-start gap-2 rounded-md border border-emerald-500/30 bg-emerald-500/10 px-3 py-2.5 text-sm text-emerald-300"
            role="status"
          >
            <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
            <span>{{ success }}</span>
          </div>

          <!-- Confirmación neutra de solicitud de enlace (no revela si el correo existe) -->
          <div
            v-if="status"
            class="mb-5 flex items-start gap-2 rounded-md border border-teal-500/30 bg-teal-500/10 px-3 py-2.5 text-sm text-teal-300"
            role="status"
          >
            <MailCheck class="mt-0.5 h-4 w-4 shrink-0" />
            <span>{{ status }}</span>
          </div>

          <!-- Camino A: ya tiene un enlace o QR -->
          <div class="flex items-start gap-3">
            <div class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-teal-600/15 ring-1 ring-teal-500/30">
              <QrCode class="h-4 w-4 text-teal-400" />
            </div>
            <div>
              <h2 class="text-sm font-medium text-white">Tengo un enlace o código QR</h2>
              <p class="mt-1 text-sm leading-relaxed text-slate-400">
                Abra el enlace personal que recibió por correo o WhatsApp, o escanee el
                código QR impreso en su reporte o en la ficha de recepción. Le pediremos su
                fecha de nacimiento y verá su resultado, sin contraseñas.
              </p>
            </div>
          </div>

          <div class="my-5 flex items-center gap-3">
            <div class="h-px flex-1 bg-slate-700"></div>
            <span class="text-xs font-medium uppercase tracking-wide text-slate-500">o</span>
            <div class="h-px flex-1 bg-slate-700"></div>
          </div>

          <!-- Camino B: solicitar un nuevo enlace por correo -->
          <div class="flex items-start gap-3">
            <div class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-teal-600/15 ring-1 ring-teal-500/30">
              <Mail class="h-4 w-4 text-teal-400" />
            </div>
            <div class="w-full">
              <h2 class="text-sm font-medium text-white">Solicitar un nuevo enlace</h2>
              <p class="mt-1 text-sm leading-relaxed text-slate-400">
                Escriba el correo que registró en la clínica y le enviaremos un enlace
                de acceso nuevo, válido por 7 días.
              </p>

              <form class="mt-4 space-y-4" @submit.prevent="requestLink">
                <div class="space-y-1.5">
                  <Label for="email" class="text-slate-300">Correo electrónico</Label>
                  <Input
                    id="email"
                    v-model="form.email"
                    type="email"
                    required
                    autocomplete="email"
                    placeholder="nombre@correo.com"
                    class="border-slate-600 bg-slate-900/60 text-white placeholder:text-slate-500"
                  />
                  <p v-if="$page.props.errors.email" class="text-sm text-rose-400">
                    {{ $page.props.errors.email }}
                  </p>
                </div>

                <Button type="submit" class="w-full" :disabled="sending">
                  <Send class="h-4 w-4" />
                  {{ sending ? 'Enviando…' : 'Enviarme mi enlace de acceso' }}
                </Button>
              </form>
            </div>
          </div>

          <!-- Enlace o QR que el portal no reconoce: cómo pedir uno nuevo. -->
          <div class="my-5 h-px bg-slate-700"></div>
          <section
            id="enlace-no-valido"
            class="rounded-md border p-4"
            :class="unrecognizedLink ? 'border-amber-500/40 bg-amber-500/10' : 'border-slate-700 bg-slate-900/40'"
            aria-labelledby="enlace-no-valido-titulo"
          >
            <div class="flex items-start gap-3">
              <History class="mt-0.5 h-4 w-4 shrink-0" :class="unrecognizedLink ? 'text-amber-300' : 'text-teal-400'" />
              <div class="space-y-2 text-sm leading-relaxed text-slate-300">
                <h2 id="enlace-no-valido-titulo" class="font-medium text-white">¿Su enlace o código QR no funciona?</h2>
                <p v-if="unrecognizedLink" class="text-amber-200">
                  El enlace que abrió ya no es válido.
                </p>
                <p class="font-medium text-white">Para pedir uno nuevo:</p>
                <ul class="list-disc space-y-1 pl-5">
                  <li>
                    <strong class="text-white">Por correo:</strong> escriba arriba el correo que registró en la
                    clínica y le enviaremos un enlace nuevo.
                  </li>
                  <li>
                    <strong class="text-white">En recepción:</strong> presente una identificación oficial (INE) y le
                    entregaremos una ficha con un código QR nuevo. Útil si no registró correo.
                  </li>
                </ul>
                <p class="text-xs text-slate-400">
                  Al abrir cualquier enlace o código QR le pediremos su fecha de nacimiento para confirmar que es usted.
                </p>
              </div>
            </div>
          </section>

          <!-- Nota de cumplimiento -->
          <div class="my-5 h-px bg-slate-700"></div>
          <div class="mb-2 flex items-center justify-center gap-1.5 text-slate-400">
            <ShieldCheck class="h-3.5 w-3.5 text-teal-400" />
            <span class="text-xs font-medium">Acceso cifrado seguro SSL</span>
          </div>
          <p class="text-center text-xs leading-relaxed text-slate-500">
            Cada consulta queda registrada con fecha, hora y dirección IP.
          </p>
        </CardContent>
      </Card>

      <!-- Aviso de privacidad simplificado (LFPDPPP art. 16) con enlace al integral -->
      <PortalPrivacyNotice surface="dark" class="mt-6" />
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import {
  QrCode, Mail, MailCheck, Send, ShieldCheck,
  AlertCircle, CheckCircle2, History,
} from 'lucide-vue-next';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import BrandMark from '@/Components/BrandMark.vue';
import PortalPrivacyNotice from '@/Components/PortalPrivacyNotice.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();

defineProps({
  error: String,
  success: String,
  status: String, // respuesta neutra de la solicitud de enlace
  unrecognizedLink: Boolean, // llegó con un enlace que el portal no reconoce (?c=, ?token=…)
});

const form = ref({ email: '' });
const sending = ref(false);

function requestLink() {
  sending.value = true;
  router.post('/resultados/solicitar-enlace', form.value, {
    onSuccess: () => { form.value.email = ''; },
    onFinish: () => { sending.value = false; },
  });
}
</script>
