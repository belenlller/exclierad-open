<script setup>
import { Label } from 'reka-ui';
import { cn } from '@/lib/utils';

// Label shadcn-vue (DESIGN-SYSTEM §7): text-sm slate-600 (text-muted-foreground).
const props = defineProps({
  for: { type: String, default: undefined },
  class: { type: null, default: '' },
});
</script>

<template>
  <Label
    :for="props.for"
    :class="cn('text-sm font-medium text-muted-foreground', props.class)"
  >
    <slot />
  </Label>
</template>
