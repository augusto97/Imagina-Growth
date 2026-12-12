<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;

/**
 * Lo que necesita un número para recibir llamadas, **en palabras** (0.35.0, docs/diseno/llamadas-whatsapp.md §2 y §3.1):
 *
 * - `limit`: Meta pide un límite de al menos **2.000** destinatarios al día (`messaging_limit_tier`). Un número nuevo
 *   (250) todavía no puede.
 * - `hours`: el negocio tiene horario de atención (las llamadas solo entran en ese horario).
 * - `restricted`: Meta no bloqueó las llamadas del número (`restrictions_list` de los ajustes).
 * - `sip`: el número no tiene SIP encendido (con SIP no llegan los webhooks ni funciona la API de llamadas).
 * - `webhook`: el campo `calls` del webhook de la app de Meta; desde aquí no se puede revisar, solo se recuerda
 *   (`unknown`, no bloquea).
 *
 * Estados: `ok`, `missing` (bloquea activar) y `unknown` (no se sabe; no bloquea, Meta dirá).
 */
final class CallingRequirements
{
    /** El límite diario de destinatarios que pide Meta para las llamadas. */
    public const MIN_LIMIT = 2000;

    /**
     * Cuántas personas al día según el nivel de Meta (`TIER_250`, `TIER_2K`, `TIER_100K`, `TIER_UNLIMITED`), o null.
     */
    public static function limitOf(?string $tier): ?int
    {
        $tier = strtoupper(trim((string) $tier));
        if ($tier === '') {
            return null;
        }
        if (str_contains($tier, 'UNLIMITED')) {
            return PHP_INT_MAX;
        }
        if (preg_match('/(\d+)\s*(K)?$/', $tier, $m) !== 1) {
            return null;
        }

        return (int) $m[1] * (($m[2] ?? '') === 'K' ? 1000 : 1);
    }

    /**
     * @param  array{calling: array<string, mixed>, restrictions: list<array{type: string, reason: string|null, expiration: string|null}>}|null  $meta  lo que Meta tiene del número, o null si no se pudo leer
     * @return list<array{key: string, state: string, text: string}>
     */
    public static function check(Workspace $workspace, ChannelAccount $account, ?array $meta): array
    {
        $out = [];
        $limit = self::limitOf($account->messaging_limit_tier);
        $out[] = match (true) {
            $limit === null => ['key' => 'limit', 'state' => 'unknown', 'text' => __('Todavía no sabemos a cuántas personas al día puede escribirles tu número. Las llamadas necesitan al menos :min.', ['min' => number_format(self::MIN_LIMIT, 0, ',', '.')])],
            $limit < self::MIN_LIMIT => ['key' => 'limit', 'state' => 'missing', 'text' => __('Tu número todavía puede escribirles a :n personas al día; las llamadas necesitan :min. Meta lo sube solo cuando el número envía mensajes con buena calidad.', ['n' => number_format($limit, 0, ',', '.'), 'min' => number_format(self::MIN_LIMIT, 0, ',', '.')])],
            default => ['key' => 'limit', 'state' => 'ok', 'text' => __('Tu número puede escribirles a :min personas al día o más.', ['min' => number_format(self::MIN_LIMIT, 0, ',', '.')])],
        };
        $out[] = BusinessHours::openDays(BusinessHours::orDefault($workspace)) === []
            ? ['key' => 'hours', 'state' => 'missing', 'text' => __('Tu negocio no tiene horario de atención. Las llamadas solo entran en ese horario: agrégalo en Configuración → Tu negocio.')]
            : ['key' => 'hours', 'state' => 'ok', 'text' => __('Las llamadas entran en tu horario: :hours.', ['hours' => BusinessHours::describe(BusinessHours::orDefault($workspace))])];
        if ($meta !== null) {
            // Las restricciones de los ajustes del número son de llamadas (p. ej. demasiadas llamadas rechazadas).
            $blocked = $meta['restrictions'];
            if ($blocked !== []) {
                $first = $blocked[0];
                $until = $first['expiration'] !== null && is_numeric($first['expiration'])
                    ? CarbonImmutable::createFromTimestamp((int) $first['expiration'])->setTimezone(BusinessHours::timezone($workspace))->format('d/m/Y H:i') : null;
                $out[] = ['key' => 'restricted', 'state' => 'missing', 'text' => $until !== null
                    ? __('Meta bloqueó las llamadas de este número hasta el :until. Motivo: :reason', ['until' => $until, 'reason' => $first['reason'] ?? __('sin detalle')])
                    : __('Meta bloqueó las llamadas de este número. Motivo: :reason', ['reason' => $first['reason'] ?? __('sin detalle')])];
            }
            $sip = $meta['calling']['sip']['status'] ?? null;
            if (is_string($sip) && strtoupper($sip) === 'ENABLED') {
                $out[] = ['key' => 'sip', 'state' => 'missing', 'text' => __('El número tiene las llamadas por SIP encendidas en Meta; así no llegan a la bandeja. Apágalas en Meta para contestar desde aquí.')];
            }
        }
        $out[] = ['key' => 'webhook', 'state' => 'unknown', 'text' => __('Quien administra la plataforma debe suscribir el campo «calls» en el webhook de la app de Meta.')];

        return $out;
    }

    /** @param  list<array{key: string, state: string, text: string}>  $requirements */
    public static function ready(array $requirements): bool
    {
        return array_filter($requirements, fn (array $r) => $r['state'] === 'missing') === [];
    }
}
