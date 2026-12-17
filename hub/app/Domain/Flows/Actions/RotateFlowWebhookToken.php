<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\FlowSecrets;
use App\Domain\Workspaces\Actions\RecordAuditLog;

/**
 * «Regenerar la URL» del webhook de entrada de un flujo (0.67.0, auditoría C15): un token aleatorio nuevo; la URL de
 * antes deja de valer en el momento (también la que quedó pegada en Zapier, n8n o un formulario). Queda en la auditoría
 * `flow.webhook_token_rotated`, sin el token.
 */
final class RotateFlowWebhookToken
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(Flow $flow, ?string $userId): string
    {
        $token = FlowSecrets::rotate($flow);
        $flow->save();
        $this->audit->handle('flow.webhook_token_rotated', $flow, [], $flow->workspace_id, null, $userId);

        return $token;
    }
}
