<script setup>
import { TabsList } from 'reka-ui';
import { cn } from '@/lib/utils';

// Lista de disparadores. Barra inferior 1px como separador (estilo Linear, no Material).
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <TabsList :class="cn('inline-flex items-center gap-1 border-b border-border', props.class)">
    <slot />
  </TabsList>
</template>
