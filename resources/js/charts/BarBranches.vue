<script setup>
import { computed } from 'vue';
import VChart from 'vue-echarts';
import './setup';
import { token, prefersReducedMotion } from './setup';

// Recaudación (barras, eje izq.) y estudios (barras, eje der.) por unidad.
const props = defineProps({
  data: { type: Array, default: () => [] }, // [{ name, studies_count, collection }]
});

const money = (v) => '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const option = computed(() => {
  const names = props.data.map((b) => b.name);
  const collection = props.data.map((b) => Number(b.collection || 0));
  const studies = props.data.map((b) => Number(b.studies_count || 0));
  const reduce = prefersReducedMotion();

  return {
    animation: !reduce,
    animationDuration: 850,
    animationEasing: 'cubicOut',          // las barras crecen al cargar
    grid: { top: 28, right: 16, bottom: 28, left: 16, containLabel: true },
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      valueFormatter: undefined,
      formatter: (rows) => {
        const label = rows[0]?.axisValue ?? '';
        const lines = rows.map((r) => {
          const val = r.seriesName === 'Recaudación' ? money(r.value) : `${r.value} estudios`;
          return `${r.marker}${r.seriesName}: <b>${val}</b>`;
        });
        return `<div style="font-weight:600;margin-bottom:2px">${label}</div>${lines.join('<br/>')}`;
      },
    },
    legend: { data: ['Recaudación', 'Estudios'], bottom: 0, icon: 'roundRect', itemWidth: 10, itemHeight: 10, textStyle: { fontSize: 11 } },
    xAxis: { type: 'category', data: names },
    yAxis: [
      { type: 'value', name: '', axisLabel: { formatter: (v) => (v >= 1000 ? `${v / 1000}k` : v) } },
      { type: 'value', name: '', position: 'right', splitLine: { show: false } },
    ],
    series: [
      {
        name: 'Recaudación',
        type: 'bar',
        yAxisIndex: 0,
        data: collection,
        barMaxWidth: 28,
        itemStyle: { color: token('--primary-token', '#0d9488'), borderRadius: [4, 4, 0, 0] },
      },
      {
        name: 'Estudios',
        type: 'bar',
        yAxisIndex: 1,
        data: studies,
        barMaxWidth: 28,
        itemStyle: { color: token('--info', '#0284c7'), borderRadius: [4, 4, 0, 0] },
      },
    ],
  };
});
</script>

<template>
  <VChart :option="option" theme="cr" autoresize style="height: 18rem; width: 100%" />
</template>
