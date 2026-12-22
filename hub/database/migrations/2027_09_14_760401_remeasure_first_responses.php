<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * La primera respuesta de una persona se cuenta desde que el cliente empezó a esperarla (0.76.0, `ResponseClock`, modulos.md
 * M11), no desde que se abrió el chat. Las que ya estaban en los últimos 90 días (lo máximo que muestran las métricas) de
 * chats donde la IA respondió o pasó el chat antes se vuelven a medir con la misma regla: desde el traspaso o desde el
 * primer mensaje del cliente que la IA no contestó. Si nadie esperaba, quedan sin tiempo.
 *
 * Lo de antes queda en `data.old_seconds`, para volver atrás. Se recorre por espacio de trabajo (índice `(workspace_id,
 * kind, created_at)`) y solo se tocan los chats donde la IA escribió primero.
 */
return new class extends Migration
{
    private const DAYS = 90;

    private const CHUNK = 500;

    public function up(): void
    {
        $from = now()->subDays(self::DAYS);
        foreach (DB::table('workspaces')->orderBy('id')->pluck('id') as $workspaceId) {
            DB::table('conversation_events as e')->where('e.workspace_id', $workspaceId)->where('e.kind', 'first_response')->where('e.created_at', '>=', $from)
                ->whereNotIn('e.actor', ['ai', 'auto', 'system'])->whereRaw("JSON_VALUE(e.data, '$.old_seconds') IS NULL")
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('conversation_events as b')->whereColumn('b.conversation_id', 'e.conversation_id')
                    ->whereColumn('b.created_at', '<=', 'e.created_at')
                    ->whereRaw("b.created_at >= e.created_at - INTERVAL CAST(JSON_VALUE(e.data, '$.seconds') AS UNSIGNED) SECOND")
                    ->where(fn ($q) => $q->where('b.kind', 'handoff')->orWhere(fn ($q) => $q->where('b.kind', 'message')->where('b.actor', 'ai'))))
                ->select(['e.id', 'e.workspace_id', 'e.conversation_id', 'e.data', 'e.created_at'])
                ->chunkById(self::CHUNK, function ($events): void {
                    foreach ($events as $event) {
                        $this->remeasure($event);
                    }
                }, 'e.id', 'id');
        }
    }

    private function remeasure(stdClass $event): void
    {
        $data = (array) json_decode((string) $event->data, true);
        $old = (int) ($data['seconds'] ?? 0);
        $at = CarbonImmutable::parse((string) $event->created_at);
        // Antes se contaba desde que se abrió el chat: de ahí sale cuándo empezó el ciclo.
        $before = DB::table('conversation_events')->where('conversation_id', $event->conversation_id)->where('id', '<', $event->id)
            ->where('created_at', '>=', $at->subSeconds($old))
            ->where(fn ($q) => $q->where('kind', 'handoff')->orWhere(fn ($q) => $q->where('kind', 'message')->where('actor', 'ai')))
            ->orderBy('id')->get(['kind', 'created_at']);
        if ($before->isEmpty()) {
            return;
        }
        $lastAi = $before->where('kind', 'message')->last()?->created_at;
        $since = array_filter([
            $before->firstWhere('kind', 'handoff')?->created_at,
            DB::table('messages')->where('workspace_id', $event->workspace_id)->where('conversation_id', $event->conversation_id)
                ->where('direction', 'in')->where('created_at', '<=', $at)->where('created_at', $lastAi !== null ? '>' : '>=', $lastAi ?? $at->subSeconds($old))->min('created_at'),
        ]);
        $seconds = $since !== [] ? max(0, (int) CarbonImmutable::parse((string) min($since))->diffInSeconds($at, false)) : null;
        if ($seconds === $old) {
            return;
        }
        $this->save($event, $old, $seconds, array_filter(['seconds' => $seconds, 'old_seconds' => $old], fn ($v) => $v !== null));
    }

    /** @param  array<string, mixed>  $data */
    private function save(stdClass $event, ?int $from, ?int $to, array $data): void
    {
        DB::table('conversation_events')->where('id', $event->id)->update(['data' => json_encode($data)]);
        // El chat lleva la de su ciclo en curso: solo si sigue siendo ese (uno nuevo se abrió después de esta respuesta).
        DB::table('conversations')->where('id', $event->conversation_id)->where('opened_at', '<=', $event->created_at)
            ->where(fn ($q) => $from === null ? $q->whereNull('first_response_seconds') : $q->where('first_response_seconds', $from))
            ->update(['first_response_seconds' => $to]);
    }

    public function down(): void
    {
        foreach (DB::table('workspaces')->orderBy('id')->pluck('id') as $workspaceId) {
            DB::table('conversation_events')->where('workspace_id', $workspaceId)->where('kind', 'first_response')
                ->whereRaw("JSON_VALUE(data, '$.old_seconds') IS NOT NULL")
                ->chunkById(self::CHUNK, function ($events): void {
                    foreach ($events as $event) {
                        $data = (array) json_decode((string) $event->data, true);
                        $old = (int) $data['old_seconds'];
                        $this->save($event, isset($data['seconds']) ? (int) $data['seconds'] : null, $old, ['seconds' => $old]);
                    }
                });
        }
    }
};
