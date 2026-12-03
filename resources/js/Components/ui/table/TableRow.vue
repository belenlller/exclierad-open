<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <!-- Hover de fila --surface-2 (DESIGN-SYSTEM §7). -->
  <tr :class="cn('border-b border-border transition-colors duration-150 ease-out hover:bg-muted/60 data-[state=selected]:bg-muted', props.class)">
    <slot />
  </tr>
</template>
