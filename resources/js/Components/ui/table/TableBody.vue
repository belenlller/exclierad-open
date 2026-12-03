<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <tbody :class="cn('', props.class)">
    <slot />
  </tbody>
</template>
