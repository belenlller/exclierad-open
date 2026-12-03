<script setup>
import { computed } from 'vue';
import VChart from 'vue-echarts';
import './setup';
import { crPalette, prefersReducedMotion } from './setup';

// Demanda por modalidad (donut). Centro muestra el total.
const props = defineProps({
  data: { type: Array, default: () => [] }, // [{ name, count }]
});

const total = computed(() => props.data.reduce((acc, m) => acc + Number(m.count || 0), 0));

const option = computed(() => {
  const reduce = prefersReducedMotion();
  return {
    animation: !reduce,
    animationDuration: 800,
    animationEasing: 'cubicOut',
    animationType: 'scale',               // barrido suave de entrada
    color: crPalette(),
    tooltip: {
      trigger: 'item',
      formatter: (p) => `${p.marker}${p.name}: <b>${p.value}</b> (${p.percent}%)`,
    },
    legend: { bottom: 0, icon: 'circle', itemWidth: 9, itemHeight: 9, textStyle: { fontSize: 11 } },
    series: [
      {
        name: 'Modalidad',
        type: 'pie',
        radius: ['58%', '78%'],
        center: ['50%', '44%'],
        avoidLabelOverlap: true,
        padAngle: 2,
        itemStyle: { borderRadius: 6, borderColor: '#ffffff', borderWidth: 2 },
        label: { show: false },
        labelLine: { show: false },
        data: props.data.map((m) => ({ name: m.name, value: Number(m.count || 0) })),
      },
    ],
    graphic: {
      type: 'group',
      left: 'center',
      top: '36%',
      children: [
        { type: 'text', style: { text: String(total.value), font: "600 24px 'Geist Mono', monospace", fill: '#0f172a', textAlign: 'center' }, left: 'center' },
        { type: 'text', top: 30, style: { text: 'estudios', font: "400 11px 'Geist Sans', sans-serif", fill: '#94a3b8', textAlign: 'center' }, left: 'center' },
      ],
    },
  };
});
</script>

<template>
  <VChart :option="option" theme="cr" autoresize style="height: 18rem; width: 100%" />
</template>
