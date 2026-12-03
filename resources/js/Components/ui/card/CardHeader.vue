<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <div :class="cn('flex items-center justify-between gap-3 px-5 pt-5', props.class)">
    <slot />
  </div>
</template>
