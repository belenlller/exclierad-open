<script setup>
import { cn } from '@/lib/utils';

// Input shadcn-vue (DESIGN-SYSTEM §7): borde --border, fondo blanco, foco ring teal 2px.
const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  invalid: { type: Boolean, default: false },
  class: { type: null, default: '' },
});
defineEmits(['update:modelValue']);
</script>

<template>
  <input
    :value="modelValue"
    @input="$emit('update:modelValue', $event.target.value)"
    :class="cn(
      'h-9 w-full rounded-md border border-input bg-card px-3 text-sm text-foreground placeholder:text-muted-foreground',
      'transition-colors duration-150 ease-out focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
      'disabled:cursor-not-allowed disabled:opacity-50',
      props.invalid && 'border-rose-500 focus-visible:ring-rose-500',
      props.class,
    )"
  />
</template>
