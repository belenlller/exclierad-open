<template>
  <Head title="Restablecer contraseña" />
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
          <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Restablece tu contraseña</h1>
          <p class="mt-1 text-sm text-slate-500">Elige una contraseña nueva para tu cuenta.</p>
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

          <div class="space-y-1.5">
            <Label for="password">Nueva contraseña</Label>
            <div class="relative">
              <Lock class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'"
                autocomplete="new-password" required placeholder="Mínimo 8 caracteres"
                :invalid="!!form.errors.password" class="px-9" />
              <button type="button" @click="showPassword = !showPassword"
                :aria-label="showPassword ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                class="absolute right-2.5 top-1/2 -translate-y-1/2 rounded p-1 text-slate-400 transition-colors duration-150 hover:text-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">
                <EyeOff v-if="showPassword" class="h-4 w-4" />
                <Eye v-else class="h-4 w-4" />
              </button>
            </div>
            <p v-if="form.errors.password" class="flex items-center gap-1.5 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ form.errors.password }}
            </p>
          </div>

          <div class="space-y-1.5">
            <Label for="password_confirmation">Confirmar contraseña</Label>
            <div class="relative">
              <Lock class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="password_confirmation" v-model="form.password_confirmation"
                :type="showPassword ? 'text' : 'password'" autocomplete="new-password" required
                placeholder="Repite la contraseña" class="pl-9" />
            </div>
          </div>

          <Button type="submit" class="w-full" :disabled="form.processing">
            <Loader2 v-if="form.processing" class="h-4 w-4 animate-spin" />
            <span>{{ form.processing ? 'Guardando…' : 'Restablecer contraseña' }}</span>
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
import { ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
  Mail, Lock, Eye, EyeOff, AlertCircle, ArrowRight, ArrowLeft, Loader2,
} from 'lucide-vue-next';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';
import BrandMark from '@/Components/BrandMark.vue';
import { useBrand } from '@/composables/useBrand';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';

const brand = useBrand();

const props = defineProps({
  token: { type: String, required: true },
  email: { type: String, default: '' },
});

const showPassword = ref(false);

const form = useForm({
  token: props.token,
  email: props.email,
  password: '',
  password_confirmation: '',
});

const submit = () => {
  form.post('/reset-password', {
    onFinish: () => form.reset('password', 'password_confirmation'),
  });
};
</script>
