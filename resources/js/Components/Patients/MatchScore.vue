<script setup>
import { computed } from 'vue';
import { Badge } from '@/Components/ui/badge';

// Puntaje de coincidencia de un posible duplicado. El nivel lo decide el servidor
// (DuplicateFinder::level); aquí solo se presenta, siempre con texto (no solo color).
const props = defineProps({
  score: { type: Number, default: 0 },
  level: { type: String, default: 'bajo' },
});

const tone = computed(() => ({ alto: 'amber', medio: 'sky' }[props.level] ?? 'neutral'));
const label = computed(() => ({ alto: 'Coincidencia alta', medio: 'Coincidencia media' }[props.level] ?? 'Coincidencia baja'));
</script>

<template>
  <Badge :tone="tone" class="shrink-0 gap-1">
    {{ label }} <span class="font-mono tabular-nums">· {{ score }}</span>
  </Badge>
</template>
