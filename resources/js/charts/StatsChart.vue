<script setup>
import { computed } from 'vue';
import VChart from 'vue-echarts';
import './setup';
import { crPalette, prefersReducedMotion } from './setup';

// Gráfica configurable del módulo estadístico (matriz 2, renglón 65): barras, pastel o líneas sobre
// el resultado agrupado de un reporte personalizado. data: [{ label, value, series? }].
const props = defineProps({
  data: { type: Array, default: () => [] },
  type: { type: String, default: 'barras' }, // barras | pastel | lineas
  unit: { type: String, default: 'registros' },
});

const option = computed(() => {
  const reduce = prefersReducedMotion();
  const base = { animation: !reduce, animationDuration: 700, color: crPalette() };
  const labels = [...new Set(props.data.map((d) => d.label))];
  const seriesNames = [...new Set(props.data.map((d) => d.series ?? ''))];

  if (props.type === 'pastel') {
    const totals = labels.map((l) => ({ name: l || 'Sin dato', value: props.data.filter((d) => d.label === l).reduce((a, d) => a + Number(d.value || 0), 0) }));
    return {
      ...base,
      tooltip: { trigger: 'item', formatter: (p) => `${p.marker}${p.name}: <b>${p.value}</b> ${props.unit} (${p.percent}%)` },
      legend: { bottom: 0, type: 'scroll', icon: 'circle', itemWidth: 9, itemHeight: 9, textStyle: { fontSize: 11 } },
      series: [{ type: 'pie', radius: ['45%', '72%'], center: ['50%', '45%'], padAngle: 1, itemStyle: { borderRadius: 4, borderColor: '#fff', borderWidth: 2 }, label: { show: false }, data: totals }],
    };
  }
  const kind = props.type === 'lineas' ? 'line' : 'bar';
  return {
    ...base,
    grid: { top: 24, right: 16, bottom: seriesNames.length > 1 ? 40 : 24, left: 16, containLabel: true },
    tooltip: { trigger: 'axis', axisPointer: { type: kind === 'bar' ? 'shadow' : 'line' } },
    legend: seriesNames.length > 1 ? { bottom: 0, type: 'scroll', textStyle: { fontSize: 11 } } : undefined,
    xAxis: { type: 'category', data: labels.map((l) => l || 'Sin dato'), axisLabel: { interval: 0, rotate: labels.length > 8 ? 35 : 0 } },
    yAxis: { type: 'value', minInterval: 1 },
    series: seriesNames.map((s) => ({
      name: s || props.unit,
      type: kind,
      smooth: kind === 'line',
      barMaxWidth: 28,
      stack: kind === 'bar' && seriesNames.length > 1 ? 'total' : undefined,
      itemStyle: kind === 'bar' ? { borderRadius: [3, 3, 0, 0] } : undefined,
      data: labels.map((l) => props.data.filter((d) => d.label === l && (d.series ?? '') === s).reduce((a, d) => a + Number(d.value || 0), 0)),
    })),
  };
});
</script>

<template>
  <VChart :option="option" theme="cr" autoresize style="height: 20rem; width: 100%" />
</template>
