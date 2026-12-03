<script setup>
import { computed } from 'vue';
import VChart from 'vue-echarts';
import './setup';
import { token, prefersReducedMotion } from './setup';

// Barras genéricas para reportes (directivo / modalidad).
// data: [{ label, value }]. El eje puede formatearse como dinero o conteo.
const props = defineProps({
  data: { type: Array, default: () => [] },
  money: { type: Boolean, default: false }, // true → eje y tooltip en pesos
  unit: { type: String, default: 'estudios' }, // sufijo cuando no es dinero
  horizontal: { type: Boolean, default: false },
});

const fmtMoney = (v) =>
  '$' + Number(v || 0).toLocaleString('es-MX', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const option = computed(() => {
  const labels = props.data.map((d) => d.label);
  const values = props.data.map((d) => Number(d.value || 0));
  const reduce = prefersReducedMotion();

  const valueAxis = {
    type: 'value',
    axisLabel: {
      formatter: (v) => (props.money ? (v >= 1000 ? `${v / 1000}k` : v) : v),
    },
  };
  const categoryAxis = { type: 'category', data: labels };

  return {
    animation: !reduce,
    animationDuration: 850,
    animationEasing: 'cubicOut',
    grid: { top: 16, right: 16, bottom: 24, left: 16, containLabel: true },
    tooltip: {
      trigger: 'axis',
      axisPointer: { type: 'shadow' },
      formatter: (rows) => {
        const r = rows[0];
        const val = props.money ? fmtMoney(r.value) : `${r.value} ${props.unit}`;
        return `<div style="font-weight:600;margin-bottom:2px">${r.axisValue}</div>${r.marker}<b>${val}</b>`;
      },
    },
    xAxis: props.horizontal ? valueAxis : categoryAxis,
    yAxis: props.horizontal ? { ...categoryAxis, inverse: true } : valueAxis,
    series: [
      {
        type: 'bar',
        data: values,
        barMaxWidth: 28,
        itemStyle: {
          color: token('--primary-token', '#0d9488'),
          borderRadius: props.horizontal ? [0, 4, 4, 0] : [4, 4, 0, 0],
        },
      },
    ],
  };
});
</script>

<template>
  <!-- Altura por estilo directo, como las demás gráficas: vue-echarts inyecta
       `x-vue-echarts{height:100%}` fuera de capa y le gana a la clase `h-72` de Tailwind (en @layer),
       con lo que el lienzo medía 0 px (H-003 / M-003). -->
  <VChart :option="option" theme="cr" autoresize style="height: 18rem; width: 100%" />
</template>
