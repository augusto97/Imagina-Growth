<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use App\Domain\Sites\Models\Site;

/**
 * El token de una suscripción de push web (0.57.0, api-connector.md §8.3): lo emite `POST /p/{clave}/push/subscribe` y
 * sirve para pedir un «Avísame» por el navegador (`push_token` en `/watch`) y para darse de baja desde el aviso
 * (`/push/off?t=…`). `base64url(JSON {sps, site})` "." `hex(HMAC-SHA256)` con una clave derivada de la del hub y del sitio
 * (un token de un sitio no sirve en otro). No vence: la suscripción dura lo que dure el permiso del navegador.
 */
final class PushToken
{
    public static function issue(Site $site, string $subscriptionPublicId): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode(['sps' => $subscriptionPublicId, 'site' => $site->publicId()])), '+/', '-_'), '=');

        return $payload.'.'.hash_hmac('sha256', $payload, self::key($site));
    }

    /** El ID público de la suscripción (`sps_…`) si la firma y el sitio son válidos, o null. */
    public static function verify(Site $site, mixed $token): ?string
    {
        if (! is_string($token) || strlen($token) > 512 || preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/', $token, $m) !== 1) {
            return null;
        }
        if (! hash_equals(hash_hmac('sha256', $m[1], self::key($site)), $m[2])) {
            return null;
        }
        $json = base64_decode(strtr($m[1], '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (! is_array($data) || ($data['site'] ?? null) !== $site->publicId() || ! is_string($data['sps'] ?? null)
            || preg_match('/^sps_[0-9A-HJKMNP-TV-Z]{26}$/', $data['sps']) !== 1) {
            return null;
        }

        return $data['sps'];
    }

    /** La dirección de baja que va en cada aviso (`o`): un toque en «No más avisos» la llama con POST. */
    public static function offUrl(Site $site, string $subscriptionPublicId): string
    {
        return rtrim((string) config('igr.urls.ingest'), '/').'/p/'.$site->public_key.'/push/off?t='.self::issue($site, $subscriptionPublicId);
    }

    private static function key(Site $site): string
    {
        return hash_hmac('sha256', 'igr-push:'.$site->id, (string) config('app.key'));
    }
}
