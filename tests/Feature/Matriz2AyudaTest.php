<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Http\Controllers\Matriz2\HelpController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Concerns\BuildsBranchFixtures;
use Tests\TestCase;

/** Matriz 2, renglones 42 y 43: ayuda en línea con el manual de usuario del RIS dentro del sistema. */
class Matriz2AyudaTest extends TestCase
{
    use BuildsBranchFixtures;
    use RefreshDatabase;

    public function test_el_manual_completo_se_sirve_dentro_del_sistema(): void
    {
        $chapters = HelpController::chapters();
        $this->assertGreaterThanOrEqual(10, count($chapters));
        $slugs = array_column($chapters, 'slug');
        foreach (['acceso', 'agenda', 'lista-de-trabajo', 'sala', 'accesos-temporales', 'configuracion', 'ayuda'] as $slug) {
            $this->assertContains($slug, $slugs);
        }
        // Sin guiones largos en el texto visible y sin HTML propio.
        foreach ($chapters as $c) {
            $this->assertStringNotContainsString('—', $c['html'], $c['slug']);
            $this->assertStringNotContainsString('<script', $c['html']);
        }
        $lista = collect($chapters)->firstWhere('slug', 'lista-de-trabajo');
        $this->assertContains('/main', $lista['routes']);

        $this->get('/ayuda')->assertRedirect(); // sin sesión, al login
        $this->actingAs($this->staff(UserRole::TECNICO, $this->main))->get('/ayuda')->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Matriz2/Ayuda')->has('chapters', count($chapters)));
    }
}
