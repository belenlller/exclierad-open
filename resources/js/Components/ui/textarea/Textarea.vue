<script setup>
import { cn } from '@/lib/utils';

// Textarea (DESIGN-SYSTEM §7): mismo lenguaje del Input, pensado para captura cómoda.
// El editor de hallazgos lo usa amplio y alto; el padre define filas/altura vía clase.
const props = defineProps({
  modelValue: { type: String, default: '' },
  class: { type: null, default: '' },
});
const emit = defineEmits(['update:modelValue']);
</script>

<template>
  <textarea
    :value="modelValue"
    @input="emit('update:modelValue', $event.target.value)"
    :class="cn(
      'flex w-full rounded-md border border-input bg-card px-3 py-2 text-sm text-foreground shadow-[0_1px_2px_rgba(15,23,42,0.04)] transition-colors duration-150 ease-out',
      'placeholder:text-[var(--text-subtle)]',
      'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-0',
      'disabled:cursor-not-allowed disabled:opacity-50',
      props.class,
    )"
  />
</template>
