<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * BX-14 y BX-20: las pantallas no usan window.confirm / prompt / alert, que bloquean la pestaña, no se
 * pueden validar ni dar formato y cuelgan la automatización. Se usa @/composables/useDialogs
 * (probado con node --test tests/js/useDialogs.test.mjs), que pinta <AppDialogs /> en AppLayout.
 */
class NativeDialogsTest extends TestCase
{
    public function test_ninguna_pantalla_usa_dialogos_nativos_del_navegador(): void
    {
        $offenders = [];
        foreach ((new Finder)->files()->in(resource_path('js'))->name(['*.vue', '*.js']) as $file) {
            foreach (preg_split('/\R/', $file->getContents()) as $n => $line) {
                if (preg_match('/(?<![\w.$])(?:window\.)?(?:confirm|prompt|alert)\s*\(/', $line)) {
                    $offenders[] = $file->getRelativePathname().':'.($n + 1);
                }
            }
        }

        $this->assertSame([], $offenders, 'Usar confirmDialog/promptDialog/alertDialog de @/composables/useDialogs.');
    }

    public function test_el_layout_pinta_los_dialogos_propios(): void
    {
        $this->assertStringContainsString('<AppDialogs />', file_get_contents(resource_path('js/Layouts/AppLayout.vue')));
    }
}
