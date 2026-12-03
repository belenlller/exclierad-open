<template>
  <!-- Marca reutilizable: logotipo del fondo que toca (claro/oscuro) o, si no hay imagen,
       el logotipo tipográfico (ícono Lucide + nombre). Lee todo de la prop `brand`. -->
  <div :class="cn('flex min-w-0 items-center', size === 'lg' ? 'gap-3' : 'gap-2.5')">
    <img
      v-if="logo"
      :src="logo"
      :alt="brand.clinic_name"
      :class="cn('shrink-0 object-contain', LOGO_SIZE[size], compact && 'max-w-9')"
      @load="measureLogo"
    />
    <div
      v-else
      :class="cn(
        'flex shrink-0 items-center justify-center rounded-lg',
        BOX_SIZE[size],
        surface === 'dark' ? 'bg-primary text-primary-foreground' : 'bg-primary/10 text-primary',
      )"
    >
      <ScanLine :class="ICON_SIZE[size]" />
    </div>

    <div v-if="!compact && (showTitle || showSubtitle)" class="min-w-0 leading-tight">
      <p
        v-if="showTitle"
        :class="cn('truncate font-semibold', TITLE_SIZE[size], surface === 'dark' ? 'text-white' : 'text-foreground')"
      >{{ titleText }}</p>
      <p
        v-if="showSubtitle"
        :class="cn('truncate text-xs', surface === 'dark' ? 'text-slate-400' : 'text-muted-foreground')"
      >{{ subtitle }}</p>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { ScanLine } from 'lucide-vue-next';
import { useBrand } from '@/composables/useBrand';
import { cn } from '@/lib/utils';

const props = defineProps({
  // Fondo sobre el que se pinta: decide qué logotipo usar (logo_url / logo_dark_url).
  surface: { type: String, default: 'light' },
  size: { type: String, default: 'md' }, // sm | md | lg
  // Texto principal; por defecto el nombre corto del centro. Con logotipo se oculta (el logo ya lo dice).
  title: { type: String, default: null },
  subtitle: { type: String, default: null },
  withTitle: { type: Boolean, default: true },
  // ¿El subtítulo acompaña también al logotipo? (p. ej. "Portal de pacientes" sí; el nombre del centro no).
  subtitleWithLogo: { type: Boolean, default: true },
  // Solo la marca (barra lateral colapsada).
  compact: { type: Boolean, default: false },
});

const brand = useBrand();
// Colapsada: la marca compacta (cuadrada) si la instalación la tiene; si no, el logotipo reducido.
const logo = computed(() => (props.compact && brand.value.logo_mark_url)
  || (props.surface === 'dark' ? brand.value.logo_dark_url : brand.value.logo_url) || null);
const titleText = computed(() => props.title ?? brand.value.clinic_short ?? brand.value.clinic_name);

// Un logotipo casi cuadrado o vertical (ancho/alto < 1.6) es solo un símbolo: a 36-56 px no dice el
// nombre del centro, así que se acompaña con el título. Un SVG sin medidas propias cuenta como cuadrado.
const SQUARISH_RATIO = 1.6;
const logoIsSquarish = ref(false);
function measureLogo(event) {
  const { naturalWidth: w, naturalHeight: h } = event.target;
  logoIsSquarish.value = !w || !h || w / h < SQUARISH_RATIO;
}
watch(logo, () => { logoIsSquarish.value = false; });

const showTitle = computed(() => props.withTitle && (!logo.value || logoIsSquarish.value) && !!titleText.value);
const showSubtitle = computed(() => !!props.subtitle && (!logo.value || props.subtitleWithLogo));

const BOX_SIZE = { sm: 'h-9 w-9', md: 'h-10 w-10', lg: 'h-14 w-14' };
const ICON_SIZE = { sm: 'h-5 w-5', md: 'h-5 w-5', lg: 'h-7 w-7' };
const LOGO_SIZE = { sm: 'h-9 max-w-[160px]', md: 'h-10 max-w-[200px]', lg: 'h-14 max-w-[240px]' };
const TITLE_SIZE = { sm: 'text-sm', md: 'text-sm', lg: 'text-lg' };
</script>
