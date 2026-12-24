<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Support;

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Messaging\Calls\Realtime\CallSignal;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **A quién le suena** una llamada de WhatsApp (0.35.0, docs/diseno/llamadas-whatsapp.md §3.1):
 *
 * - `eligible()`: las personas del equipo con «Contestar llamadas» (`answerCalls`) y la bandeja (`useInbox`), con la
 *   bandeja abierta y su estado «Disponible» (`InboxPresence::online`: en pausa, en el almuerzo o en reunión no suena) y que
 *   pueden abrir ese chat (`ChatAccess`, 0.88.0: ven todos, es el suyo, espera en la cola de su equipo o las nombraron en él).
 *   Nunca la IA.
 * - `ring()`: manda `call.ringing` por el canal privado de cada una y las anota (`ws:{id}:call:rung:{llamada}`), así
 *   después se les avisa que dejó de sonar.
 * - `stop()`: `call.stopped` a todas las que les sonó, menos a quien la contestó.
 */
final class CallRinging
{
    /** Cuánto se recuerda a quién le sonó (más que lo que puede durar una llamada que suena). */
    private const RUNG_TTL = 600;

    public function __construct(private readonly InboxPresence $presence) {}

    /** @return list<string> IDs de usuario */
    public function eligible(Conversation $conversation): array
    {
        $can = [];
        $some = [];
        foreach (DB::table('workspace_user')->where('workspace_id', $conversation->workspace_id)->get(['user_id', 'role']) as $row) {
            $role = WorkspaceRole::tryFrom((string) $row->role);
            if ($role === null || ! $role->can('answerCalls') || ! $role->can('useInbox')) {
                continue;
            }
            if ($role->can('viewAllContacts')) {
                $can[] = (string) $row->user_id;
            } else {
                $some[] = (string) $row->user_id;
            }
        }
        $can = [...$can, ...ChatAccess::among($conversation, $some)];
        $out = $this->presence->online($conversation->workspace_id, $can);
        sort($out);

        return $out;
    }

    /** ¿Esta persona puede contestar esta llamada (permiso y ver el chat)? No mira si está disponible. */
    public static function canAnswer(WorkspaceRole $role, string $userId, ?Conversation $conversation): bool
    {
        return $conversation !== null && $role->can('answerCalls') && ChatAccess::allows($role, $userId, $conversation);
    }

    /** @param  list<string>  $userIds */
    public function ring(Call $call, array $userIds): void
    {
        $rung = $this->rung($call);
        foreach ($userIds as $user) {
            if (! in_array($user, $rung, true)) {
                $rung[] = $user;
            }
            event(new CallSignal($call->workspace_id, $user, 'call.ringing', $call->id, $call->conversation_id, $call->status));
        }
        Cache::put($this->key($call), $rung, self::RUNG_TTL);
    }

    /** @return list<string> */
    public function rung(Call $call): array
    {
        $value = Cache::get($this->key($call));

        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }

    /** Deja de sonarle a todas las que les sonó, menos a `$except` (quien contestó). */
    public function stop(Call $call, ?string $except = null): void
    {
        foreach ($this->rung($call) as $user) {
            if ($user !== $except) {
                event(new CallSignal($call->workspace_id, $user, 'call.stopped', $call->id, $call->conversation_id, $call->status));
            }
        }
    }

    private function key(Call $call): string
    {
        return RedisKey::for($call->workspace_id, 'call:rung:'.$call->id);
    }
}
