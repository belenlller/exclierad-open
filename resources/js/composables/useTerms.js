// Terminología por instancia (config/terminologia.php → prop compartida `terms`). El texto por
// omisión (radiología) va en la pantalla; el perfil de la instancia solo sustituye claves.
import { usePage } from '@inertiajs/vue3';

export function useTerms() {
  const page = usePage();
  return (key, fallback) => {
    const terms = page.props.terms;
    // Solo propiedades propias: un perfil vacío llega como [] (BM-04 enseñó por qué).
    return terms && typeof terms === 'object' && !Array.isArray(terms) && Object.hasOwn(terms, key) ? terms[key] : fallback;
  };
}
