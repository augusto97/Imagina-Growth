<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Actions;

use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalNotices;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * «Volver a mandar» (0.94.0): el mismo enlace, a la misma persona. Por WhatsApp lo manda quien la pidió con su mensaje listo: aquí no sale
 * nada. Entre un envío y otro pasa un rato, para no llenarle el correo a nadie.
 */
final class ResendApproval
{
    public const WAIT_MINUTES = 5;

    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Workspace $workspace, ApprovalRequest $request, string $byUserId): void
    {
        if ($request->items->where('status', ApprovalItem::WAITING)->isEmpty()) {
            throw ValidationException::withMessages(['approval' => __('Este pedido ya no espera respuesta. Pídela otra vez.')]);
        }
        if ($request->channel === ApprovalRequest::WHATSAPP) {
            return;
        }
        if ($request->sent_at !== null && $request->sent_at->isAfter(now()->subMinutes(self::WAIT_MINUTES))) {
            throw ValidationException::withMessages(['approval' => __('Se la mandamos hace un momento. Espera unos minutos para volver a mandarla.')]);
        }
        if (! ApprovalNotices::ask($workspace, $request)) {
            throw ValidationException::withMessages(['approval' => __('No pudimos mandarla. Copia el enlace y mándaselo tú.')]);
        }
        $request->forceFill(['sent_at' => now()])->save();
        $this->audit->handle('campaign.approval_resent', $request->items->first()?->campaign, ['channel' => $request->channel], $workspace->id, userId: $byUserId);
    }
}
