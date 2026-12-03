<script setup>
import { computed } from 'vue';
import VChart from 'vue-echarts';
import './setup';
import { crPalette, prefersReducedMotion } from './setup';

// Volumen de estudios por día del periodo (barras verticales). Ideal para la vista semanal Lun–Vie.
const props = defineProps({
  data: { type: Array, default: () => [] }, // [{ date, count }]
});

const shortDate = (d) => {
  const dt = new Date(d + 'T00:00:00');
  return dt.toLocaleDateString('es-MX', { weekday: 'short', day: '2-digit' });
};

const option = computed(() => {
  const reduce = prefersReducedMotion();
  return {
    color: crPalette(),
    animation: !reduce,
    animationDuration: 700,
    animationEasing: 'cubicOut',
    grid: { top: 24, right: 14, bottom: 24, left: 8, containLabel: true },
    tooltip: {
      trigger: 'axis',
      formatter: (rows) => {
        const r = rows[0];
        return `<div style="font-weight:600;margin-bottom:2px">${r.axisValue}</div>${r.marker}Estudios: <b>${r.value}</b>`;
      },
    },
    xAxis: {
      type: 'category',
      data: props.data.map((p) => shortDate(p.date)),
    },
    yAxis: { type: 'value', minInterval: 1 },
    series: [
      {
        name: 'Estudios',
        type: 'bar',
        barWidth: '52%',
        colorBy: 'data',                    // cada día con un color de la paleta
        data: props.data.map((p) => Number(p.count || 0)),
        itemStyle: { borderRadius: [4, 4, 0, 0] },
      },
    ],
  };
});
</script>

<template>
  <VChart :option="option" theme="cr" autoresize style="height: 16rem; width: 100%" />
</template>
