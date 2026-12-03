<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <!-- Celda densa: py-2 px-3 (DESIGN-SYSTEM §4). -->
  <td :class="cn('px-3 py-2 align-middle text-foreground', props.class)">
    <slot />
  </td>
</template>
