<?php

namespace App\Console\Commands;

use App\Enums\BranchModule;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Equipment;
use App\Models\Modality;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deja de una sola vez la configuración de sedes de una instancia, leída del archivo `sedes-iniciales.php`
 * de su PAQUETE DE MARCA (fuera del repo: `BRAND_PACKAGE_DIR/sedes-iniciales.php`, o --archivo):
 * códigos de sede del PACS, equipos de cada sede para el ligado sin código y las sedes que el archivo pida
 * crear. Ejemplo ficticio: database/data/sedes-iniciales.ejemplo.php.
 *
 * El archivo es un arreglo de secciones: `matriz` es la unidad principal (is_main); cualquier otra clave
 * es una sede que se busca por `find` (clave o nombre) y, con `create`, se crea si no existe. `label`
 * (opcional) es el nombre corto en los mensajes.
 *
 *  - TODO O NADA: primero arma el plan completo; si falta algo (la sede principal, una sede que el
 *    archivo no crea, una modalidad) o un dato ya capturado es distinto al del archivo, no aplica nada. Así el
 *    ligado nunca queda a medias.
 *  - Idempotente: lo que ya está igual no se toca; correrlo dos veces no cambia nada.
 *  - Nunca pisa un dato que alguien capturó distinto (p. ej. en Catálogos), salvo con --forzar.
 *  - Los datos sanitarios no se tocan: los captura el centro en Catálogos → Unidades.
 *  - Cada cambio queda en audit_log (SEDES_INICIALES).
 */
class SedesIniciales extends Command
{
    protected $signature = 'rad:sedes-iniciales
        {--dry-run : Muestra el plan sin escribir nada}
        {--omitir= : Secciones del archivo que se saltan, separadas por coma (p. ej. una sede histórica que todavía no existe)}
        {--forzar : Sustituye los datos ya capturados que sean distintos a los del archivo}
        {--archivo= : Archivo de configuración (por omisión BRAND_PACKAGE_DIR/sedes-iniciales.php del paquete de marca)}';

    protected $description = 'Configura las sedes del paquete de marca (principal y demás): códigos PACS, equipos y módulos; todo o nada';

    public const ACTION = 'SEDES_INICIALES';

    /** Campos que se fijan siempre (decisiones de operación), sin contarlos como conflicto. */
    private const POLICY_FIELDS = ['active', 'sort_order'];

    /** @var list<array{kind: string, target: string, label: string, model: Branch|Equipment|null, set: array<string, array{0: mixed, 1: mixed}>, attrs: array<string, mixed>}> */
    private array $plan = [];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, Branch|null> unidad encontrada para cada sección del archivo */
    private array $targets = [];

    /** @var array<string, string> sección → nombre corto para los mensajes */
    private array $labels = [];

