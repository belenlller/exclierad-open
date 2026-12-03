<?php

namespace App\Domain\Ldap;

use App\Models\LdapGroupMapping;
use Illuminate\Support\Collection;

/**
 * Elige el mapeo (rol y unidad) que corresponde a los grupos de una persona.
 *
 * - Un mapeo se compara contra el DN completo del grupo, sin distinguir mayúsculas ni espacios alrededor de
 *   «,» y «=». Un mapeo por nombre solo (de antes de la revisión de seguridad 2.0, I3) ya no se aplica: daba
 *   el rol a cualquier grupo con ese CN en cualquier OU, y quien administra otra OU puede crear uno igual.
 *   La pantalla los señala para corregirlos.
 * - Sin ningún grupo mapeado no hay rol: la persona no entra (no existe un rol «por omisión»).
 * - Con varios: gana la prioridad más baja; a igual prioridad, el rol de MENOR rango, para que nadie
 *   reciba por empate más permisos de los que su grupo da; después, el mapeo más antiguo.
 */
class GroupRoleResolver
{
    /**
     * @param  list<string>  $groupDns
     * @param  Collection<int, LdapGroupMapping>|null  $mappings  null = todos los de la base
     */
    public static function resolve(array $groupDns, ?Collection $mappings = null): ?LdapGroupMapping
    {
        $mappings ??= LdapGroupMapping::query()->get();
        if ($mappings->isEmpty() || $groupDns === []) {
            return null;
        }

        $dns = [];
        foreach ($groupDns as $dn) {
            $dns[self::normalizeDn($dn)] = true;
        }

        return $mappings
            ->filter(fn (LdapGroupMapping $m) => self::isDn((string) $m->group) && isset($dns[self::normalizeDn((string) $m->group)]))
            ->sort(fn (LdapGroupMapping $a, LdapGroupMapping $b) => [$a->priority, $a->role->rank(), $a->id]
                <=> [$b->priority, $b->role->rank(), $b->id])
            ->first();
    }

    public static function normalizeDn(string $dn): string
    {
        $dn = mb_strtolower(trim($dn));

        return (string) preg_replace(['/\s*(?<!\\\\),\s*/', '/\s*=\s*/'], [',', '='], $dn);
    }

    /**
     * ¿Es un DN completo? Al menos dos RDN (separados por comas no escapadas) y cada uno «atributo=valor». Un
     * nombre solo («Administradores») o un RDN suelto («cn=Administradores») no ubican al grupo en el árbol.
     */
    public static function isDn(string $value): bool
    {
        $rdns = preg_split('/(?<!\\\\),/', trim($value)) ?: [];
        if (count($rdns) < 2) {
            return false;
        }
        foreach ($rdns as $rdn) {
            if (! preg_match('/^\s*[A-Za-z][A-Za-z0-9-]*\s*=\s*\S/', $rdn)) {
                return false;
            }
        }

        return true;
    }

    /** «cn=rad-tecnicos,ou=grupos,dc=x» → «rad-tecnicos». Respeta comas escapadas («\,»). */
    public static function firstRdnValue(string $dn): string
    {
        $first = preg_split('/(?<!\\\\),/', trim($dn), 2)[0] ?? '';
        $pos = strpos($first, '=');

        return trim($pos === false ? $first : substr($first, $pos + 1));
    }
}
