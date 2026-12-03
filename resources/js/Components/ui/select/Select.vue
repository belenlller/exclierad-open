<script setup>
import { onMounted, onUpdated, ref } from 'vue';
import { cn } from '@/lib/utils';
import { ChevronDown } from 'lucide-vue-next';

// Select nativo estilizado (DESIGN-SYSTEM §7). Nativo = 100% operable con teclado
// (flechas, escritura, Enter), sin dependencias extra. Foco con ring teal.
const props = defineProps({
  modelValue: { type: [String, Number, Boolean, null], default: null },
  class: { type: null, default: '' },
  // Prop explícita: como atributo suelto caería en el <div> envolvente y el <select> seguiría activo (BM-19).
  disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue']);

/**
 * Emite el valor CON SU TIPO, no la cadena del DOM.
 *
 * `event.target.value` de un `<select>` nativo es SIEMPRE una cadena, aunque la opción se haya
 * escrito `<option :value="c.id">` con un número. Quien recibía el evento comparaba
 * `find(c => c.id === id)` —estricto— y `"1" === 1` es falso: el selector se veía elegido y la
 * pantalla se comportaba como si nadie hubiera elegido nada.
 *
 * Se encontró en otra instalación de la familia el 03-sep-2026 (BT-045): la clasificación de insumos no se podía
 * guardar y, sin ella, no había fracción COFEPRIS ni libro de medicamentos controlados. El
 * componente es de la familia, así que la corrección va a los siete sistemas.
 *
 * Vue guarda el valor original en `_value` de la opción cuando no es una cadena; de ahí se lee.
 * Si no existe (opción con value literal de texto), se cae a la cadena, que es lo correcto.
 */
const onChange = (event) => {
  const option = event.target.selectedOptions?.[0];
  emit('update:modelValue', option && '_value' in option ? option._value : event.target.value);
};

/**
 * Con el valor nulo se ve la opción que lo representa («Todos», «Sin asignar», «—»), no un selector en blanco.
 *
 * Con valor nulo, `:value="modelValue"` hace `select.value = ''`. A `<option :value="null">` Vue le quita el
 * atributo value (runtime-dom, patchDOMProp), así que el navegador toma su texto como valor: ninguna opción vale ''
 * y no queda ninguna elegida. Vue vuelve a escribir `value` en cada render, aunque no cambie, por eso esto corre
 * en cada onUpdated y no solo al montar. Se encontró en ExclieRAD el 23-nov-2026 (H-002, meta M-002) en los filtros
 * «Médico que interpreta», «Estado» y «Unidad». Las copias de la familia que siguen con `:value="modelValue"` sin
 * este arreglo tienen el mismo defecto; tests/js/select-nulo.test.mjs lo comprueba con SELECT_VUE=<su Select.vue>.
 *
 * Vue sí guarda el null en `_value` de la opción. Después de cada render se elige la primera opción cuyo `_value`
 * es nulo; asignar selectedIndex no dispara change, así que no se emite nada. Si el valor no es nulo, o si ninguna
 * opción representa al nulo, no se toca nada y queda lo que hace el enlace nativo: una opción value="" de un
 * formulario sigue siendo cadena vacía, no nulo. No se cambia a v-model sobre un computed: con el modelo nulo,
 * los selectores cuya primera opción es value="" («Selecciona…») quedarían en blanco.
 */
const selectEl = ref(null);
const showNullOption = () => {
  const el = selectEl.value;
  if (!el || props.modelValue != null) return;
  const index = Array.prototype.findIndex.call(el.options, (o) => '_value' in o && o._value == null);
  if (index !== -1 && el.selectedIndex !== index) el.selectedIndex = index;
};
onMounted(showNullOption);
onUpdated(showNullOption);
</script>

<template>
  <div class="relative">
    <select
      ref="selectEl"
      :value="modelValue"
      :disabled="disabled"
      @change="onChange"
      :class="cn(
        'h-9 w-full appearance-none rounded-md border border-input bg-card pl-3 pr-9 text-sm text-foreground',
        'transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
        'disabled:cursor-not-allowed disabled:opacity-50',
        props.class,
      )"
    >
      <slot />
    </select>
    <ChevronDown class="pointer-events-none absolute right-2.5 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
  </div>
</template>
