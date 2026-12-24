<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Actions;

use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Support\TeamStatus;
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
 * **Disponible es tener la app abierta y no estar en otro estado** (0.88.0, `Support\TeamStatus`): `online` mira las dos cosas,
 * de todas las personas en una sola consulta, y es la única pregunta que hacen el reparto, las reglas, los equipos, la IA al pasar
 * un chat, las llamadas y «Nadie está disponible». El latido nunca cambia el estado: el celular que quedó abierto no le quita a
 * nadie la pausa que se puso en el computador.
 *
 * Horas conectadas (0.47.0, `inbox_presence_sessions`, `ConnectedTime`): cada latido estira el tramo abierto de la
 * persona (como mucho una escritura cada `WRITE_EVERY` segundos); si pasaron más de `GAP_SECONDS` sin latido (cerró la
 * pestaña, se fue la conexión), ese tramo termina en su último latido y empieza otro. Salir de «Disponible» lo termina ya, sin
 * decir por qué: no queda cuánto duró una pausa (docs/cumplimiento.md §10.10).
 */
final class InboxPresence
{
    private const TTL = 120;

    public const GAP_SECONDS = 180;

    private const WRITE_EVERY = 50;

    public function heartbeat(string $workspaceId, string $userId, bool $available): void
    {
        // En pausa, en el almuerzo o «No disponible», un aparato que todavía no lo sabe no la pone a recibir chats.
        $available = $available && ! TeamStatus::isOut($workspaceId, $userId);
        $key = self::key($workspaceId, $userId);
        $available ? Cache::put($key, 1, self::TTL) : Cache::forget($key);
        $this->track($workspaceId, $userId, $available);
    }

    /** ¿Puede recibir un chat o una llamada ahora? */
    public function isOnline(string $workspaceId, string $userId): bool
    {
        return $this->online($workspaceId, [$userId]) !== [];
    }

    /**
     * De estas personas, las que pueden recibir ahora: con la app abierta y en «Disponible». Una consulta para todas.
     *
     * @param  list<string>  $userIds
     * @return list<string> en el orden en que llegaron
     */
    public function online(string $workspaceId, array $userIds): array
    {
        $open = $this->withAppOpen($workspaceId, $userIds);

        return array_values(array_diff($open, TeamStatus::out($workspaceId, $open)));
    }

    /**
     * En qué anda cada una, para que lo vea el equipo (`InboxStatus`): el estado, a qué hora vuelve y si puede recibir ahora. Quien
     * no ha elegido ninguno está «Disponible» con la app abierta y «No disponible» sin ella, como antes de la 0.88.0. `version` es lo
     * que manda quien administra para no pisar un cambio que no vio (`SetInboxStatus`, `$seen`).
     *
     * @param  list<string>  $userIds
     * @return array<string, array{status: string, back_at: string|null, online: bool, version: string}>
     */
    public function people(string $workspaceId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $open = array_flip($this->withAppOpen($workspaceId, $userIds));
        $rows = InboxStatus::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $out = [];
        foreach ($userIds as $id) {
            $row = $rows->get($id);
            $status = $row !== null ? $row->status : (isset($open[$id]) ? TeamStatus::AVAILABLE : TeamStatus::OFF);
            $out[$id] = [
                'status' => $status,
                'back_at' => $row?->back_at?->toIso8601String(),
                'online' => isset($open[$id]) && $status === TeamStatus::AVAILABLE,
                'version' => TeamStatus::version($row),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $userIds
     * @return list<string>
     */
    private function withAppOpen(string $workspaceId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $marks = Cache::many(array_map(fn (string $u) => self::key($workspaceId, $u), $userIds));

        return array_values(array_filter($userIds, fn (string $u) => ($marks[self::key($workspaceId, $u)] ?? null) !== null));
    }

    private static function key(string $workspaceId, string $userId): string
    {
        return RedisKey::for($workspaceId, 'inbox:online:'.$userId);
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

        return count($agents) > 1 && in_array($viewerId, $agents, true) && $this->online($workspace->id, $agents) === [];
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
