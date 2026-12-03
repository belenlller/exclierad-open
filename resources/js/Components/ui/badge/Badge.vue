<script setup>
import { cva } from 'class-variance-authority';
import { cn } from '@/lib/utils';

// Badges de estado (DESIGN-SYSTEM §3, §7): fondo color/10, texto color/700, rounded-md, text-xs 500.
// Nada de badges sólidos saturados.
const badgeVariants = cva(
  'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium',
  {
    variants: {
      tone: {
        neutral: 'bg-slate-100 text-slate-700',
        teal: 'bg-teal-50 text-teal-700',
        emerald: 'bg-emerald-50 text-emerald-700',
        amber: 'bg-amber-50 text-amber-700',
        rose: 'bg-rose-50 text-rose-700',
        sky: 'bg-sky-50 text-sky-700',
      },
    },
    defaultVariants: { tone: 'neutral' },
  },
);

const props = defineProps({
  tone: { type: String, default: 'neutral' },
  class: { type: null, default: '' },
});
</script>

<template>
  <span :class="cn(badgeVariants({ tone: props.tone }), props.class)">
    <slot />
  </span>
</template>
