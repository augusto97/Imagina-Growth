<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Console;

use App\Domain\Intelligence\Ai\Agent\Actions\ResolveAgentReview;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cada minuto (0.22.0, docs/diseno/acciones-revisor.md §3.3): las respuestas que esperaban la aprobación de una persona y
 * se pasaron de `approval_due_at` se resuelven según `review.on_timeout` (`ResolveAgentReview::expire`): `send` las envía
 * tal cual si la ventana sigue abierta y `handoff` pasa el chat al equipo con el motivo `review_timeout`.
 */
final class AgentReviewsCommand extends Command
{
    protected $signature = 'igr:agent:reviews';

    protected $description = 'Resuelve las respuestas de la IA que esperaban revisión y no se revisaron a tiempo';

    private const BATCH = 200;

    public function handle(CurrentWorkspace $current, ResolveAgentReview $resolve): int
    {
        $due = AgentTurn::withoutWorkspaceScope()->where('approval_status', 'pending')->where('approval_due_at', '<=', now())
            ->orderBy('approval_due_at')->limit(self::BATCH)->get();
        $done = [];
        foreach ($due->groupBy('workspace_id') as $workspaceId => $turns) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($turns, $resolve, &$done): void {
                foreach ($turns as $turn) {
                    try {
                        $result = $resolve->expire($turn);
                        $done[$result] = ($done[$result] ?? 0) + 1;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
        $this->line('Revisiones vencidas: '.json_encode($done));

        return self::SUCCESS;
    }
}
