<script setup>
import { cn } from '@/lib/utils';
const props = defineProps({ class: { type: null, default: '' } });
</script>

<template>
  <!-- Header: text-xs mayúsculas suaves slate-500 (DESIGN-SYSTEM §7). -->
  <th :class="cn('h-10 px-3 text-left align-middle text-xs font-medium uppercase tracking-wide text-[var(--text-subtle)]', props.class)">
    <slot />
  </th>
</template>
