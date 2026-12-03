<template>
  <Head title="Iniciar sesión" />
  <div class="font-sans min-h-screen lg:grid lg:grid-cols-[1.1fr_1fr]">
    <!-- Panel de marca (izquierda, solo desktop) — extraído a componente reutilizable -->
    <AuthBrandPanel />

    <!-- Formulario (derecha) -->
    <div class="flex items-center justify-center bg-background px-4 py-12">
      <div class="w-full max-w-sm cr-rise">
        <!-- Marca compacta (visible en móvil) -->
        <div class="mb-5 lg:hidden">
          <BrandMark size="sm" :title="brand.clinic_name" />
        </div>

        <!-- Demo público (DEMO_PUBLICO): el botón «Entrar al demo» va primero y es lo más visible de la pantalla; un
             clic entra con el perfil recomendado (DEMO_PUBLICO_PERFIL). Los demás perfiles, debajo. El servidor
             resuelve la cuenta (DemoAccess): aquí no viajan correos ni contraseñas. -->
        <template v-if="publicDemo">
          <section aria-labelledby="demo-titulo" class="mb-5">
            <p class="text-xs font-semibold uppercase tracking-wide text-primary">Demostración pública</p>
            <h1 id="demo-titulo" class="mt-1 text-2xl font-semibold tracking-tight text-foreground">Prueba {{ brand.product }} sin registrarte</h1>
            <p class="mt-1 text-sm text-muted-foreground">Un clic y entras con datos ficticios. No necesitas cuenta.</p>
            <p v-if="demoForm.errors.profile" class="mt-3 flex items-center gap-1.5 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ demoForm.errors.profile }}
            </p>
            <Button type="button" class="mt-4 h-12 w-full text-base" data-demo-entrar
              :disabled="form.processing || demoForm.processing" @click="demoLogin(recommended.key)">
              <Loader2 v-if="demoForm.processing && pending === recommended.key" class="h-5 w-5 animate-spin" />
              <PlayCircle v-else class="h-5 w-5" />
              <span>Entrar al demo</span>
            </Button>
            <p class="mt-2 text-center text-xs text-muted-foreground">
              Entras como <span class="font-medium text-foreground">{{ recommended.label }}</span>: {{ recommended.description }}
            </p>
          </section>

          <div class="mb-3 flex items-center gap-3">
            <span class="h-px flex-1 bg-border"></span>
            <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">O entra con otro perfil</span>
            <span class="h-px flex-1 bg-border"></span>
          </div>
          <div class="grid gap-2">
            <button v-for="p in otherProfiles" :key="p.key" type="button"
              :disabled="form.processing || demoForm.processing" @click="demoLogin(p.key)"
              class="group flex w-full items-start gap-3 rounded-md border border-border bg-card px-3 py-2 text-left transition-colors duration-150 ease-out hover:border-primary/40 hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50">
              <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                <Loader2 v-if="demoForm.processing && pending === p.key" class="h-4 w-4 animate-spin" />
                <component :is="iconFor(p.key)" v-else class="h-4 w-4" />
              </span>
              <span class="min-w-0">
                <span class="block text-sm font-medium text-foreground">{{ p.label }}</span>
                <span class="block text-xs text-muted-foreground">{{ p.description }}</span>
              </span>
            </button>
          </div>

          <PublicDemoNotice detailed class="mt-5" />

          <div class="my-6 flex items-center gap-3">
            <span class="h-px flex-1 bg-border"></span>
            <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">¿Tienes cuenta?</span>
            <span class="h-px flex-1 bg-border"></span>
          </div>
        </template>

        <!-- Encabezado del acceso con cuenta -->
        <div :class="publicDemo ? 'mb-4' : 'mb-7'">
          <component :is="publicDemo ? 'h2' : 'h1'" :class="publicDemo ? 'text-base font-semibold text-foreground' : 'text-2xl font-semibold tracking-tight text-foreground'">Inicia sesión</component>
          <p class="mt-1 text-sm text-muted-foreground">Ingresa con tu cuenta del sistema.</p>
        </div>

        <!-- Confirmación tras restablecer la contraseña / aviso de sesión cerrada -->
        <div v-if="status"
          class="mb-4 flex items-start gap-2.5 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2.5 text-sm text-emerald-700">
          <CheckCircle2 class="mt-0.5 h-4 w-4 shrink-0" />
          <span>{{ status }}</span>
        </div>

        <form class="space-y-4" @submit.prevent="submit">
          <div class="space-y-1.5">
            <Label for="login">Usuario o correo electrónico</Label>
            <div class="relative">
              <User class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="login" v-model="form.login" type="text" autocomplete="username" autocapitalize="none"
                spellcheck="false" required :invalid="!!form.errors.login" class="pl-9" />
            </div>
            <p v-if="form.errors.login" class="flex items-center gap-1.5 text-xs text-rose-600">
              <AlertCircle class="h-3.5 w-3.5" /> {{ form.errors.login }}
            </p>
          </div>

          <div class="space-y-1.5">
            <div class="flex items-center justify-between">
              <Label for="password">Contraseña</Label>
              <Link href="/forgot-password"
                class="text-xs font-medium text-primary transition-colors duration-150 hover:underline focus-visible:outline-none focus-visible:rounded focus-visible:ring-2 focus-visible:ring-ring">
                ¿Olvidaste tu contraseña?
              </Link>
            </div>
            <div class="relative">
              <Lock class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
              <Input id="password" v-model="form.password" :type="showPassword ? 'text' : 'password'"
                autocomplete="current-password" required placeholder="••••••••"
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

          <label class="flex cursor-pointer items-center gap-2 text-sm text-slate-600 select-none">
            <input v-model="form.remember" type="checkbox"
              class="h-4 w-4 rounded border-slate-300 accent-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" />
            Recordarme
          </label>

          <Button type="submit" class="w-full" :disabled="form.processing || demoForm.processing">
            <Loader2 v-if="form.processing" class="h-4 w-4 animate-spin" />
            <span>{{ form.processing ? 'Iniciando…' : 'Iniciar sesión' }}</span>
            <ArrowRight v-if="!form.processing" class="h-4 w-4" />
          </Button>
        </form>

        <!-- Accesos rápidos de DEMOSTRACIÓN: los perfiles llegan del servidor (DemoAccess) sin
             correos ni contraseñas; el servidor resuelve la cuenta en POST /demo-login. -->
        <template v-if="demoProfiles.length && !publicDemo">
          <div class="my-5 flex items-center gap-3">
            <span class="h-px flex-1 bg-border"></span>
            <span class="text-xs font-medium uppercase tracking-wide text-muted-foreground">Recorre el demo por puesto</span>
            <span class="h-px flex-1 bg-border"></span>
          </div>

          <p v-if="demoForm.errors.profile" class="mb-2 flex items-center gap-1.5 text-xs text-rose-600">
            <AlertCircle class="h-3.5 w-3.5" /> {{ demoForm.errors.profile }}
          </p>

          <div class="grid gap-2">
            <button v-for="p in demoProfiles" :key="p.key" type="button"
              :disabled="form.processing || demoForm.processing" @click="demoLogin(p.key)"
              class="group flex w-full items-start gap-3 rounded-md border border-border bg-card px-3 py-2.5 text-left transition-colors duration-150 ease-out hover:border-primary/40 hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring disabled:pointer-events-none disabled:opacity-50">
              <span class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-primary/10 text-primary">
                <Loader2 v-if="demoForm.processing && pending === p.key" class="h-4 w-4 animate-spin" />
                <component :is="iconFor(p.key)" v-else class="h-4 w-4" />
              </span>
              <span class="min-w-0">
                <span class="block text-sm font-medium text-foreground">{{ p.label }}</span>
                <span class="block text-xs text-muted-foreground">{{ p.description }}</span>
              </span>
            </button>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import {
  Lock, Eye, EyeOff, AlertCircle, ArrowRight, Loader2, CheckCircle2,
  Building2, ReceiptText, ConciergeBell, ScanLine, Stethoscope, GraduationCap, BookOpen, User,
} from 'lucide-vue-next';
// Demo público: botón «Entrar al demo» y aviso detallado.
import { PlayCircle } from 'lucide-vue-next';
import PublicDemoNotice from '@/Components/PublicDemoNotice.vue';
import AuthBrandPanel from '@/Components/AuthBrandPanel.vue';
import BrandMark from '@/Components/BrandMark.vue';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { useBrand } from '@/composables/useBrand';

