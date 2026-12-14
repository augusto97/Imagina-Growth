<?php

declare(strict_types=1);

namespace App\Domain\Consent\Actions;

use App\Domain\Consent\Policy\ChatGuard;
use App\Domain\Consent\Queries\SendingRules;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Ajusta los límites de frecuencia (0.34.0, revisión de módulos M10) en `settings.frequency`, la misma configuración que
 * lee SendPolicy y que baja la recomendación «Bajar el límite» (`workspace.frequency_limited`). Solo dentro de lo que
 * permite la ley: uno al día por persona (fijo) y de 1 a `SendingRules::MAX_PER_WEEK` por semana. El horario legal y los
 * festivos no se tocan aquí. Queda en el registro de actividad con lo de antes y lo de después. Desde la 0.47.0 también
 * las dos reglas de los chats (`ChatGuard`: `skip_complaints` y `pause_active_chat`).
 */
final class UpdateSendingRules
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param  array{marketing_per_week?: int, one_channel_per_week?: bool, skip_complaints?: bool, pause_active_chat?: bool}  $data */
    public function handle(Workspace $workspace, array $data, ?string $userId = null): void
    {
        $settings = (array) ($workspace->settings ?? []);
        $frequency = (array) ($settings['frequency'] ?? []);
        $before = [
            'marketing_per_week' => (int) ($frequency['marketing_per_week'] ?? SendingRules::DEFAULT_PER_WEEK),
            'one_channel_per_week' => ! empty($frequency['one_channel_per_week']),
        ] + ChatGuard::settings($workspace);
        $after = [
            'marketing_per_week' => max(1, min(SendingRules::MAX_PER_WEEK, (int) ($data['marketing_per_week'] ?? $before['marketing_per_week']))),
            'one_channel_per_week' => (bool) ($data['one_channel_per_week'] ?? $before['one_channel_per_week']),
            // Los chats (0.47.0, `ChatGuard`): sin promociones a quien se queja y en pausa mientras conversa.
            'skip_complaints' => (bool) ($data['skip_complaints'] ?? $before['skip_complaints']),
            'pause_active_chat' => (bool) ($data['pause_active_chat'] ?? $before['pause_active_chat']),
        ];
        if ($after === $before) {
            return;
        }
        $settings['frequency'] = ['marketing_per_day' => SendingRules::PER_DAY] + $after + $frequency;
        $workspace->forceFill(['settings' => $settings])->save();
        $this->audit->handle('workspace.sending_rules_updated', $workspace, ['before' => $before, 'after' => $after], $workspace->id, null, $userId);
    }
}
