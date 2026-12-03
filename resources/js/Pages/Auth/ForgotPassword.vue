<template>
  <Head title="Recuperar contraseña" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <AuthBrandPanel />

    <!-- Formulario (derecha) -->
    <div class="flex items-center justify-center bg-[#f8fafc] px-4 py-12">
      <div class="w-full max-w-sm cr-rise">
        <!-- Marca compacta (visible en móvil) + encabezado -->
        <div class="mb-7">
          <div class="mb-5 lg:hidden">
            <BrandMark size="sm" :title="brand.clinic_name" />
          </div>
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Recupera tu contraseña</h1>
          <p class="mt-1 text-sm text-slate-500">
            Escribe el correo de tu cuenta y te enviaremos un link para restablecerla.
          </p>
        </div>

        <!-- Confirmación neutra (no revela si el correo existe) -->
        <div v-if="status"
          class="mb-4 flex items-start gap-2.5 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm text-emerald-700">
          <MailCheck class="mt-0.5 h-4 w-4 shrink-0" />
          <span>{{ status }}</span>
        </div>

        <form class="space-y-4" @submit.prevent="submit">
          <div class="space-y-1.5">
            <Label for="email">Correo electrónico</Label>
            <div class="relative">
              <Mail class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="email" v-model="form.email" type="email" autocomplete="email" required
                placeholder="usuario@ejemplo.com" :invalid="!!form.errors.email" class="pl-9" />
            </div>
            <p v-if="form.errors.email" class="flex items-center gap-1.5 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ form.errors.email }}
            </p>
          </div>

          <Button type="submit" class="w-full" :disabled="form.processing">
            <Loader2 v-if="form.processing" class="h-4 w-4 animate-spin" />
            <span>{{ form.processing ? 'Enviando…' : 'Enviar link de recuperación' }}</span>
            <ArrowRight v-if="!form.processing" class="h-4 w-4" />
          </Button>
        </form>

        <div class="mt-5 text-center">
          <Link href="/login"
            class="inline-flex items-center gap-1.5 text-sm font-medium text-slate-600 transition-colors duration-150 hover:text-teal-700 focus-visible:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-ring">
            <ArrowLeft class="h-4 w-4" /> Volver a iniciar sesión
          </Link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import {
  Mail, MailCheck, AlertCircle, ArrowRight, ArrowLeft, Loader2,
} from 'lucide-vue-next';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';
import BrandMark from '@/Components/BrandMark.vue';
import { useBrand } from '@/composables/useBrand';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';

const brand = useBrand();

const page = usePage();
const status = computed(() => page.props.flash?.status);

const form = useForm({ email: '' });

const submit = () => {
  form.post('/forgot-password');
};
</script>
