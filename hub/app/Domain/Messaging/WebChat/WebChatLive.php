<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * La conexión abierta del chat de la web (0.72.0, docs/diseno/chat-web.md §9): el navegador deja abierto un canal de solo
 * lectura (EventSource) con el hub Mercure que ya trae FrankenPHP en `growth-app`, y el hub le avisa «hay algo nuevo».
 * El aviso no lleva datos: el navegador vuelve a consultar con su `chat_token`. Sin la conexión (plugin de antes, una red
 * que la corta, un FrankenPHP que no la trae) todo sigue por consultas.
 */
final class WebChatLive
{
    /** La dirección pública, en el mismo dominio de `/p/…` (la sirve `growth-app`, infra/config/frankenphp/Caddyfile). */
    public const PATH = '/.well-known/mercure';

    /** El permiso de la dirección dura esto; al vencer, el navegador pide otra con su consulta. */
    public const TTL_SECONDS = 3600;

    /** Si el hub de avisos no responde, no se vuelve a intentar en este tiempo: el chat sigue por consultas. */
    private const DOWN_SECONDS = 60;

    /** Una conversación quieta más de esto no abre la conexión: la abre su próximo mensaje. */
    private const ACTIVE_HOURS = 24;

    public static function enabled(): bool
    {
        return (bool) config('igr-public.webchat.live.enabled', false) && Cache::get('igr-webchat-live:down') !== true;
    }

    /**
     * La dirección con su permiso para una conversación, o null si no aplica (apagado, cerrada o quieta). Va en el mismo
     * dominio por el que consultó el navegador (`$host`) y sin protocolo: toma el de la página.
     */
    public static function url(Conversation $conversation, string $host): ?string
    {
        if (! self::enabled() || $conversation->status === 'closed') {
            return null;
        }
        $last = max($conversation->last_inbound_at?->getTimestamp() ?? 0, $conversation->last_outbound_at?->getTimestamp() ?? 0);
        if ($last < CarbonImmutable::now()->subHours(self::ACTIVE_HOURS)->getTimestamp()) {
            return null;
        }

        return self::link($conversation->publicId(), $host);
    }

    public static function link(string $conversationPublicId, string $host): string
    {
        $topic = self::topic($conversationPublicId);

        return '//'.$host.self::PATH.'?'.http_build_query(['topic' => $topic, 'authorization' => self::token(['subscribe' => [$topic]], self::TTL_SECONDS)], '', '&', PHP_QUERY_RFC3986);
    }

    /** Avisa al navegador que hay algo nuevo en su conversación. Nunca falla: el chat también consulta. */
    public static function notify(string $conversationPublicId): void
    {
        if (! self::enabled()) {
            return;
        }
        try {
            $ok = Http::asForm()->connectTimeout(1)->timeout(2)->withToken(self::token(['publish' => ['*']], 60))
                ->post((string) config('igr-public.webchat.live.url'), ['topic' => self::topic($conversationPublicId), 'private' => 'on', 'data' => '1'])
                ->successful();
        } catch (Throwable) {
            $ok = false;
        }
        if (! $ok) {
            Cache::put('igr-webchat-live:down', true, self::DOWN_SECONDS);
        }
    }

    public static function topic(string $conversationPublicId): string
    {
        return 'urn:igr:chat:'.$conversationPublicId;
    }

    /** La clave que firma los permisos: derivada de la del hub, la misma que calcula `growth-env derive igr-live`. */
    public static function key(): string
    {
        return hash_hmac('sha256', 'igr-live', (string) config('app.key'));
    }

    /** @param  array<string, list<string>>  $claims */
    private static function token(array $claims, int $ttl): string
    {
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $body = $encode('{"alg":"HS256","typ":"JWT"}').'.'.$encode((string) json_encode(['mercure' => $claims, 'exp' => CarbonImmutable::now()->getTimestamp() + $ttl]));

        return $body.'.'.$encode(hash_hmac('sha256', $body, self::key(), true));
    }
}
