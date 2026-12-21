<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Sites\Models\Site;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Consultar el chat de la web sin tocar la base cuando no pasó nada (0.72.0, docs/diseno/chat-web.md §9). Un visitante con
 * el chat abierto pregunta cada pocos segundos y casi siempre la respuesta es la misma:
 *
 * - Cada conversación con un navegador mirando tiene una marca (`rev`) que cambia cuando algo suyo cambia: un mensaje, su
 *   estado, «escribiendo», quién atiende o el cierre (`touch`, desde los modelos).
 * - La última respuesta sin mensajes nuevos se guarda (`idle`) con la marca de ese momento. Si la marca, el cursor y el
 *   chat a la vista son los mismos, se devuelve esa: el sitio, el permiso y la conversación ya se revisaron.
 *
 * Sirve igual para los plugins de antes. Lo guardado dura `IDLE_SECONDS`: un cambio que no pase por los modelos se ve
 * entonces. La marca solo existe mientras alguien mira, así que las demás conversaciones no escriben nada.
 */
final class WebChatPulse
{
    public const IDLE_SECONDS = 60;

    private const REV_TTL = 7200;

    /** Lo de la conversación que cambia lo que ve el visitante. */
    private const WATCHED = ['status', 'assignee_id', 'ai_mode', 'ai_hold', 'resolved_at'];

    /** La marca de ahora; la crea si nadie miraba. Se lee antes que la base: un cambio posterior la hace distinta. */
    public static function rev(string $workspaceId, string $conversationId): string
    {
        $key = self::revKey($workspaceId, $conversationId);
        $rev = Cache::get($key);
        if (! is_string($rev)) {
            $rev = Str::random(12);
            Cache::add($key, $rev, self::REV_TTL);
            $rev = (string) Cache::get($key, $rev);
        }

        return $rev;
    }

    /** Algo cambió para el visitante: la marca es otra y, si tiene la conexión abierta, se le avisa. */
    public static function touch(string $workspaceId, string $conversationId): void
    {
        $key = self::revKey($workspaceId, $conversationId);
        if (Cache::get($key) === null) {
            return;
        }
        Cache::put($key, Str::random(12), self::REV_TTL);
        if (WebChatPresence::isLive($workspaceId, $conversationId)) {
            WebChatLive::notify(PrefixedId::encode(Conversation::ID_PREFIX, $conversationId));
        }
    }

    public static function messageSaved(Message $message): void
    {
        $id = $message->conversation_id ?? ($message->source_type === 'inbox' ? $message->source_id : null);
        if ($message->channel !== Channel::Web || $id === null || ! ($message->wasRecentlyCreated || $message->wasChanged(['status', 'conversation_id', 'payload']))) {
            return;
        }
        $workspaceId = $message->workspace_id;
        DB::afterCommit(fn () => self::touch($workspaceId, $id));
    }

    public static function conversationSaved(Conversation $conversation): void
    {
        if ($conversation->wasRecentlyCreated || ! $conversation->wasChanged(self::WATCHED)) {
            return;
        }
        [$workspaceId, $id] = [$conversation->workspace_id, $conversation->id];
        DB::afterCommit(fn () => self::touch($workspaceId, $id));
    }

    /**
     * Guarda una respuesta sin mensajes nuevos para la próxima consulta igual (`$ask`: el cursor y las opciones de la
     * consulta).
     *
     * @param  array{exp: int, aid: string|null}  $token
     * @param  array<string, mixed>  $body
     */
    public static function remember(Site $site, string $rawToken, array $token, Conversation $conversation, string $rev, string $ask, array $body): void
    {
        Cache::put(self::idleKey((string) $site->public_key, $rawToken), [
            'ws' => $conversation->workspace_id, 'cnv' => $conversation->id, 'rev' => $rev, 'ask' => $ask, 'body' => $body,
            'exp' => $token['exp'], 'aid' => $token['aid'], 'domains' => array_values((array) ($site->domains ?? [])),
        ], self::IDLE_SECONDS);
    }

    /**
     * La respuesta guardada, si la consulta es la misma y desde entonces no cambió nada.
     *
     * @return array{ws: string, cnv: string, rev: string, ask: string, body: array<string, mixed>, exp: int, aid: string|null, domains: list<string>}|null
     */
    public static function recall(string $publicKey, mixed $rawToken, string $ask): ?array
    {
        if (! is_string($rawToken) || $rawToken === '' || strlen($rawToken) > 1024) {
            return null;
        }
        /** @var array{ws: string, cnv: string, rev: string, ask: string, body: array<string, mixed>, exp: int, aid: string|null, domains: list<string>}|null $idle */
        $idle = Cache::get(self::idleKey($publicKey, $rawToken));
        if (! is_array($idle) || $idle['ask'] !== $ask || $idle['exp'] < CarbonImmutable::now()->getTimestamp()) {
            return null;
        }

        return Cache::get(self::revKey($idle['ws'], $idle['cnv'])) === $idle['rev'] ? $idle : null;
    }

    private static function revKey(string $workspaceId, string $conversationId): string
    {
        return "ws:{$workspaceId}:webchat:rev:{$conversationId}";
    }

    /** Por la clave del sitio y el permiso completos (con hash): solo quien ya consultó con ellos la encuentra. */
    private static function idleKey(string $publicKey, string $rawToken): string
    {
        return 'igr-webchat-idle:'.hash('sha256', $publicKey.'|'.$rawToken);
    }
}