    public function handle(): int
    {
        // El mismo objeto puede correr varias veces en un proceso (pruebas, otro comando): plan limpio.
        $this->plan = $this->errors = $this->warnings = $this->targets = $this->labels = [];
        $file = (string) ($this->option('archivo') ?: self::packageFile());
        if ($file === '' || ! is_file($file)) {
            $this->error($file === ''
                ? 'Sin archivo de sedes: indica --archivo= o BRAND_PACKAGE_DIR (carpeta del paquete de marca con sedes-iniciales.php).'
                : "No existe el archivo de configuración: {$file}");

            return self::FAILURE;
        }
        $config = require $file;
        if (! is_array($config)) {
            $this->error("El archivo {$file} no devuelve un arreglo de secciones.");

            return self::FAILURE;
        }
        $force = (bool) $this->option('forzar');
        $this->labels = ['matriz' => 'Matriz'] + array_map(fn ($s) => (string) ($s['label'] ?? ''), $config);

        $skip = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('omitir')))));
        foreach ($skip as $key) {
            if ($key === 'matriz' || ! isset($config[$key])) {
                $this->error("No se puede omitir «{$key}»: no es una sección omitible del archivo.");

                return self::FAILURE;
            }
            $this->warnings[] = "Se omite {$this->labelOf($key)} (--omitir).";
            unset($config[$key]);
        }

        $branches = ['matriz' => $this->findMain()];
        foreach ($config as $target => $section) {
            if ($target !== 'matriz') {
                $branches[$target] = $this->findBranch($section, $this->labelOf($target));
            }
        }
        $this->targets = $branches;

        foreach ($config as $target => $section) {
            $branch = $branches[$target] ?? null;
            if (! $branch && ! ($section['create'] ?? false)) {
                if ($target !== 'matriz') {
                    $this->errors[] = "La sede {$this->labelOf($target)} no existe: la crea su importación (o usa --omitir={$target}).";
                }

                continue;
            }
            $this->planBranch($target, $branch, $section['branch'] ?? [], $force);
            foreach ($section['equipment'] ?? [] as $i => $eq) {
                $this->planEquipment($target, $branch, $eq, ($i + 1) * 10, $force);
            }
        }
        $this->checkPacsCodes($config, $branches);
        $this->checkLogos($config);

        $this->printPlan();
        if ($this->errors !== []) {
            $this->newLine();
            $this->error('No se aplicó nada (todo o nada):');
            foreach ($this->errors as $e) {
                $this->line("  - {$e}");
            }

            return self::FAILURE;
        }
        if ($this->plan === []) {
            $this->info('Sin cambios: la configuración ya está aplicada.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->info('Simulación (--dry-run): no se escribió nada. '.count($this->plan).' cambios por aplicar.');

            return self::SUCCESS;
        }

        DB::transaction(fn () => $this->apply());
        $this->info('Aplicado: '.count($this->plan).' cambios (bitácora: '.self::ACTION.').');

        return self::SUCCESS;
    }

    // ── Plan ─────────────────────────────────────────────────────────────────

    private function findMain(): ?Branch
    {
        $main = Branch::where('is_main', true)->get();
        if ($main->count() !== 1) {
            $this->errors[] = 'Debe haber exactamente una unidad principal (hay '.$main->count().').';

            return null;
        }

        return $main->first();
    }

    private function findBranch(array $section, string $label): ?Branch
    {
        $find = $section['find'] ?? [];
        $byCode = isset($find['code']) ? Branch::where('code', strtoupper($find['code']))->first() : null;
        $byName = isset($find['name']) ? Branch::where('name', $find['name'])->get() : collect();
        if ($byCode && $byName->isNotEmpty() && ! $byName->contains('id', $byCode->id)) {
            $this->errors[] = "Hay dos unidades candidatas para {$label}: una por clave y otra por nombre.";
        }
        if ($byName->count() > 1) {
            $this->errors[] = "Hay {$byName->count()} unidades llamadas «{$find['name']}».";
        }

        return $byCode ?? $byName->first();
    }

    private function planBranch(string $target, ?Branch $branch, array $wanted, bool $force): void
    {
        if (isset($wanted['code'])) {
            $wanted['code'] = strtoupper($wanted['code']);
            $taken = Branch::where('code', $wanted['code'])->when($branch, fn ($q) => $q->whereKeyNot($branch->id))->exists();
            if ($taken) {
                $this->errors[] = "La clave {$wanted['code']} ya es de otra unidad.";
            }
        }
        if (isset($wanted['modules'])) {
            $wanted['modules'] = self::modules($wanted['modules']);
            $unknown = array_diff($wanted['modules'], array_map(fn ($m) => $m->value, BranchModule::cases()));
            if ($unknown !== []) {
                $this->errors[] = 'Módulos desconocidos: '.implode(', ', $unknown).'.';
            }
        }
        if (isset($wanted['pacs_codes'])) {
            $wanted['pacs_codes'] = implode(', ', Branch::splitCodes($wanted['pacs_codes']));
        }

        $set = $this->diff($branch, $wanted, $force, $this->labelOf($target));
        if (! $branch || $set !== []) {
            $this->plan[] = ['kind' => 'branch', 'target' => $target, 'label' => $this->labelOf($target), 'model' => $branch, 'set' => $set, 'attrs' => $wanted];
        }
    }

    private function planEquipment(string $target, ?Branch $branch, array $eq, int $sort, bool $force): void
    {
        $modality = Modality::where('code', $eq['modality'])->orderBy('id')->first();
        if (! $modality) {
            $this->errors[] = "No existe la modalidad {$eq['modality']} (equipo {$eq['name']}).";

            return;
        }
        $wanted = [
            'name' => $eq['name'], 'code' => $eq['code'] ?? null, 'modality_id' => $modality->id,
            'manufacturer' => $eq['manufacturer'], 'model' => $eq['model'], 'station_name' => $eq['station_name'],
            'serial_number' => $eq['serial_number'] ?? null, 'ae_title' => $eq['ae_title'] ?? null,
            'active' => (bool) ($eq['active'] ?? true),
        ];

        $existing = null;
        if ($branch) {
            $existing = Equipment::where('branch_id', $branch->id)
                ->whereRaw('LOWER(station_name) = ?', [mb_strtolower($eq['station_name'])])
                ->whereRaw('LOWER(model) = ?', [mb_strtolower($eq['model'])])->first()
                ?? Equipment::where('branch_id', $branch->id)->where('name', $eq['name'])->first();
        }
        $label = "{$this->labelOf($target)} · {$eq['name']}";
        $set = $this->diff($existing, $wanted, $force, $label);
        if (! $existing || $set !== []) {
            $this->plan[] = ['kind' => 'equipment', 'target' => $target, 'label' => $label, 'model' => $existing, 'set' => $set,
                'attrs' => $wanted + ['capacity' => 1, 'sort_order' => $sort]];
        }
    }

    /**
     * Qué cambia en un modelo existente: vacío → se llena; igual → nada; distinto → conflicto (o se
     * sustituye con --forzar). Los campos de POLICY_FIELDS siempre se fijan.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function diff(Branch|Equipment|null $model, array $wanted, bool $force, string $label): array
    {
        $set = [];
        foreach ($wanted as $field => $new) {
            $old = $model?->{$field};
            if ($field === 'modules') {
                $old = $old === null ? null : self::modules($old);
            }
            if (self::same($old, $new)) {
                continue;
            }
            if ($model && ! self::blank($old) && ! in_array($field, self::POLICY_FIELDS, true) && ! is_bool($new) && ! $force) {
                $this->errors[] = "{$label}: «{$field}» ya vale «".self::show($old)."» y el archivo dice «".self::show($new).'» (usa --forzar para sustituirlo).';

                continue;
            }
            $set[$field] = [$old, $new];
        }

        return $set;
    }

    /** Un código de sede del PACS es de una sola unidad. */
    private function checkPacsCodes(array $config, array $branches): void
    {
        $targets = collect($branches)->filter()->map->id->values()->all();
        foreach ($config as $target => $section) {
            $codes = Branch::splitCodes($section['branch']['pacs_codes'] ?? null);
            $own = $branches[$target]?->id;
            foreach (Branch::whereNotNull('pacs_codes')->get(['id', 'name', 'pacs_codes']) as $other) {
                if ($other->id === $own) {
                    continue;
                }
                $shared = array_intersect($codes, Branch::splitCodes($other->pacs_codes));
                if ($shared !== [] && ! in_array($other->id, $targets, true)) {
                    $this->errors[] = 'El código PACS '.implode(', ', $shared)." ya es de la unidad «{$other->name}».";
                }
            }
        }
    }

    private function checkLogos(array $config): void
    {
        foreach ($config as $section) {
            $logo = $section['branch']['logo_path'] ?? null;
            if ($logo && ! is_file(public_path($logo))) {
                $this->warnings[] = "El logotipo {$logo} todavía no está publicado: el PDF usará el de la marca hasta el siguiente despliegue.";
            }
        }
    }

    // ── Aplicar ──────────────────────────────────────────────────────────────

    private function apply(): void
    {
        $ids = array_map(fn (?Branch $b) => $b?->id, $this->targets);
        foreach ($this->plan as $op) {
            if ($op['kind'] !== 'branch') {
                continue;
            }
            $branch = $op['model'] ?? new Branch;
            $before = $op['model'] ? $op['model']->only(array_keys($op['set'])) : null;
            $branch->fill($op['model'] ? array_map(fn ($c) => $c[1], $op['set']) : $op['attrs'])->save();
            $ids[$op['target']] = $branch->id;
            $this->audit($branch, $op, $before);
        }
        foreach ($this->plan as $op) {
            if ($op['kind'] !== 'equipment') {
                continue;
            }
            $equipment = $op['model'] ?? new Equipment(['branch_id' => $ids[$op['target']]]);
            $before = $op['model'] ? $op['model']->only(array_keys($op['set'])) : null;
            $equipment->fill($op['model'] ? array_map(fn ($c) => $c[1], $op['set']) : $op['attrs'])->save();
            $this->audit($equipment, $op, $before);
        }
    }

    private function audit(Branch|Equipment $model, array $op, ?array $before): void
    {
        AuditLog::create([
            'user_id' => null,
            'action' => self::ACTION,
            'description' => ($op['model'] ? 'Actualiza ' : 'Crea ').($op['kind'] === 'branch' ? 'unidad' : 'equipo').": {$op['label']}",
            'model_type' => $model::class,
            'model_id' => $model->id,
            'old_values' => $before,
            'new_values' => $op['model'] ? array_map(fn ($c) => $c[1], $op['set']) : $op['attrs'],
            'ip_address' => null,
            'user_agent' => 'artisan rad:sedes-iniciales',
        ]);
    }

    // ── Salida ───────────────────────────────────────────────────────────────

    private function printPlan(): void
    {
        $this->line('Configuración de sedes ('.($this->option('dry-run') ? 'simulación' : 'aplicación').')');
        foreach ($this->plan as $op) {
            $isBranch = $op['kind'] === 'branch';
            if (! $op['model'] && ! $isBranch) {
                // Equipo nuevo en una línea: modalidad · fabricante · modelo · estación · serie · AE · activo.
                $a = $op['attrs'];
                $this->line("  + Equipo nuevo: {$op['label']} — ".implode(' · ', array_filter([
                    Modality::find($a['modality_id'])?->code, $a['manufacturer'], $a['model'], 'estación '.$a['station_name'],
                    $a['serial_number'] ? 'serie '.$a['serial_number'] : null, $a['ae_title'] ? 'AE '.$a['ae_title'] : null,
                    $a['active'] ? 'activo' : 'inactivo',
                ])));

                continue;
            }
            if (! $op['model']) {
                $this->line("  + Unidad nueva: {$op['label']}");
                foreach ($op['attrs'] as $field => $value) {
                    $this->line("      {$field}: ".self::show($value));
                }

                continue;
            }
            $this->line('  ~ '.($isBranch ? 'Unidad' : 'Equipo').": {$op['label']}");
            foreach ($op['set'] as $field => [$old, $new]) {
                $this->line("      {$field}: ".self::show($old).' → '.self::show($new));
            }
        }
        foreach ($this->warnings as $w) {
            $this->warn("  ! {$w}");
        }
    }

    private function labelOf(string $target): string
    {
        return ($this->labels[$target] ?? '') ?: strtoupper($target);
    }

    /** `sedes-iniciales.php` del paquete de marca de la instancia (BRAND_PACKAGE_DIR), o vacío. */
    public static function packageFile(): string
    {
        $dir = rtrim((string) config('brand.package_dir', ''), '/');

        return $dir === '' ? '' : "{$dir}/sedes-iniciales.php";
    }

    /** @return list<string> */
    private static function modules(array $modules): array
    {
        $m = array_values(array_unique($modules));
        sort($m);

        return $m;
    }

    private static function blank(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [];
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (self::blank($a) && self::blank($b)) {
            return true;
        }
        if (is_bool($b) || is_bool($a)) {
            return (bool) $a === (bool) $b;
        }
        if (is_int($b) && is_numeric($a)) {
            return (int) $a === $b;
        }

        return $a === $b || (is_string($a) && is_string($b) && trim($a) === trim($b));
    }

    private static function show(mixed $v): string
    {
        return match (true) {
            $v === null => '(vacío)',
            is_bool($v) => $v ? 'sí' : 'no',
            is_array($v) => '['.implode(', ', $v).']',
            default => (string) $v,
        };
    }
}
