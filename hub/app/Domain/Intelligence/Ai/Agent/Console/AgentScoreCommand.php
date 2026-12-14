<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Intelligence\Ai\Agent\Actions\ScoreConversation;
use App\Domain\Intelligence\Ai\Agent\Jobs\ScoreConversationJob;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;

/**
 * Cada 15 minutos (0.18.0, inteligencia.md §6.15): en los espacios con «Calificar mis chats» encendido, busca los chats
 * de clientes que se cerraron o llevan `igr-ai.quality.quiet_hours` en calma con mensajes nuevos desde su última
 * calificación (con al menos un mensaje del cliente y una respuesta, de los últimos `lookback_days`), y encola
 * `ScoreConversationJob` por cada uno, hasta `batch` por vuelta y sin pasar el tope del mes.
 */
final class AgentScoreCommand extends Command
{
    protected $signature = 'igr:agent:score';

    protected $description = 'Califica con IA los chats que terminaron (nota, tema y si se resolvió)';

    public function __construct(private readonly CurrentWorkspace $current, private readonly ScoreConversation $score, private readonly AiGateway $ai)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $queued = 0;
        foreach (AgentSettings::withoutWorkspaceScope()->get(['workspace_id', 'quality']) as $row) {
            if (! $row->qualityRules()['score_chats']) {
                continue;
            }
            $workspace = Workspace::query()->find($row->workspace_id);
            if ($workspace === null || $workspace->status !== 'active' || ! $this->ai->available($workspace->id)) {
                continue;
            }
            $queued += (int) $this->current->run($workspace, function () use ($workspace): int {
                $ids = self::due($workspace, min((int) config('igr-ai.quality.batch', 50), $this->score->remaining($workspace)));
                foreach ($ids as $id) {
                    ScoreConversationJob::dispatch($workspace->id, $id);
                }

                return count($ids);
            });
        }
        $this->line("Chats por calificar: {$queued}");

        return self::SUCCESS;
    }

    /**
     * Los chats que toca calificar ahora (los más viejos primero).
     *
     * @return list<string>
     */
    public static function due(Workspace $workspace, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }
        $now = now();
        $since = $now->copy()->subDays((int) config('igr-ai.quality.lookback_days', 7));
        $quiet = $now->copy()->subHours((int) config('igr-ai.quality.quiet_hours', 3));
        // Cada subconsulta lleva el workspace_id del chat: así usa el índice (workspace_id, conversation_id, created_at).
        $has = fn (string $direction) => fn (Builder $q) => $q->selectRaw('1')->from('messages as m')
            ->whereColumn('m.workspace_id', 'conversations.workspace_id')->whereColumn('m.conversation_id', 'conversations.id')
            ->where('m.direction', $direction)->where('m.created_at', '>=', $since);
        $query = Conversation::query();
        ContactRelationship::onlyBusiness($query);
        $ids = $query->where('last_message_at', '>=', $since)
            ->where(fn ($q) => $q->where('last_message_at', '<=', $quiet)->orWhere('status', 'closed'))
            ->whereExists($has('in'))->whereExists($has('out'))
            // Sin una calificación que ya cubra todos sus mensajes.
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('ai_conversation_scores as s')
                ->whereColumn('s.workspace_id', 'conversations.workspace_id')->whereColumn('s.conversation_id', 'conversations.id')->where('s.latest', true)
                ->whereNotExists(fn (Builder $m) => $m->selectRaw('1')->from('messages as n')
                    ->whereColumn('n.workspace_id', 'conversations.workspace_id')->whereColumn('n.conversation_id', 'conversations.id')->whereColumn('n.created_at', '>', 's.window_until')))
            ->orderBy('last_message_at')->limit($limit * 2)->get(['id', 'last_message_at']);
        $out = [];
        foreach ($ids as $c) {
            if (! ScoreConversation::skipped($workspace->id, $c->id, $c->last_message_at)) {
                $out[] = $c->id;
            }
        }

        return array_slice($out, 0, $limit);
    }
}
