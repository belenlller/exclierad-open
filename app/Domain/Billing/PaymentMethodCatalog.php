<?php

namespace App\Domain\Billing;

use App\Enums\PaymentMethod;
use App\Models\PaymentMethodSetting;

/**
 * Catálogo de formas de pago: las 8 claves del enum + lo editable (nombre, visible, orden).
 *
 * Solo RENOMBRA u OCULTA. No hay borrado: los cobros registrados apuntan a la clave, y la clase
 * (caja / banco / no cobrado) la decide el código, porque de ella depende que el corte cuadre.
 * Sin fila en `payment_method_settings`, la forma usa su nombre por defecto y está visible.
 *
 * La tabla (8 filas) se lee una vez por instancia; `update()` la vuelve a leer.
 */
class PaymentMethodCatalog
{
    /** @var \Illuminate\Support\Collection<string, PaymentMethodSetting>|null */
    private $settings = null;

    /** @return array<string, string> clave => nombre visible */
    public function labels(): array
    {
        $rows = $this->settings();
        $out = [];
        foreach (PaymentMethod::cases() as $m) {
            $custom = trim((string) ($rows[$m->value]->label ?? ''));
            $out[$m->value] = $custom !== '' ? $custom : $m->label();
        }

        return $out;
    }

    /** Nombre visible de una clave (o la clave tal cual si no es del catálogo). */
    public function label(?string $method): string
    {
        if (! $method) {
            return '';
        }

        return $this->labels()[$method] ?? $method;
    }

    /** ¿La forma está visible (no oculta) en el catálogo? */
    public function isActive(string $method): bool
    {
        $row = $this->settings()[$method] ?? null;

        return $row === null || (bool) $row->active;
    }

    /**
     * Formas para el selector del POS y la facturación, en orden. `selectable` = visible y
     * elegible a mano (Puntos nunca: entra por el canje de la tarjeta).
     *
     * @return list<array{value:string,label:string,kind:string,capturesCard:bool,capturesReference:bool,selectable:bool}>
     */
    public function options(): array
    {
        $labels = $this->labels();

        return array_map(fn (PaymentMethod $m) => [
            'value' => $m->value,
            'label' => $labels[$m->value],
            'kind' => $m->kind()->value,
            'capturesCard' => $m->capturesCard(),
            'capturesReference' => $m->capturesReference(),
            'selectable' => $m->selectableInPos() && $this->isActive($m->value),
        ], $this->ordered());
    }

    /**
     * Filas para la administración del catálogo (Catálogos → Formas de pago).
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(): array
    {
        $rows = $this->settings();
        $labels = $this->labels();

        return array_map(fn (PaymentMethod $m) => [
            'method' => $m->value,
            'label' => $labels[$m->value],
            'default_label' => $m->label(),
            'kind' => $m->kind()->value,
            'kind_label' => $m->kind()->label(),
            'active' => $this->isActive($m->value),
            'selectable_in_pos' => $m->selectableInPos(),
            'sort_order' => (int) ($rows[$m->value]->sort_order ?? 0),
        ], $this->ordered());
    }

    /** Renombra y/u oculta una forma. Devuelve [antes, después] para la bitácora. */
    public function update(PaymentMethod $method, string $label, bool $active): array
    {
        $before = ['label' => $this->label($method->value), 'active' => $this->isActive($method->value)];

        PaymentMethodSetting::updateOrCreate(
            ['method' => $method->value],
            ['label' => trim($label), 'active' => $active],
        );
        $this->settings = null;

        return [$before, ['label' => trim($label), 'active' => $active]];
    }

    /** @return list<PaymentMethod> en el orden del catálogo (sort_order, luego el del enum) */
    private function ordered(): array
    {
        $rows = $this->settings();
        $cases = PaymentMethod::cases();
        $position = array_flip(array_map(fn ($m) => $m->value, $cases));

        usort($cases, fn (PaymentMethod $a, PaymentMethod $b) => [(int) ($rows[$a->value]->sort_order ?? 0), $position[$a->value]]
            <=> [(int) ($rows[$b->value]->sort_order ?? 0), $position[$b->value]]);

        return $cases;
    }

    /** @return \Illuminate\Support\Collection<string, PaymentMethodSetting> */
    private function settings()
    {
        return $this->settings ??= PaymentMethodSetting::query()->get()->keyBy('method');
    }
}
