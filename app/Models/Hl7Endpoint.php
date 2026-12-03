<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Sistema con el que se habla HL7 v2.x: un origen (inbound) que nos manda ADT y órdenes, o un destino
 * (outbound) al que se le mandan resultados (ORU) y cambios de estado de la orden (ORM).
 */
class Hl7Endpoint extends Model
{
    public const INBOUND = 'inbound';

    public const OUTBOUND = 'outbound';

    /** Eventos de salida que un destino puede suscribir. */
    public const EVENTS = ['ORU', 'ORM'];

    protected $fillable = [
        'name', 'direction', 'enabled', 'host', 'port', 'remote_application', 'remote_facility',
        'allowed_ips', 'events', 'hl7_version', 'assigning_authority', 'default_branch_id',
        'default_payer_id', 'system_user_id', 'max_attempts', 'timeout_seconds', 'allow_merge',
        'allow_internal_ids',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'allow_merge' => 'boolean',
            'allow_internal_ids' => 'boolean',
            'events' => 'array',
            'port' => 'integer',
            'max_attempts' => 'integer',
            'timeout_seconds' => 'integer',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Hl7Message::class, 'endpoint_id');
    }

    public function systemUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'system_user_id');
    }

    public function wants(string $event): bool
    {
        return $this->enabled && $this->direction === self::OUTBOUND && in_array($event, (array) $this->events, true);
    }

    /**
     * IP permitida. La lista es obligatoria: un origen sin IP permitidas no recibe nada, porque MSH-3/MSH-4 los
     * escribe quien manda (revisión de seguridad 2.0, H1). Detrás de un túnel TLS local todo llega de una IP de
     * loopback: ver docs/HL7.md, «Túnel TLS con certificado de cliente».
     */
    public function allowsIp(?string $ip): bool
    {
        $list = $this->ipList();
        if ($list === [] || $ip === null || $ip === '') {
            return false;
        }

        return \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, $list);
    }

    /** @return list<string> */
    public function ipList(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->allowed_ips))));
    }

    /** ¿Alguna IP de algún origen de entrada activo admite esta conexión? (filtro del oyente MLLP al aceptar) */
    public static function anyInboundAllows(?string $ip): bool
    {
        return self::where('direction', self::INBOUND)->where('enabled', true)->get()
            ->contains(fn (self $e) => $e->allowsIp($ip));
    }
}
