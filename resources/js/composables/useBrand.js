import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Marca resuelta por el backend (prop compartida `brand`, App\Support\Brand). Fuente única:
 * ningún componente escribe el nombre del producto, del centro ni el logotipo a mano.
 */
export function useBrand() {
  const page = usePage();
  return computed(() => page.props.brand ?? {});
}
