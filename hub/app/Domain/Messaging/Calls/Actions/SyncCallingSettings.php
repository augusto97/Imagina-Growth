<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Calls\Actions;

use App\Domain\Messaging\Calls\Support\CallHours;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Calls\Support\CallingFailed;
use App\Domain\Messaging\Calls\Support\MetaCalling;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Log;

/**
 * Manda a Meta los ajustes de llamadas de un número (0.35.0): `calling.status`, `call_icon_visibility`, `call_hours`
 * (del horario único del negocio, con los festivos, `CallHours`) y `callback_permission_status`; el buzón de voz siempre
 * apagado (`MetaCalling::saveSettings`). Apagar manda solo `status = DISABLED`. Guarda en el número cuándo se mandó, la
 * huella del horario (así `resync` solo vuelve a mandar si cambió) y el último error.
 */
final class SyncCallingSettings
{
    public function __construct(private readonly MetaCalling $meta) {}

    /**
     * @return array<string, mixed> lo que se mandó en `calling`
     *
     * @throws CallingFailed
     */
    public function handle(Workspace $workspace, ChannelAccount $account): array
    {
        $saved = CallingAccount::of($account);
        $calling = $saved['enabled']
            ? [
                'status' => 'ENABLED',
                'call_icon_visibility' => $saved['show_icon'] ? 'DEFAULT' : 'DISABLE_ALL',
                'call_hours' => CallHours::for($workspace),
                'callback_permission_status' => $saved['callback_permission'] ? 'ENABLED' : 'DISABLED',
            ]
            : ['status' => 'DISABLED'];
        try {
            $this->meta->saveSettings($account, $calling);
        } catch (CallingFailed $e) {
            CallingAccount::remember($account, ['last_error' => ['message' => mb_substr($e->getMessage(), 0, 500), 'at' => now()->toIso8601String()]]);
            throw $e;
        }
        CallingAccount::remember($account, [
            'synced_at' => now()->toIso8601String(), 'last_error' => null,
            'hours_fingerprint' => $saved['enabled'] ? CallHours::fingerprint($workspace) : null,
        ]);

        return $calling;
    }

    /**
     * Vuelve a mandar el horario de los números con llamadas de este espacio de trabajo si cambió (el horario, la zona,
     * el país o los festivos que vienen). Un error queda en el número y en el log, sin datos personales.
     *
     * @return int cuántos números se mandaron
     */
    public function resync(Workspace $workspace): int
    {
        if (! CallingAccount::platformOn()) {
            return 0;
        }
        $sent = 0;
        $accounts = ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('provider', 'meta_cloud')->get();
        foreach ($accounts as $account) {
            if (! CallingAccount::receives($account) || CallingAccount::of($account)['hours_fingerprint'] === CallHours::fingerprint($workspace)) {
                continue;
            }
            try {
                $this->handle($workspace, $account);
                $sent++;
            } catch (CallingFailed $e) {
                Log::warning('igr.calls.hours_sync_failed', ['account' => $account->id, 'code' => $e->metaCode]);
            }
        }

        return $sent;
    }
}
