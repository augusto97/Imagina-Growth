<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Actions;

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalBook;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * «Anular el pedido» (0.94.0): la campaña ya no espera a nadie y el enlace dice que no hace falta responder. También quita uno que ya no vale
 * (pidió un cambio, cambió, venció). Con «Toda campaña necesita aprobación» prendida, la campaña la sigue necesitando.
 *
 * Una aprobación que vale no se quita: es la prueba de quién dijo que sí.
 */
final class CancelApproval
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param string|null $campaignId una sola campaña del pedido; null = todas las que esperan */
    public function handle(Workspace $workspace, ApprovalRequest $request, ?string $campaignId, string $byUserId): void
    {
        $done = 0;
        foreach ($request->items as $item) {
            if (($campaignId !== null && $item->campaign_id !== $campaignId) || ($campaignId === null && $item->status !== ApprovalItem::WAITING)
                || CurrentApproval::of($item->campaign_id)?->id !== $item->id || $item->status === ApprovalItem::APPROVED) {
                continue;
            }
            $waiting = $item->status === ApprovalItem::WAITING;
            $done += ApprovalBook::retire($item->campaign_id);
            if ($waiting) {
                $this->audit->handle('campaign.approval_cancelled', $item->campaign, ['channel' => $request->channel], $workspace->id, userId: $byUserId);
            }
        }
        if ($done === 0) {
            throw ValidationException::withMessages(['approval' => __('Este pedido ya no se puede anular: ya respondieron o ya se había anulado.')]);
        }
    }
}
