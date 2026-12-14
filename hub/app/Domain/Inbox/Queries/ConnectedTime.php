<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Horas conectadas de cada persona en la bandeja (0.47.0, `inbox_presence_sessions`, `InboxPresence`): la suma de lo que
 * cada tramo «Disponible» se cruza con la ventana. Un tramo abierto cuenta hasta su último latido (si se cortó sin
 * avisar, no suma el tiempo después).
 */
final class ConnectedTime
{
    /**
     * @param  list<string>  $userIds  IDs internos
     * @return array<string, int> segundos por persona
     */
    public static function byUser(string $workspaceId, array $userIds, CarbonInterface $from, CarbonInterface $to): array
    {
        if ($userIds === []) {
            return [];
        }
        $out = [];
        $rows = DB::table('inbox_presence_sessions')->where('workspace_id', $workspaceId)->whereIn('user_id', $userIds)
            ->where('started_at', '<', $to)->where('last_seen_at', '>', $from)
            ->get(['user_id', 'started_at', 'last_seen_at', 'ended_at']);
        foreach ($rows as $r) {
            $start = Carbon::parse((string) $r->started_at);
            $end = Carbon::parse((string) ($r->ended_at ?? $r->last_seen_at));
            $start = $start->lessThan($from) ? Carbon::instance($from) : $start;
            $end = $end->greaterThan($to) ? Carbon::instance($to) : $end;
            if ($end->greaterThan($start)) {
                $user = (string) $r->user_id;
                $out[$user] = ($out[$user] ?? 0) + (int) $start->diffInSeconds($end, true);
            }
        }

        return $out;
    }
}
