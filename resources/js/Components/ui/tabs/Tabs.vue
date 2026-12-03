<script setup>
import { TabsRoot } from 'reka-ui';
import { cn } from '@/lib/utils';

// Tabs (reka-ui, estilo shadcn). Raíz: gestiona el valor activo vía v-model.
const props = defineProps({
  modelValue: { type: String, default: undefined },
  defaultValue: { type: String, default: undefined },
  class: { type: null, default: '' },
});
const emit = defineEmits(['update:modelValue']);
</script>

<template>
  <TabsRoot
    :model-value="modelValue"
    :default-value="defaultValue"
    @update:model-value="emit('update:modelValue', $event)"
    :class="cn('flex flex-col gap-4', props.class)"
  >
    <slot />
  </TabsRoot>
</template>
