<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Lo que el hub sabe del visitante del chat de la web mientras está en la página (docs/diseno/chat-web.md §3.3):
 *
 * - `seen`: la última consulta del navegador, con la URL sin parámetros y el título de la página (7 días), y si tiene la
 *   conexión abierta (0.72.0): entonces consulta cada minuto y sigue «en línea» entre una y otra. `key` es la huella de la
 *   dirección completa (`ProductPage::key`, 0.95.0), para saber qué producto mira sin guardar lo que llevaba la consulta.
 * - `typing`: «escribiendo…» mientras el agente prepara la respuesta (20 s o hasta que sale).
 * - `source`: el canal por el que llegó el visitante, calculado una vez por conversación.
 *
 * Todo en la caché con el prefijo `ws:{id}:` (hub/CLAUDE.md): nada de esto se guarda en la base.
 */
final class WebChatPresence
{
    /** En línea: consultó hace menos de esto (segundos). */
    public const ONLINE_SECONDS = 30;

    /** Con la conexión abierta (`live`), que consulta cada minuto. */
    public const ONLINE_LIVE_SECONDS = 90;

    public const TYPING_SECONDS = 20;

    private const SEEN_TTL = 604800;

    public static function seen(string $workspaceId, string $conversationId, ?string $url, ?string $title, ?string $type = null, ?string $productId = null, bool $live = false, ?string $key = null): void
    {
        $before = self::lastSeen($workspaceId, $conversationId)['page'] ?? null;
        $page = $url !== null && $url !== '' ? ['url' => $url, 'title' => $title, 'type' => $type, 'product_id' => $productId, 'key' => $key] : $before;
        if ($page !== null && $before !== null && $type === null && $productId === null && $before['url'] === $page['url'] && $before['key'] === $page['key']) {
            // La consulta de cada rato no dice qué producto es: en la misma página sigue valiendo lo que dijo con el mensaje (0.95.0).
            $page = ['type' => $before['type'], 'product_id' => $before['product_id']] + $page;
        }
        Cache::put(self::key($workspaceId, 'seen', $conversationId), ['at' => CarbonImmutable::now()->getTimestamp(), 'page' => $page] + ($live ? ['live' => true] : []), self::SEEN_TTL);
    }

    /** ¿El navegador tiene la conexión abierta y sigue ahí? (0.72.0) */
    public static function isLive(string $workspaceId, string $conversationId): bool
    {
        $seen = self::lastSeen($workspaceId, $conversationId);

        return $seen !== null && $seen['live'] && $seen['at'] > CarbonImmutable::now()->getTimestamp() - self::ONLINE_LIVE_SECONDS;
    }

    /** @return array{at: int, live: bool, page: array{url: string, title: string|null, type: string|null, product_id: string|null, key: string|null}|null}|null */
    public static function lastSeen(string $workspaceId, string $conversationId): ?array
    {
        $value = Cache::get(self::key($workspaceId, 'seen', $conversationId));
        if (! is_array($value) || ! is_int($value['at'] ?? null)) {
            return null;
        }
        $page = $value['page'] ?? null;

        return ['at' => $value['at'], 'live' => ($value['live'] ?? null) === true, 'page' => is_array($page) && is_string($page['url'] ?? null) ? [
            'url' => $page['url'],
            'title' => is_string($page['title'] ?? null) ? $page['title'] : null,
            'type' => is_string($page['type'] ?? null) ? $page['type'] : null,
            'product_id' => is_string($page['product_id'] ?? null) ? $page['product_id'] : null,
            'key' => is_string($page['key'] ?? null) ? $page['key'] : null,
        ] : null];
    }

    public static function typing(string $workspaceId, string $conversationId): void
    {
        Cache::put(self::key($workspaceId, 'typing', $conversationId), true, self::TYPING_SECONDS);
        WebChatPulse::touch($workspaceId, $conversationId);
    }

    public static function stopTyping(string $workspaceId, string $conversationId): void
    {
        Cache::forget(self::key($workspaceId, 'typing', $conversationId));
    }

    public static function isTyping(string $workspaceId, string $conversationId): bool
    {
        return Cache::get(self::key($workspaceId, 'typing', $conversationId)) === true;
    }

    public static function source(string $workspaceId, string $conversationId): ?string
    {
        $value = Cache::get(self::key($workspaceId, 'source', $conversationId));

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** `''` guarda que ya se buscó y no hubo canal: no se vuelve a consultar. */
    public static function rememberSource(string $workspaceId, string $conversationId, string $label): void
    {
        Cache::put(self::key($workspaceId, 'source', $conversationId), $label, 2592000);
    }

    public static function sourceKnown(string $workspaceId, string $conversationId): bool
    {
        return Cache::has(self::key($workspaceId, 'source', $conversationId));
    }

    /**
     * Lo que la bandeja muestra del visitante (§3.6).
     *
     * @return array{online: bool, last_seen_at: string|null, page: array{url: string, title: string|null}|null, source: string|null}
     */
    public static function visitor(string $workspaceId, string $conversationId): array
    {
        $seen = self::lastSeen($workspaceId, $conversationId);
        $at = $seen !== null ? CarbonImmutable::createFromTimestamp($seen['at']) : null;

        return [
            'online' => $at !== null && $at->greaterThan(CarbonImmutable::now()->subSeconds($seen['live'] ? self::ONLINE_LIVE_SECONDS : self::ONLINE_SECONDS)),
            'last_seen_at' => $at?->toIso8601String(),
            'page' => $seen !== null && $seen['page'] !== null ? ['url' => $seen['page']['url'], 'title' => $seen['page']['title']] : null,
            'source' => self::source($workspaceId, $conversationId),
        ];
    }

    private static function key(string $workspaceId, string $what, string $conversationId): string
    {
        return "ws:{$workspaceId}:webchat:{$what}:{$conversationId}";
    }
}