const props = defineProps({
  // [{ key, label, description }] — resueltos en el servidor; vacío con la base en vivo.
  demoProfiles: { type: Array, default: () => [] },
  // Demo público: clave del perfil del botón «Entrar al demo» (null fuera del demo público).
  demoRecommended: { type: String, default: null },
});

const brand = useBrand();
const showPassword = ref(false);

const page = usePage();
const status = computed(() => page.props.flash?.status);

// Demo público: el botón protagonista solo existe con DEMO_PUBLICO y con algún perfil disponible.
const publicDemo = computed(() => !!page.props.demoPublico && props.demoProfiles.length > 0);
const recommended = computed(() => props.demoProfiles.find((p) => p.key === props.demoRecommended) ?? props.demoProfiles[0]);
const otherProfiles = computed(() => props.demoProfiles.filter((p) => p.key !== recommended.value?.key));

const form = useForm({
  login: '',
  password: '',
  remember: false,
});

const submit = () => {
  form.post('/login', {
    onFinish: () => form.reset('password'),
  });
};

// --- Acceso rápido de demostración ---
const demoForm = useForm({ profile: '' });
const pending = ref(null);

const PROFILE_ICONS = {
  direccion: Building2,
  administracion: ReceiptText,
  recepcion: ConciergeBell,
  tecnico: ScanLine,
  medico: Stethoscope,
  maestra: GraduationCap,
  residente: BookOpen,
};
const iconFor = (key) => PROFILE_ICONS[key] ?? User;

const demoLogin = (key) => {
  pending.value = key;
  demoForm.profile = key;
  demoForm.post('/demo-login', { onFinish: () => { pending.value = null; } });
};
</script>
