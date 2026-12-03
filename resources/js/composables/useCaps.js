import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Capacidades efectivas del usuario por vista (ver/crear/editar/eliminar), expuestas por el
 * backend en auth.caps (ViewAccess::capabilities). Gatea botones de Nuevo/Editar/Eliminar.
 * Uso (script setup): const { can } = useCaps(); can('menu.catalogos','crear')
 */
export function useCaps() {
  const page = usePage();
  const caps = computed(() => page.props.auth?.caps ?? {});
  const can = (key, cap = 'ver') => !!(caps.value?.[key]?.[cap]);
  return { caps, can };
}
