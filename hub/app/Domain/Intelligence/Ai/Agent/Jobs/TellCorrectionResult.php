<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Jobs;

use App\Domain\Intelligence\Ai\Agent\Models\AgentTestRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\ReplyCorrection;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Quien mandó a comprobar una corrección puede irse del chat (0.87.0, inteligencia.md §6.25): si algo no quedó bien, le llega a la
 * campana. Corre un momento después de la última prueba; si ya vio cómo salió, si la deshizo o si todo quedó bien, no dice nada.
 */
final class TellCorrectionResult implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que se espera a que la persona lo vea en la misma ventana. */
    public const WAIT_SECONDS = 60;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public string $workspaceIdValue, public string $runId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $run = AgentTestRun::query()->where('workspace_id', $this->workspaceIdValue)->find($this->runId);
        if ($workspace === null || $run?->started_by === null || ReplyCorrection::wasSeen($run, $run->started_by)) {
            return;
        }
        $message = AgentTrainingMessage::query()->where('workspace_id', $workspace->id)->where('test_run_id', $run->id)->where('change_status', 'applied')->first();
        $title = $message !== null ? self::title(ReplyCorrection::check($run, $message->test_case_id)) : null;
        if ($message === null || $title === null) {
            return;
        }
        $training = AgentTraining::query()->where('workspace_id', $workspace->id)->find($message->training_id);
        $turn = AgentTurn::findByPublicId((string) ($training?->context['turn'] ?? ''));
        if ($turn?->conversation_id === null) {
            return;
        }
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: 'agent.knowledge', group: 'conversations', title: $title, body: __('Ábrela para ver qué pasó. Desde ahí la corriges otra vez o la deshaces.'),
            path: 'bandeja/'.PrefixedId::encode(Conversation::ID_PREFIX, $turn->conversation_id).'?correccion='.$turn->publicId(),
            dedupe: 'agent-correction:'.$run->id, userIds: [$run->started_by],
        ));
    }

    /** @param array{own: array<string, mixed>|null, broken: list<array<string, mixed>>, total: int, done: int, errors: int, ...} $check */
    private static function title(array $check): ?string
    {
        $broken = $check['broken'];

        return match (true) {
            ($check['own']['status'] ?? null) === 'fail' => (string) __('La IA todavía no responde como la corregiste'),
            count($broken) === 1 => (string) __('Con tu corrección ahora falla otra prueba: «:name»', ['name' => (string) $broken[0]['name']]),
            $broken !== [] => (string) __('Con tu corrección ahora fallan otras :count pruebas', ['count' => count($broken)]),
            in_array($check['own']['status'] ?? null, ['error', 'waiting'], true) || $check['done'] <= $check['errors'] => (string) __('No se pudo comprobar tu corrección: la IA no respondió'),
            default => null,
        };
    }
}
