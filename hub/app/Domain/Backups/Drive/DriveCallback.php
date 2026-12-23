<?php

declare(strict_types=1);

namespace App\Domain\Backups\Drive;

use App\Domain\Backups\Support\BackupState;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Platform\Support\Impersonations;
use App\Domain\Platform\Support\PlatformPanel;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\Pii;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * La vuelta de Google con el permiso para las copias (0.80.0). La llama `OAuthCallbackController` cuando el `state` es de
 * este flujo; se revisa otra vez que sea la misma persona, superadmin y con 2FA. Siempre vuelve a Plataforma → Copias de
 * seguridad (`drive=ok|cancelado|error`, `motivo` y `detalle`), sin el código ni el permiso en la dirección.
 */
final class DriveCallback
{
    private string $home = '/';

    public function __construct(
        private readonly DriveAuthorization $drive,
        private readonly BackupState $state,
        private readonly RecordAuditLog $audit,
    ) {}

    public function handle(Request $request): RedirectResponse
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;
        $state = $this->drive->consume((string) $request->query('state', ''), $user);
        $this->home = self::home($user, $state['workspace'] ?? null);
        if ($state === null || $user === null) {
            Log::notice('igr.backups.drive_invalid_state', ['signed_in' => $user !== null]);

            return $this->back('error', 'state');
        }
        if (! (bool) ($user->getAttributes()['is_platform_admin'] ?? false) || ! $user->hasTwoFactorEnabled()) {
            return $this->back('error', 'forbidden');
        }
        $error = $request->query('error');
        $code = $request->query('code');
        if (is_string($error) && $error !== 'access_denied' && ConnectionError::code($error) !== null) {
            return $this->back('error', 'provider', $error);
        }
        if ($error !== null || ! is_string($code) || $code === '') {
            return $this->back('cancelado');
        }
        // Antes de gastar el código: si root está atendiendo otro pedido, este no cabe.
        if ($this->state->busy()) {
            return $this->back('error', 'busy');
        }
        try {
            $token = $this->drive->exchange($code, $state['verifier']);
        } catch (ConnectionError $e) {
            Log::warning('igr.backups.drive_failed', ['reason' => $e->reason, 'detail' => $e->detail]);

            return $this->back('error', $e->reason, $e->detail);
        }
        $id = $this->state->send($user, 'connect_drive', $this->drive->request($token));
        $this->audit->handle('platform.backups_drive_connected', null, ['request' => $id, 'account' => Pii::mask((string) $token->accountName)], null, null, (string) $user->getKey());

        return $this->back('ok');
    }

    private function back(string $status, ?string $reason = null, ?string $detail = null): RedirectResponse
    {
        return redirect()->to($this->home.'?'.http_build_query(array_filter([
            'pestana' => 'backups', 'drive' => $status, 'motivo' => $reason, 'detalle' => $detail,
        ])));
    }

    /** Plataforma, dentro del negocio de antes de salir (o el primero de la persona) para no cambiarle el menú; sin negocio, sola. */
    private static function home(?User $user, ?string $workspace): string
    {
        $workspace ??= $user !== null ? Impersonations::workspacesOf($user)->sortBy('name')->first()?->publicId() : null;

        return $workspace !== null ? rtrim((string) config('app.url'), '/').'/w/'.$workspace.'/plataforma' : PlatformPanel::url();
    }
}
