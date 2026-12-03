<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <!-- Card: superficie blanca, borde 1px, sombra mínima (DESIGN-SYSTEM §4) -->
  <div :class="cn('rounded-lg border border-border bg-card text-card-foreground shadow-[0_1px_2px_rgba(15,23,42,0.04)]', props.class)">
    <slot />
  </div>
</template>
