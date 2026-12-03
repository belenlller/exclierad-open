// Registro tree-shaken de ECharts + tema "cr" construido con los tokens del DESIGN-SYSTEM.
// Importar este módulo una vez (efecto secundario) antes de usar <VChart>.
import { use, registerTheme } from 'echarts/core';
import { BarChart, LineChart, PieChart } from 'echarts/charts';
import {
  GridComponent,
  TooltipComponent,
  LegendComponent,
} from 'echarts/components';
import { CanvasRenderer } from 'echarts/renderers';

use([
  BarChart,
  LineChart,
  PieChart,
  GridComponent,
  TooltipComponent,
  LegendComponent,
  CanvasRenderer,
]);

// Lee un token CSS de :root con fallback (mantiene ECharts en sync con el design system).
export function token(name, fallback) {
  if (typeof window === 'undefined') return fallback;
  const v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return v || fallback;
}

export function prefersReducedMotion() {
  return typeof window !== 'undefined'
    && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
}

// Paleta sobria derivada de los tokens (teal acento, semánticos del §3).
export function crPalette() {
  return [
    token('--primary-token', '#0d9488'),
    token('--info', '#0284c7'),
    token('--warning', '#d97706'),
    token('--success', '#059669'),
    token('--text-muted', '#475569'),
    token('--danger', '#e11d48'),
  ];
}

// Tema ECharts: tipografía Geist, sin sombras pesadas, grid limpio estilo Linear/Stripe.
function buildTheme() {
  const text = token('--text', '#0f172a');
  const muted = token('--text-muted', '#475569');
  const subtle = token('--text-subtle', '#94a3b8');
  const border = token('--border-token', '#e2e8f0');
  const surface = token('--surface', '#ffffff');

  return {
    color: crPalette(),
    textStyle: { fontFamily: "'Geist Sans', 'Inter', sans-serif", color: muted },
    title: { textStyle: { color: text } },
    grid: { borderColor: border },
    categoryAxis: {
      axisLine: { lineStyle: { color: border } },
      axisTick: { show: false },
      axisLabel: { color: subtle },
      splitLine: { show: false },
    },
    valueAxis: {
      axisLine: { show: false },
      axisTick: { show: false },
      axisLabel: { color: subtle },
      splitLine: { lineStyle: { color: border, type: 'dashed' } },
    },
    tooltip: {
      backgroundColor: surface,
      borderColor: border,
      borderWidth: 1,
      textStyle: { color: text, fontFamily: "'Geist Sans', 'Inter', sans-serif" },
      extraCssText: 'box-shadow: 0 8px 24px rgba(15,23,42,0.12); border-radius: 8px;',
    },
    legend: { textStyle: { color: muted } },
  };
}

registerTheme('cr', buildTheme());
