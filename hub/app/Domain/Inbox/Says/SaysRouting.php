<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Inbox\Says\Jobs\DecideHeldChat;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * «Si el cliente dice…» en el reparto de chats (0.93.0, docs/diseno/reglas-y-ritmo.md §3).
 *
 * La regla se mira al llegar el chat, y leer lo que escribió tarda unos segundos: solo si todo lo demás de la regla se cumple y ninguna de
 * arriba lo tomó, el chat queda **sin asignar** ese momento (se ve en la bandeja y el agente contesta igual). Lo decide la lectura al terminar o,
 * si la IA no contesta a tiempo, `DecideHeldChat`: sigue la regla de abajo. Sin IA no se espera nada.
 */
final class SaysRouting
{
    /** El tiempo que tiene la IA para contestar: lo que espera a que termine de escribir y la pregunta. */
    public const SECONDS = 15;

    public function __construct(private readonly SaysReads $reads, private readonly AiAvailability $ai) {}

    /**
     * ¿A esta regla solo le falta saber si lo dijo, y se está leyendo?
     *
     * @param  array<string, string|bool>  $when
     * @param  array{from_ad?: bool, out_of_hours?: bool, said?: list<string>}  $memo
     */
    public function waits(array $when, Conversation $conversation, Workspace $workspace, array &$memo): bool
    {
        $phrase = $when['says'] ?? null;
        if (! is_string($phrase) || ! InboxRouting::matches(array_diff_key($when, ['says' => true]), $conversation, $workspace, $memo) || $this->ai->blocked($workspace->id)) {
            return false;
        }
        $last = Message::query()->where('conversation_id', $conversation->id)->where('direction', 'in')->orderByDesc('id')->first();

        return $last !== null && $this->reads->answer($workspace->id, Burst::around($last), Phrase::key($phrase))['answer'] === SaysReads::PENDING;
    }

    /** Lo deja sin asignar mientras se lee. Con más mensajes seguidos no se alarga: el plazo corre desde el primero. */
    public static function hold(Conversation $conversation, bool $reopened): void
    {
        if (Cache::add(self::key($conversation), ['reopened' => $reopened], self::SECONDS * 4)) {
            DecideHeldChat::dispatch($conversation->workspace_id, $conversation->id)->delay(now()->addSeconds(self::SECONDS))->afterCommit();
        }
    }

    public static function held(Conversation $conversation): bool
    {
        return Cache::has(self::key($conversation));
    }

    /**
     * Quien lo suelta lo reparte: de la lectura y el plazo, solo uno lo logra. Si repartirlo falla, vuelve a quedar esperando y lo hace el otro (o el
     * segundo intento): un tropiezo no deja a un cliente sin nadie que lo atienda.
     *
     * @param  callable(bool): mixed  $assign  recibe si el chat estaba cerrado y la persona volvió a escribir
     * @return bool false si no estaba esperando (o ya lo soltó el otro)
     */
    public static function settle(Conversation $conversation, callable $assign): bool
    {
        $mark = Cache::get(self::key($conversation));
        if (! is_array($mark) || ! Cache::forget(self::key($conversation))) {
            return false;
        }
        try {
            $assign(($mark['reopened'] ?? false) === true);
        } catch (Throwable $e) {
            Cache::put(self::key($conversation), $mark, self::SECONDS * 4);

            throw $e;
        }

        return true;
    }

    private static function key(Conversation $conversation): string
    {
        return RedisKey::for($conversation->workspace_id, 'says:held:'.$conversation->id);
    }
}
