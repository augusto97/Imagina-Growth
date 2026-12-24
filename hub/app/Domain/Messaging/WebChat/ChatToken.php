<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Sites\Models\Site;
use Carbon\CarbonImmutable;

/**
 * El `chat_token` del chat de la web (docs/diseno/chat-web.md §4.1): lo emite el hub con el primer mensaje y es lo único
 * que deja leer los mensajes de una conversación. `base64url(JSON)` "." `hex(HMAC-SHA256)` con una clave derivada de la
 * del hub y del sitio (un token de un sitio no sirve en otro). Payload `{cnv, site, aid, exp}`; vence a los 30 días sin
 * uso y se renueva con cada mensaje del visitante. Con `chk` (0.90.0): el navegador donde la persona comprobó quién es
 * (`wcc_…`); lo que abre lo decide `Verify\ChatPass`.
 */
final class ChatToken
{
    public const TTL_DAYS = 30;

    /** @return string el token para la conversación (ID público `cnv_…`) */
    public static function issue(Site $site, string $conversationPublicId, ?string $anonymousId, ?int $now = null, ?string $check = null): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode([
            'cnv' => $conversationPublicId,
            'site' => $site->publicId(),
            'aid' => $anonymousId,
            'exp' => ($now ?? CarbonImmutable::now()->getTimestamp()) + self::TTL_DAYS * 86400,
        ] + ($check !== null ? ['chk' => $check] : []))), '+/', '-_'), '=');

        return $payload.'.'.hash_hmac('sha256', $payload, self::key($site));
    }

    /**
     * @return array{cnv: string, site: string, aid: string|null, exp: int, chk: string|null}|null el payload si la firma, el
     *                                                                                             sitio y el vencimiento son válidos
     */
    public static function verify(Site $site, mixed $token, ?int $now = null): ?array
    {
        if (! is_string($token) || strlen($token) > 1024 || preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/', $token, $m) !== 1) {
            return null;
        }
        if (! hash_equals(hash_hmac('sha256', $m[1], self::key($site)), $m[2])) {
            return null;
        }
        $json = base64_decode(strtr($m[1], '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (! is_array($data) || ($data['site'] ?? null) !== $site->publicId() || ! is_string($data['cnv'] ?? null)
            || ! is_int($data['exp'] ?? null) || $data['exp'] < ($now ?? CarbonImmutable::now()->getTimestamp())) {
            return null;
        }

        return ['cnv' => $data['cnv'], 'site' => $data['site'], 'aid' => is_string($data['aid'] ?? null) ? $data['aid'] : null, 'exp' => $data['exp'],
            'chk' => is_string($data['chk'] ?? null) ? $data['chk'] : null];
    }

    /** Clave del sitio derivada de la del hub: rotar la clave del hub invalida los chats abiertos (empiezan de nuevo). */
    private static function key(Site $site): string
    {
        return hash_hmac('sha256', 'igr-webchat:'.$site->id, (string) config('app.key'));
    }
}
