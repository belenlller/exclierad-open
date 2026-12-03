<template>
  <!-- Aviso de privacidad simplificado al pie de las pantallas del portal de pacientes (LFPDPPP art. 16):
       el texto lo arma el servidor (App\Support\PrivacyNotice vía la prop `brand`); aquí solo los enlaces
       al aviso simplificado y al integral del sitio público. -->
  <footer
    v-if="brand.privacy_summary"
    :class="cn('text-xs leading-relaxed', surface === 'dark' ? 'text-slate-400' : 'text-muted-foreground')"
    aria-label="Aviso de privacidad"
  >
    <p class="flex items-start gap-1.5">
      <ShieldCheck :class="cn('mt-0.5 h-3.5 w-3.5 shrink-0', surface === 'dark' ? 'text-teal-400' : 'text-teal-600')" />
      <span>
        {{ brand.privacy_summary }}
        <template v-if="brand.privacy_url">
          <a :href="brand.privacy_short_url || brand.privacy_url" target="_blank" rel="noopener" :class="linkClass">Aviso simplificado</a>
          ·
          <a :href="brand.privacy_url" target="_blank" rel="noopener" :class="linkClass">Aviso de privacidad integral</a>
        </template>
      </span>
    </p>
  </footer>
</template>

<script setup>
import { computed } from 'vue';
import { ShieldCheck } from 'lucide-vue-next';
import { useBrand } from '@/composables/useBrand';
import { cn } from '@/lib/utils';

const props = defineProps({
  // Fondo sobre el que se pinta: la portada del portal es oscura (slate-900); el resto, claro.
  surface: { type: String, default: 'light' },
});

const brand = useBrand();
const linkClass = computed(() => cn('font-medium underline-offset-2 hover:underline', props.surface === 'dark' ? 'text-teal-300' : 'text-teal-700'));
</script>
