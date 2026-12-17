<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

/**
 * La firma de los avisos de Imagina Base (0.65.1, `webhooks-eventos.md` §4 de la guía de integraciones de Base):
 * `X-Webhook-Signature: t=<segundos unix>,v1=<hex>` con `v1 = HMAC-SHA256(clave = el secreto completo "whsec_…",
 * mensaje = "<t>.<cuerpo crudo>")`. Se compara en tiempo constante y se rechaza una `t` de más de 5 minutos.
 *
 * Lee la cabecera por partes (`t` y `v1` en cualquier orden, con espacios y otras partes que Base sume después) y acepta
 * más de un `v1` (al rotar el secreto). Vector comprobable de Base: secreto `whsec_ejemplo`, `t = 1767225600`, cuerpo
 * `{"id":"evt_1","event":"record.created"}` → `115bde51…bf6cb16d` (prueba en `ImaginaBaseSyncTest`).
 */
final class BaseSignature
{
    public const TOLERANCE = 300;

    public static function valid(string $rawBody, string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '') {
            return false;
        }
        $t = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $key = strtolower(trim($key));
            $value = strtolower(trim($value));
            if ($key === 't' && preg_match('/\A\d{1,12}\z/', $value) === 1) {
                $t = $value;
            } elseif ($key === 'v1' && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1) {
                $signatures[] = $value;
            }
        }
        if ($t === null || $signatures === [] || abs(($now ?? time()) - (int) $t) > self::TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha256', $t.'.'.$rawBody, $secret);
        $ok = false;
        foreach ($signatures as $signature) {
            $ok = hash_equals($expected, $signature) || $ok; // sin cortar: el mismo tiempo con una o con otra
        }

        return $ok;
    }

    /** La cabecera que mandaría Base (para las pruebas). */
    public static function sign(string $rawBody, string $secret, ?int $at = null): string
    {
        $t = (string) ($at ?? time());

        return 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$rawBody, $secret);
    }
}
