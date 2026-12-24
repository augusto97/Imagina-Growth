<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Console;

use App\Domain\Approvals\Jobs\SettleApprovals;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalNotices;
use App\Domain\Approvals\Support\ApprovalTimes;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * El reloj de las aprobaciones, cada minuto (0.94.0, docs/diseno/para-la-agencia.md §3): a la hora de la campaña, la que nadie respondió se
 * cierra y se avisa; el día antes se recuerda una sola vez; y se retoma lo que quedó aprobado sin programar. Cada paso se aparta en la base
 * antes de avisar, así que dos vueltas a la vez no avisan dos veces.
 */
final class ApprovalsTickCommand extends Command
{
    /** Aprobada hace más de esto y sin saber qué pasó: su trabajo se perdió. */
    private const STUCK_MINUTES = 5;

    protected $signature = 'igr:approvals:tick {--limit=500 : Cuántas revisa por vuelta}';

    protected $description = 'Cierra las aprobaciones que vencieron, recuerda las que vencen mañana y retoma las que quedaron a medias';

    public function handle(CurrentWorkspace $current, RecordAuditLog $audit): int
    {
        $expired = $this->each($current, 'expire', fn (Builder $q) => $q->where('status', ApprovalItem::WAITING)->where('due_at', '<=', ApprovalTimes::closing()), function (Workspace $workspace, ApprovalRequest $request) use ($audit): int {
            $items = $this->claim($request, ApprovalTimes::isOver(...), 'closed_at', ['status' => ApprovalItem::EXPIRED]);
            if ($items !== []) {
                foreach ($items as $item) {
                    $audit->handle('campaign.approval_expired', $item->campaign, ['channel' => $request->channel], $workspace->id);
                }
                ApprovalNotices::expired($workspace, $request, $items);
            }

            return count($items);
        });
        $reminded = $this->each($current, 'remind', fn (Builder $q) => $q->where('status', ApprovalItem::WAITING)->whereNull('reminded_at')->where('remind_at', '<=', now()), function (Workspace $workspace, ApprovalRequest $request): int {
            // Las que vencen poco después van en el mismo recordatorio.
            $first = $request->items->where('status', ApprovalItem::WAITING)->whereNull('reminded_at')->min('due_at');
            $until = $first instanceof CarbonInterface ? $first->copy()->addHours(ApprovalTimes::TOGETHER_HOURS) : now();
            $items = $this->claim($request, fn (ApprovalItem $i): bool => $i->reminded_at === null && $i->remind_at !== null && $i->due_at !== null && ! ApprovalTimes::isOver($i) && $i->due_at->lessThanOrEqualTo($until), 'reminded_at');
            if ($items !== []) {
                ApprovalNotices::ask($workspace, $request, $items, again: true);
                ApprovalNotices::reminded($workspace, $request, $items);
            }

            return count($items);
        });
        $resumed = $this->each($current, 'settle', fn (Builder $q) => $q->where('status', ApprovalItem::APPROVED)->whereNull('outcome')->where('live', true)->where('answered_at', '<=', now()->subMinutes(self::STUCK_MINUTES)), function (Workspace $workspace, ApprovalRequest $request): int {
            $ids = array_values($request->items->where('status', ApprovalItem::APPROVED)->whereNull('outcome')->map(fn (ApprovalItem $i): string => (string) $i->id)->all());
            SettleApprovals::dispatch($workspace->id, $ids);

            return count($ids);
        });
        $this->line(sprintf('%d vencidas, %d recordadas, %d retomadas.', $expired, $reminded, $resumed));

        return self::SUCCESS;
    }

    /**
     * Cada pedido que tiene algo por hacer, en su negocio y en su idioma. Una falla con uno no detiene los demás.
     *
     * @param  Closure(Builder<ApprovalItem>): mixed  $which
     * @param  Closure(Workspace, ApprovalRequest): int  $work
     */
    private function each(CurrentWorkspace $current, string $what, Closure $which, Closure $work): int
    {
        $done = 0;
        $query = ApprovalItem::withoutWorkspaceScope();
        $which($query);
        foreach ($query->limit(max(1, (int) $this->option('limit')))->get(['id', 'workspace_id', 'request_id'])->groupBy('workspace_id') as $workspaceId => $rows) {
            $workspace = Workspace::query()->find((string) $workspaceId);
            if ($workspace === null || WorkspaceClosure::isClosed($workspace)) {
                continue;
            }
            $current->run($workspace, fn () => WorkspaceLocale::run($workspace, function () use ($workspace, $rows, $what, $work, &$done): void {
                foreach (ApprovalRequest::query()->with('items.campaign')->whereIn('id', $rows->pluck('request_id')->unique()->all())->get() as $request) {
                    $request->items->each(fn (ApprovalItem $i) => $i->setRelation('request', $request));
                    KeepGoing::run('approvals.'.$what, function () use ($workspace, $request, $work, &$done): void {
                        $done += $work($workspace, $request);
                    }, ['workspace' => $workspace->id, 'request' => $request->id]);
                }
            }));
        }

        return $done;
    }

    /**
     * Aparta las campañas de un pedido: si otra vuelta (o la persona) se adelantó, ya no están aquí.
     *
     * @param  Closure(ApprovalItem): bool  $which
     * @param  array<string, mixed>  $changes
     * @return list<ApprovalItem>
     */
    private function claim(ApprovalRequest $request, Closure $which, string $mark, array $changes = []): array
    {
        $mine = [];
        foreach ($request->items as $item) {
            if ($item->status === ApprovalItem::WAITING && $which($item)
                && ApprovalItem::query()->whereKey($item->id)->where('status', ApprovalItem::WAITING)->whereNull($mark)->update($changes + [$mark => now()]) === 1) {
                $mine[] = $item->forceFill($changes + [$mark => now()])->syncOriginal();
            }
        }

        return $mine;
    }
}
