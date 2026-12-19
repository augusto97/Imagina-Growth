<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Messaging\Http\Api\SmsChannelController;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WebhookUrlToken;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use InvalidArgumentException;

/**
 * «Regenerar la URL» del aviso de una cuenta de SMS sin firma (Infobip o BulkGate, 0.67.0, auditoría C4/D2): un token
 * aleatorio nuevo en la cuenta; la URL de antes deja de valer en el momento (también la de quien la copió antes de
 * salir del equipo), salvo para los reportes de entrega de Infobip de lo ya enviado, durante 48 horas (0.69.9,
 * `WebhookUrlToken::validPrevious`). Queda en la auditoría `channel.webhook_token_rotated`, sin el token.
 */
final class RotateWebhookUrlToken
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(ChannelAccount $account, ?string $userId): string
    {
        if (! in_array($account->provider, SmsChannelController::PROVIDERS, true) || $account->status === 'disconnected') {
            throw new InvalidArgumentException('Solo las cuentas de SMS con la URL del aviso con token.');
        }
        WebhookUrlToken::rotate($account);
        $account->save();
        $this->audit->handle('channel.webhook_token_rotated', $account, ['provider' => $account->provider], $account->workspace_id, null, $userId);

        return WebhookUrlToken::url($account, $account->provider);
    }
}
