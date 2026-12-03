<script setup>
import { computed } from 'vue';
import VChart from 'vue-echarts';
import './setup';
import { token, prefersReducedMotion } from './setup';

// Ingresos cobrados por día del periodo. La línea se traza al cargar.
const props = defineProps({
  data: { type: Array, default: () => [] }, // [{ date, total }]
});

const money = (v) => '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const shortDate = (d) => {
  const dt = new Date(d + 'T00:00:00');
  return dt.toLocaleDateString('es-MX', { day: '2-digit', month: 'short' });
};

const option = computed(() => {
  const reduce = prefersReducedMotion();
  const teal = token('--primary-token', '#0d9488');
  return {
    animation: !reduce,
    animationDuration: 1100,
    animationEasing: 'cubicOut',          // traza progresiva de la línea
    grid: { top: 24, right: 18, bottom: 24, left: 16, containLabel: true },
    tooltip: {
      trigger: 'axis',
      formatter: (rows) => {
        const r = rows[0];
        return `<div style="font-weight:600;margin-bottom:2px">${r.axisValue}</div>${r.marker}Ingresos: <b>${money(r.value)}</b>`;
      },
    },
    xAxis: {
      type: 'category',
      boundaryGap: false,
      data: props.data.map((p) => shortDate(p.date)),
    },
    yAxis: { type: 'value', axisLabel: { formatter: (v) => (v >= 1000 ? `${v / 1000}k` : v) } },
    series: [
      {
        name: 'Ingresos',
        type: 'line',
        smooth: true,
        showSymbol: false,
        sampling: 'lttb',
        data: props.data.map((p) => Number(p.total || 0)),
        lineStyle: { width: 2, color: teal },
        itemStyle: { color: teal },
        areaStyle: {
          // degradado apenas perceptible (permitido por §1, no es "vistoso")
          color: {
            type: 'linear', x: 0, y: 0, x2: 0, y2: 1,
            colorStops: [
              { offset: 0, color: 'rgba(13,148,136,0.16)' },
              { offset: 1, color: 'rgba(13,148,136,0.00)' },
            ],
          },
        },
      },
    ],
  };
});
</script>

<template>
  <VChart :option="option" theme="cr" autoresize style="height: 16rem; width: 100%" />
</template>
