<?php

namespace App\Models;

use App\Enums\BranchModule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Branch extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'short_name',
        'address',
        'phone',
        'whatsapp',
        'schedule_text',
        'logo_path',
        'is_main',
        'active',
        'sort_order',
        'catalog_restricted',
        'modules',
        'pacs_codes',
        'sanitary_license_kind',
        'sanitary_license',
        'sanitary_responsible',
        'sanitary_responsible_specialty',
        'sanitary_responsible_license',
        'sanitary_responsible_specialty_license',
        'sanitary_license_issued_at',
        'sanitary_license_expires_at',
        'sanitary_responsible_notice_at',
        'sanitary_responsible_notice_expires_at',
        'dicom_aet',
        'dicom_host',
        'dicom_port',
        'dicom_notes',
    ];

    protected function casts(): array
    {
        return [
            'dicom_port' => 'integer',
            'is_main' => 'boolean',
            'active' => 'boolean',
            'sort_order' => 'integer',
            'catalog_restricted' => 'boolean',
            'modules' => 'array',
            'sanitary_license_issued_at' => 'date:Y-m-d',
            'sanitary_license_expires_at' => 'date:Y-m-d',
            'sanitary_responsible_notice_at' => 'date:Y-m-d',
            'sanitary_responsible_notice_expires_at' => 'date:Y-m-d',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** Orden de los selectores: la principal primero, luego el orden capturado y el nombre. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('is_main')->orderBy('sort_order')->orderBy('name');
    }

    /** ¿El módulo está encendido en esta unidad? NULL en `modules` = todos. */
    public function hasModule(BranchModule|string $module): bool
    {
        $value = $module instanceof BranchModule ? $module->value : $module;
        if (BranchModule::tryFrom($value)?->availableInInstance() === false) {
            return false;
        }

        return $this->modules === null || in_array($value, $this->modules, true);
    }

    /** ¿La unidad elegida (null o -1 = ninguna concreta) existe y tiene apagada la caja? (BX-18) */
    public static function lacksCaja(?int $branchId): bool
    {
        return $branchId > 0 && ! (self::find($branchId)?->hasModule(BranchModule::CAJA) ?? true);
    }

    /** @return list<int> unidades con el portal de resultados apagado (sus estudios no salen a pacientes) */
    public static function portalBlockedIds(): array
    {
        return self::query()->when(BranchModule::PORTAL->availableInInstance(), fn ($q) => $q->whereNotNull('modules'))
            ->get(['id', 'modules'])
            ->reject(fn (Branch $b) => $b->hasModule(BranchModule::PORTAL))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<string> módulos encendidos (todos si `modules` es NULL), sin los que la instalación no tiene */
    public function enabledModules(): array
    {
        $modules = $this->modules ?? array_map(fn (BranchModule $m) => $m->value, BranchModule::cases());

        return array_values(array_filter($modules, fn (string $m) => BranchModule::tryFrom($m)?->availableInInstance() !== false));
    }

    /**
     * Códigos de sede del AccessionNumber de esta unidad («MDN, ABC» → ['MDN', 'ABC']).
     *
     * @return list<string>
     */
    public static function splitCodes(?string $codes): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($c) => strtoupper(trim($c)),
            explode(',', (string) $codes),
        ))));
    }

    /** Campos sanitarios de la unidad (los del PDF de interpretación). */
    public const SANITARY_FIELDS = [
        'sanitary_license' => 'licencia o aviso COFEPRIS',
        'sanitary_responsible' => 'responsable sanitario',
        'sanitary_responsible_license' => 'cédula profesional del responsable',
        'sanitary_responsible_specialty' => 'especialidad del responsable',
        'sanitary_responsible_specialty_license' => 'cédula de especialidad del responsable',
    ];

    /** ¿Tiene capturados sus propios datos sanitarios? (si no, el PDF usa los de la marca). */
    public function hasOwnSanitaryData(): bool
    {
        return trim((string) $this->sanitary_license) !== '' || trim((string) $this->sanitary_responsible) !== '';
    }

    /** Días antes del vencimiento en que se avisa (Configuración › Empresa y tablero del Admin). */
    public const SANITARY_NOTICE_DAYS = 30;

    /** Vencimientos que se vigilan: columna => qué vence. */
    public const SANITARY_EXPIRIES = [
        'sanitary_license_expires_at' => 'licencia o aviso de funcionamiento',
        'sanitary_responsible_notice_expires_at' => 'aviso de responsable sanitario',
    ];

    /**
     * Vencimientos próximos (30 días o menos) o ya pasados de los datos sanitarios. El PDF sigue
     * imprimiendo lo capturado: esto solo avisa para que se capturen los datos nuevos.
     *
     * @return list<array{field: string, label: string, date: string, days: int, expired: bool, message: string}>
     */
    public function sanitaryAlerts(): array
    {
        $today = now()->startOfDay();
        $alerts = [];
        foreach (self::SANITARY_EXPIRIES as $field => $label) {
            $date = $this->{$field};
            if (! $date) {
                continue;
            }
            $days = (int) $today->diffInDays($date->copy()->startOfDay(), false);
            if ($days > self::SANITARY_NOTICE_DAYS) {
                continue;
            }
            $expired = $days < 0;
            $alerts[] = [
                'field' => $field,
                'label' => $label,
                'date' => $date->format('d/m/Y'), // formato local, como el resto del sistema (BM-21)
                'days' => $days,
                'expired' => $expired,
                'message' => $expired
                    ? 'Vencida: capture los datos nuevos'
                    : ($days === 0 ? 'Vence hoy' : "Vence en {$days} ".($days === 1 ? 'día' : 'días')),
            ];
        }

        return $alerts;
    }

    /**
     * Avisos de todas las sedes activas, para el tablero del Admin.
     *
     * @return list<array{branch_id: int, branch: string, field: string, label: string, date: string, days: int, expired: bool, message: string}>
     */
    public static function sanitaryAlertsForActive(): array
    {
        return self::active()->ordered()->get()->flatMap(fn (Branch $b) => array_map(
            fn (array $a) => ['branch_id' => $b->id, 'branch' => $b->name, ...$a],
            $b->sanitaryAlerts(),
        ))->values()->all();
    }

    /**
     * Lo mínimo para dar por completos los datos sanitarios de la sede: tipo, número y responsable (BX). La
     * especialidad y las cédulas del responsable se imprimen si existen, pero no marcan la sede como incompleta.
     */
    public const SANITARY_REQUIRED = [
        'sanitary_license_kind' => 'tipo de documento (licencia o aviso)',
        'sanitary_license' => 'número de la licencia o aviso',
        'sanitary_responsible' => 'responsable sanitario',
    ];

    /**
     * Datos sanitarios que faltan en la FILA de la sede (no en la marca). Un solo criterio para Catálogos ›
     * Unidades y Configuración › Empresa (BX).
     *
     * @return list<string>
     */
    public function missingSanitaryFields(): array
    {
        return array_values(array_map(fn ($f) => self::SANITARY_REQUIRED[$f], array_filter(
            array_keys(self::SANITARY_REQUIRED),
            fn ($f) => trim((string) $this->{$f}) === '',
        )));
    }

    /** Nombre para la pastilla de la barra y las columnas angostas. */
    public function displayShortName(): string
    {
        return $this->short_name ?: $this->name;
    }

    /**
     * Unidades que la persona puede elegir en un selector: todas si ve todas; si no, solo la suya
     * (ninguna si no tiene unidad asignada). Mismo criterio que User::scopedBranch().
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->seesAllBranches() ? $query : $query->whereKey($user->branch_id ?? -1);
    }

    /** Servicios que ofrece la unidad (solo cuenta si `catalog_restricted`). */
    public function studyTypes(): BelongsToMany
    {
        return $this->belongsToMany(StudyType::class)->withTimestamps();
    }

    /**
     * ¿La unidad ofrece estos servicios? Una unidad sin catálogo restringido ofrece todos.
     *
     * @param  list<int>  $studyTypeIds
     * @return list<int> los que NO ofrece
     */
    public function notOffered(array $studyTypeIds): array
    {
        if (! $this->catalog_restricted) {
            return [];
        }
        $offered = $this->studyTypes()->whereKey($studyTypeIds)->pluck('study_types.id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_diff(array_map('intval', $studyTypeIds), $offered));
    }

    public function hours(): HasMany
    {
        return $this->hasMany(BranchHour::class)->orderBy('weekday');
    }

    public function equipment(): HasMany
    {
        return $this->hasMany(Equipment::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function studies(): HasMany
    {
        return $this->hasMany(Study::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function incomeEntries(): HasMany
    {
        return $this->hasMany(IncomeEntry::class);
    }

    public function expenseEntries(): HasMany
    {
        return $this->hasMany(ExpenseEntry::class);
    }

    public function materialStocks(): HasMany
    {
        return $this->hasMany(MaterialStock::class);
    }

    public function materialEntries(): HasMany
    {
        return $this->hasMany(MaterialEntry::class);
    }
}
