<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Quién está atendiendo la bandeja: la SPA avisa cada minuto mientras la persona
 * está «disponible» y la marca vence a los 2 minutos. La asignación automática
 * solo reparte entre disponibles.
 *
 * Horas conectadas (0.47.0, `inbox_presence_sessions`, `ConnectedTime`): cada latido estira el tramo abierto de la
 * persona (como mucho una escritura cada `WRITE_EVERY` segundos); si pasaron más de `GAP_SECONDS` sin latido (cerró la
 * pestaña, se fue la conexión), ese tramo termina en su último latido y empieza otro. «No disponible» lo termina ya.
 */
final class InboxPresence
{
    private const TTL = 120;

    public const GAP_SECONDS = 180;

    private const WRITE_EVERY = 50;

    public function heartbeat(string $workspaceId, string $userId, bool $available): void
    {
        $key = RedisKey::for($workspaceId, 'inbox:online:'.$userId);
        $available ? Cache::put($key, 1, self::TTL) : Cache::forget($key);
        $this->track($workspaceId, $userId, $available);
    }

    public function isOnline(string $workspaceId, string $userId): bool
    {
        return Cache::has(RedisKey::for($workspaceId, 'inbox:online:'.$userId));
    }

    /** @param list<string> $userIds */
    public function anyOnline(string $workspaceId, array $userIds): bool
    {
        return array_filter(Cache::many(array_map(fn (string $u) => RedisKey::for($workspaceId, 'inbox:online:'.$u), $userIds))) !== [];
    }

    /**
     * Nadie de quienes atienden está «Disponible» y el reparto está prendido (0.84.0): lo que llega se queda sin dueño y se
     * le dice a quien puede remediarlo. Si atiende una sola persona no hay nada que repartir.
     */
    public function nobodyFor(Workspace $workspace, string $viewerId): bool
    {
        if ($workspace->setting('inbox.auto_assign', true) === false) {
            return false;
        }
        $agents = AssignConversation::agents($workspace->id);

        return count($agents) > 1 && in_array($viewerId, $agents, true) && ! $this->anyOnline($workspace->id, $agents);
    }

    private function track(string $workspaceId, string $userId, bool $available): void
    {
        $now = now();
        $open = DB::table('inbox_presence_sessions')->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->whereNull('ended_at')->orderByDesc('id')->first(['id', 'last_seen_at']);
        $lastSeen = $open !== null ? Carbon::parse((string) $open->last_seen_at) : null;
        if ($open !== null && $lastSeen !== null && $lastSeen->lessThan($now->copy()->subSeconds(self::GAP_SECONDS))) {
            // El tramo se cortó: termina en su último latido.
            DB::table('inbox_presence_sessions')->where('id', $open->id)->update(['ended_at' => $lastSeen]);
            $open = null;
        }
        if (! $available) {
            if ($open !== null) {
                DB::table('inbox_presence_sessions')->where('id', $open->id)->update(['last_seen_at' => $now, 'ended_at' => $now]);
            }

            return;
        }
        if ($open === null) {
            DB::table('inbox_presence_sessions')->insert(['workspace_id' => $workspaceId, 'user_id' => $userId, 'started_at' => $now, 'last_seen_at' => $now]);

            return;
        }
        if ($lastSeen !== null && $lastSeen->lessThanOrEqualTo($now->copy()->subSeconds(self::WRITE_EVERY))) {
            DB::table('inbox_presence_sessions')->where('id', $open->id)->update(['last_seen_at' => $now]);
        }
    }
}
