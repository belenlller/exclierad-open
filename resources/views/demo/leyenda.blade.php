{{-- Leyenda fija de la red de demostración (DEMO_RED). Va en todas las páginas, también en el login y el
     portal del paciente. Sin datos del centro más allá de su nombre; el texto sale de App\Support\DemoLegend. --}}
@if (\App\Support\DemoLegend::enabled())
<style>
  body { padding-bottom: 3.25rem; }
  .demo-red-leyenda { position: fixed; left: 0; right: 0; bottom: 0; z-index: 2147483000; background: rgba(15, 23, 42, .94);
    color: #e2e8f0; font: 11px/1.35 ui-sans-serif, system-ui, sans-serif; padding: .45rem .9rem; display: flex; gap: .75rem;
    align-items: center; justify-content: center; text-align: center; }
  .demo-red-leyenda strong { color: #fde68a; font-weight: 600; }
  .demo-red-leyenda a { color: #93c5fd; text-decoration: underline; white-space: nowrap; }
  @media print { .demo-red-leyenda { position: static; } body { padding-bottom: 0; } }
</style>
<div class="demo-red-leyenda" role="note" aria-label="Aviso de demostración">
  <span><strong>Demostración no oficial</strong> {{ \Illuminate\Support\Str::after(\App\Support\DemoLegend::text(), 'Demostración no oficial ') }}</span>
  <a href="{{ \App\Support\DemoLegend::ABOUT_PATH }}">Acerca de este demo</a>
</div>
@endif
