<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Sites\Models\Site;
use App\Support\Net\FormStamp;
use App\Support\Net\PublicLimit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Los topes del chat de la web (0.67.0, auditoría B2): un robot con la clave pública del HTML no puede llenar la bandeja
 * ni gastar la IA del negocio. Todo sale de `config('igr-public.webchat')`.
 *
 * - Mensajes del visitante por red (IPv6 por su /64) en cada sitio al minuto, a la hora y al día (por sitio: con CGNAT
 *   muchas personas comparten una IPv4); por conversación al minuto y a la hora (además de `WebChat::DAILY_MAX`); y del
 *   sitio al minuto. Pasarlos responde 429.
 * - Conversaciones nuevas por red y sitio al día: 429, con un sello para seguir si una persona lo confirma con un toque.
 * - Conversaciones nuevas del sitio por hora y por día: pasarlas no bloquea a nadie (una persona real sigue escribiendo),
 *   pero el chat entra sin IA y sin avisos push al equipo (`quiet`).
 * - Respuestas de la IA por conversación y por sitio al día: un tope propio del chat de la web, aparte del tope mensual de
 *   IA del negocio, para que un robot no deje sin IA a los clientes de WhatsApp. Pasado, el mensaje entra sin IA.
 */
final class WebChatGuard
{
    /** Segundos entre que se pide la confirmación y el toque: un programa contesta al instante. */
    private const HUMAN_MIN_SECONDS = 1;

    /** Mensajes por red, navegador y sitio, antes de tocar la conversación. Segundos de espera o null. */
    public static function message(string $network, Site $site, ?string $anonymousId): ?int
    {
        $c = (array) config('igr-public.webchat');

        return PublicLimit::attempt([
            ['pub:chat-send:m:'.$site->id.':'.$network, (int) ($c['messages_per_network_per_minute'] ?? 20), 60],
            ['pub:chat-send:h:'.$site->id.':'.$network, (int) ($c['messages_per_network_per_hour'] ?? 300), 3600],
            ['pub:chat-send:d:'.$site->id.':'.$network, (int) ($c['messages_per_network_per_day'] ?? 1000), 86400],
            ['pub:chat-send:site:'.$site->id, (int) ($c['messages_per_site_per_minute'] ?? 600), 60],
            ...($anonymousId !== null && $anonymousId !== '' ? [[PublicLimit::hashed('chat-send-aid', $anonymousId), 8, 60]] : []),
        ]);
    }

    /** Mensajes de una conversación que ya existe, al minuto y a la hora. */
    public static function conversation(string $conversationId): ?int
    {
        $c = (array) config('igr-public.webchat');

        return PublicLimit::attempt([
            ['pub:chat-cnv:m:'.$conversationId, (int) ($c['messages_per_conversation_per_minute'] ?? 12), 60],
            ['pub:chat-cnv:h:'.$conversationId, (int) ($c['messages_per_conversation_per_hour'] ?? 120), 3600],
        ]);
    }

    /**
     * Una conversación nueva desde esta red en este sitio: segundos de espera o null (y la cuenta). Los operadores móviles y
     * las oficinas comparten la dirección de red (0.84.0, S17): pasado el tope no se le cierra a nadie hasta mañana. Quien
     * confirma con un toque que es una persona (`$human`, el sello de `challenge`) entra, con su propio tope.
     */
    public static function newConversation(string $network, Site $site, mixed $human = null): ?int
    {
        $wait = PublicLimit::attempt([
            ['pub:chat-new:'.$site->id.':'.$network, (int) config('igr-public.webchat.new_per_network_per_day', 100), 86400],
        ]);
        $age = $wait === null ? null : FormStamp::age(self::humanScope($network, $site), $human);
        if ($age === null || $age < self::HUMAN_MIN_SECONDS || ! Cache::add('pub:chat-human:'.sha1((string) $human), 1, FormStamp::MAX_HOURS * 3600)) {
            return $wait;
        }

        return PublicLimit::attempt([self::verified($network, $site)]);
    }

    /** El sello para «Soy una persona» cuando la red se pasó del tope, o null si ya tampoco sirve confirmar. */
    public static function challenge(string $network, Site $site): ?string
    {
        [$key, $max] = self::verified($network, $site);

        return PublicLimit::blocked($key, $max) === null ? FormStamp::issue(self::humanScope($network, $site)) : null;
    }

    /** @return array{0: string, 1: int, 2: int} */
    private static function verified(string $network, Site $site): array
    {
        return ['pub:chat-new-ok:'.$site->id.':'.$network, (int) config('igr-public.webchat.verified_per_network_per_day', 300), 86400];
    }

    private static function humanScope(string $network, Site $site): string
    {
        return 'web-chat:'.$site->id.':'.$network;
    }

    /**
     * ¿El sitio ya recibió más conversaciones nuevas de lo normal en la hora o en el día? Cuenta esta. Pasado el tope, la
     * conversación entra igual, sin IA ni avisos push (`quiet`).
     */
    public static function siteFlooded(Site $site): bool
    {
        $c = (array) config('igr-public.webchat');
        $limits = [
            ['pub:chat-new-site:h:'.$site->id, (int) ($c['new_per_site_per_hour'] ?? 60), 3600],
            ['pub:chat-new-site:d:'.$site->id, (int) ($c['new_per_site_per_day'] ?? 300), 86400],
        ];
        $flooded = false;
        foreach ($limits as [$key, $max, $decay]) {
            $flooded = $flooded || ($max > 0 && RateLimiter::tooManyAttempts($key, $max));
            RateLimiter::hit($key, $decay);
        }

        return $flooded;
    }

    /**
     * ¿La IA puede atender este mensaje? Cuenta una respuesta de la conversación (por la cuenta del canal y el contacto, que
     * es una sola conversación) y del sitio en el día. false: el mensaje entra sin IA y lo atiende el equipo.
     */
    public static function aiTurn(Site $site, string $accountId, string $contactId): bool
    {
        $c = (array) config('igr-public.webchat');

        return PublicLimit::attempt([
            ['pub:chat-ai:cnv:'.$accountId.':'.$contactId, (int) ($c['ai_turns_per_conversation_per_day'] ?? 40), 86400],
            ['pub:chat-ai:site:'.$site->id, (int) ($c['ai_turns_per_site_per_day'] ?? 500), 86400],
        ]) === null;
    }
}
