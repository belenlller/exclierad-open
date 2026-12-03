<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Tira de pestañas de Procedimientos (`Pages/Interpretations.vue`): las flechas «Anterior» y
 * «Siguiente» DESPLAZAN la tira, no cambian la pestaña activa (decisión de producto, 2026-11-20). Se atenúan
 * cuando no hay más hacia ese lado y, al elegir una pestaña, la activa queda a la vista.
 */
class ProcedureTabStripTest extends TestCase
{
    private function vue(): string
    {
        return (string) file_get_contents(resource_path('js/Pages/Interpretations.vue'));
    }

    public function test_las_flechas_desplazan_la_tira_y_no_cambian_la_pestana(): void
    {
        $vue = $this->vue();

        // Ya no existe la navegación que cambiaba de pestaña.
        $this->assertStringNotContainsString('navTab(', $vue);

        // Cada flecha desplaza la tira y se deshabilita (atenuada) cuando no hay más hacia su lado.
        $this->assertMatchesRegularExpression('/@click="scrollTabs\(-1\)" title="Anterior"[^>]*:disabled="!tabCanPrev"[^>]*disabled:opacity-30/s', $vue);
        $this->assertMatchesRegularExpression('/@click="scrollTabs\(1\)" title="Siguiente"[^>]*:disabled="!tabCanNext"[^>]*disabled:opacity-30/s', $vue);

        // scrollTabs solo mueve el contenedor, con desplazamiento suave, y no toca activeTab.
        $this->assertSame(1, preg_match('/function scrollTabs\(dir\) \{(.*?)\n\}/s', $vue, $m));
        $this->assertStringContainsString('el.scrollBy(', $m[1]);
        $this->assertStringContainsString("behavior: 'smooth'", $m[1]);
        $this->assertStringContainsString('el.clientWidth * 0.8', $m[1]);
        $this->assertStringNotContainsString('activeTab', $m[1]);

        // Los extremos se calculan con la posición real de la tira y se recalculan al desplazarse.
        $this->assertSame(1, preg_match('/function updateTabArrows\(\) \{(.*?)\n\}/s', $vue, $u));
        $this->assertStringContainsString('tabCanPrev.value = el.scrollLeft > 1', $u[1]);
        $this->assertStringContainsString('tabCanNext.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 1', $u[1]);
        $this->assertMatchesRegularExpression('/ref="tabScroller"[^>]*@scroll\.passive="updateTabArrows"/s', $vue);
        $this->assertStringContainsString('new ResizeObserver(updateTabArrows)', $vue);
    }

    public function test_al_cambiar_de_pestana_la_activa_queda_a_la_vista_sin_mover_la_pagina(): void
    {
        $vue = $this->vue();

        $this->assertStringContainsString('watch(activeTab, scrollActiveIntoView);', $vue);
        $this->assertSame(1, preg_match('/function scrollActiveIntoView\(\) \{(.*?)\n\}/s', $vue, $m));
        $this->assertStringContainsString('[data-state="active"]', $m[1]);
        $this->assertStringContainsString('strip.scrollBy(', $m[1]);
        // scrollIntoView también desplaza la página en vertical: no se usa.
        $this->assertStringNotContainsString('scrollIntoView(', $m[1]);
    }
}
