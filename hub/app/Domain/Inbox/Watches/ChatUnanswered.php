<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Watches;

use App\Domain\Flows\Graph\Durations;
use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Support\ServiceLevel;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Nadie de tu equipo contesta un chat (0.93.0). Es exactamente «Necesitan a una persona» de la bandeja, con su mismo reloj
 * (`WaitingChats`): lo que la automatización toca es lo que se ve en esa lista. Los que la IA atiende sola no cuentan; los que pasó a una
 * persona, sí, desde que los pasó. A quien le están contestando en este instante (el mensaje todavía se puede deshacer, 0.88.0), tampoco.
 */
final class ChatUnanswered extends ChatMoment
{
    public const KEY = 'chat_unanswered';

    public function key(): string
    {
        return self::KEY;
    }

    public function span(): array
    {
        return ['units' => ['minutes', 'hours', 'days'], 'min' => 5 * 60, 'max' => 30 * 86400, 'value' => 30, 'unit' => 'minutes'];
    }

    public function businessHours(): bool
    {
        return true;
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        // Si la IA le preguntó algo al equipo (0.87.0), espera desde esa pregunta aunque ella ya le haya dicho «te confirmo».
        $asked = DB::table('ai_team_questions')->where('workspace_id', $workspace->id)->where('status', 'pending')
            ->groupBy('conversation_id')->select('conversation_id')->selectRaw('MIN(created_at) AS asked_at');
        $query = DB::table('conversations')->leftJoinSub($asked, 'asked', 'asked.conversation_id', '=', 'conversations.id')
            ->where('conversations.workspace_id', $workspace->id);
        WaitingChats::waiting($query, WaitingChats::cutoff($workspace->id), WaitingChats::askingNow([$workspace->id]));

        return self::chosen(HeldSends::without($query, $workspace->id), $settings, $only)->select(['conversations.id as thing_id', 'conversations.contact_id'])
            ->selectRaw('IF(asked.asked_at IS NULL, '.WaitingChats::sinceSql().', LEAST(COALESCE('.WaitingChats::clockSql().', asked.asked_at), asked.asked_at)) AS since')
            ->selectRaw('NULL AS born, NULL AS site_id');
    }

    public function alongside(Workspace $workspace): array
    {
        $response = ServiceLevel::of($workspace)['response'];
        if (! $response['enabled']) {
            return [];
        }
        $told = __('«Tiempo máximo para responder» está encendido: si un cliente espera más de :time, el chat se marca en rojo y se le avisa a quien lo tiene.', ['time' => Durations::words(Durations::of($response['minutes'] * 60))]);

        return [['text' => $told.($response['reassign'] ? ' '.__('Además, el chat pasa solo a otra persona disponible.') : ''), 'action' => __('Cambiarlo'), 'path' => 'bandeja?tab=ajustes#atencion']];
    }

    public function words(string $time): string
    {
        return __('nadie de tu equipo conteste un chat en :time', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('Llevaba :time sin respuesta', ['time' => $time]);
    }

    /** @return array{0: string, 1: string|null} */
    protected function moved(stdClass $chat, string $since): array
    {
        return match (true) {
            $chat->answered_at !== null && $chat->answered_at >= $since => ['answered', (string) $chat->answered_at],
            $chat->status === 'pending' => ['held', $chat->pending_since !== null ? (string) $chat->pending_since : null],
            default => ['ai_took_it', null],
        };
    }
}
