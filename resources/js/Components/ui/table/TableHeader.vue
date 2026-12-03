<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <thead :class="cn('border-b border-border', props.class)">
    <slot />
  </thead>
</template>
