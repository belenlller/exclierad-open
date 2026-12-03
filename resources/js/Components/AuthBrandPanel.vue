<template>
  <!-- Panel de marca (izquierda, solo desktop) — la única zona oscura (DESIGN-SYSTEM §3).
       Reutilizado por el login y las vistas de recuperación de contraseña. Todo sale de la
       prop `brand` (config/brand.php): nombre del centro, producto, logotipo para fondo oscuro. -->
  <div class="relative hidden lg:flex flex-col justify-between overflow-hidden bg-nav p-12 text-white">
    <div class="relative">
      <BrandMark surface="dark" :size="brand.logo_dark_url ? 'lg' : 'md'" :title="brand.clinic_name" :subtitle="subtitle" :subtitle-with-logo="false" />
    </div>

    <!-- Texto de bienvenida por instalación (BRAND_LOGIN_*): un centro de hemodiálisis no habla de imagen. -->
    <div class="relative max-w-md">
      <h2 class="text-3xl font-semibold leading-[1.15] tracking-tight">{{ brand.login_headline }}</h2>
      <p v-if="brand.login_intro" class="mt-4 text-[15px] leading-relaxed text-slate-400">{{ brand.login_intro }}</p>
      <ul v-if="brand.login_features?.length" class="mt-8 space-y-3 text-sm text-slate-300">
        <li v-for="feature in brand.login_features" :key="feature" class="flex items-center gap-2.5">
          <Check class="h-4 w-4 text-primary" /> {{ feature }}
        </li>
      </ul>
    </div>

    <p class="relative text-xs text-slate-500">
      © {{ year }} {{ brand.clinic_name }}<template v-if="poweredBy"> · {{ poweredBy }}</template>
    </p>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { Check } from 'lucide-vue-next';
import BrandMark from '@/Components/BrandMark.vue';
import { useBrand } from '@/composables/useBrand';

const brand = useBrand();
const year = new Date().getFullYear();
// Sin logotipo: «<centro> / <producto>»; si se llaman igual, el lema en lugar de repetir el nombre.
const subtitle = computed(() => (brand.value.product && brand.value.product !== brand.value.clinic_name
  ? brand.value.product
  : brand.value.tagline || null));
// "<producto> · <lema>" solo si hay proveedor: con BRAND_VENDOR vacío no se firma el software.
const poweredBy = computed(() => (brand.value.vendor ? `${brand.value.product} · ${brand.value.tagline}` : ''));
</script>
