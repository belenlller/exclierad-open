<script setup>
import { TabsTrigger } from 'reka-ui';
import { cn } from '@/lib/utils';

// Disparador de pestaña: activo con acento teal (texto + barra inferior), 150ms.
const props = defineProps({
  value: { type: String, required: true },
  class: { type: null, default: '' },
});
</script>

<template>
  <TabsTrigger
    :value="value"
    :class="cn(
      'relative -mb-px inline-flex items-center gap-2 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-muted-foreground transition-colors duration-150 ease-out',
      'hover:text-foreground',
      'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-1 focus-visible:ring-offset-background',
      'data-[state=active]:border-primary data-[state=active]:text-foreground',
      props.class,
    )"
  >
    <slot />
  </TabsTrigger>
</template>
