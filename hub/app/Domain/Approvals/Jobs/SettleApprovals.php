<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Jobs;

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalNotices;
use App\Domain\Campaigns\Actions\ApproveCampaign;
use App\Domain\Campaigns\Actions\WaitForMetaApproval;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use App\Support\Tenancy\WorkspaceLocale;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lo que sigue a un «Aprobar» (0.94.0): «Que salga sola en su fecha» la programa por la misma puerta de siempre (`ApproveCampaign`, o
 * `WaitForMetaApproval` si falta Meta), con todas sus revisiones y a nombre de quien la pidió; «Que me avise» solo le avisa. Lo que la frene
 * queda anotado y se le cuenta a quien la pidió, no a quien aprobó.
 *
 * Va en segundo plano para que la página responda al instante. Si se cae a la mitad, `igr:approvals:tick` la retoma.
 */
final class SettleApprovals implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /** @param list<string> $items `approval_items.id` */
    public function __construct(public string $workspaceIdValue, public array $items)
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(ApproveCampaign $approve, WaitForMetaApproval $wait): void
    {
        $this->each(function (Workspace $workspace, ApprovalItem $item, ApprovalRequest $request, Campaign $campaign) use ($approve, $wait): array {
            if ($request->on_approve === ApprovalRequest::NOTIFY && $campaign->status === Campaign::DRAFT) {
                return [ApprovalItem::NOTIFIED, null];
            }
            try {
                if ($campaign->status === Campaign::DRAFT) {
                    $campaign = $campaign->channel === 'whatsapp' ? $wait->handle($workspace, $campaign, $request->requested_by) : $approve->handle($workspace, $campaign, $request->requested_by);
                }
            } catch (ValidationException $e) {
                return [ApprovalItem::HELD, (string) collect($e->errors())->flatten()->first()];
            }

            // Si ya no estaba en borrador, otra vuelta de este mismo trabajo alcanzó a programarla.
            return [$campaign->status === Campaign::AWAITING_META ? ApprovalItem::WAITING_META : ApprovalItem::SCHEDULED, null];
        });
    }

    /** No hubo forma: quien la pidió la programa a mano. */
    public function failed(?Throwable $e): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace !== null) {
            app(CurrentWorkspace::class)->run($workspace, fn () => WorkspaceLocale::run($workspace, fn () => $this->each(fn (): array => [ApprovalItem::HELD, (string) __('No pudimos programarla. Ábrela e inténtalo de nuevo.')])));
        }
    }

    /** @param Closure(Workspace, ApprovalItem, ApprovalRequest, Campaign): array{0: string, 1: string|null} $settle */
    private function each(Closure $settle): void
    {
        $workspace = app(CurrentWorkspace::class)->get();
        Cache::lock('ws:'.$workspace->id.':approvals:settle:'.sha1(implode(',', $this->items)), $this->timeout)->get(function () use ($workspace, $settle): void {
            $done = [];
            $items = ApprovalItem::query()->with('request', 'campaign')->whereIn('id', $this->items)->where('status', ApprovalItem::APPROVED)->whereNull('outcome')->orderBy('position')->get();
            foreach ($items as $item) {
                $campaign = $item->campaign;
                if ($item->request === null || $campaign === null) {
                    continue;
                }
                [$outcome, $note] = $settle($workspace, $item, $item->request, $campaign);
                if ($outcome === ApprovalItem::HELD && $item->refresh()->status !== ApprovalItem::APPROVED) {
                    ApprovalNotices::outdated($workspace, $campaign, $item); // ya no era lo que aprobó: hay que pedirla otra vez

                    continue;
                }
                $item->forceFill(['outcome' => $outcome, 'outcome_note' => $note])->save();
                $done[] = $item;
            }
            if ($done !== []) {
                ApprovalNotices::answered($workspace, $done);
            }
        });
    }
}
