<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <!-- Tabla densa (DESIGN-SYSTEM §7): separador 1px, sin zebra fuerte. -->
  <div class="w-full overflow-x-auto">
    <table :class="cn('w-full caption-bottom border-collapse text-sm', props.class)">
      <slot />
    </table>
  </div>
</template>
