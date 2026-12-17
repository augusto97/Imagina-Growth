<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http;

use App\Domain\Connections\Support\ReturnUrl;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsAuthorization;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Support\UnofficialWhatsApp;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * GET /oauth/imagina-whats/callback — la vuelta de la autorización de Imagina Whats (0.34.0, A14; grupo `web`: necesita la
 * sesión para amarrar el `state` a la persona que empezó).
 *
 * 1. El `state` es válido, no vencido, no usado y de la misma persona (OAuthStates, clave `imagina_whats`).
 * 2. La persona sigue en el espacio de trabajo con `manageWorkspace` (y 2FA si su rol lo exige).
 * 3. Si canceló allá vuelve con `estado=cancelado`; si no, canjea el código por la clave (ImaginaWhatsAuthorization).
 *
 * Vuelve a Conexiones con `estado=ok`, nunca con la clave ni el código: la SPA abre el paso de elegir el número con
 * `authorized: true` (la clave quedó cifrada en la caché para esta persona y este espacio de trabajo).
 */
final class ImaginaWhatsCallbackController
{
    public function __construct(private readonly ImaginaWhatsAuthorization $authorization) {}

    public function __invoke(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $userId = $user !== null ? (string) $user->getAuthIdentifier() : null;
        $state = $this->authorization->consumeState((string) $request->query('state', ''), $userId);
        $workspace = $state !== null ? Workspace::query()->find($state['workspace_id']) : null;
        if ($state === null || $workspace === null || $user === null || $userId === null) {
            Log::notice('igr.imagina_whats.invalid_state', ['signed_in' => $user !== null]);

            return redirect()->to(ReturnUrl::invalid());
        }
        $back = fn (string $status, array $extra = []): RedirectResponse => redirect()->to(ReturnUrl::to($workspace->publicId(), 'conexiones', 'imagina_whats', $status, $extra));

        $role = ResolveWorkspace::roleFor($user, $workspace);
        if ($role === null || ! $role->can('manageWorkspace') || TwoFactorRequirement::missing($user, $role) || ! UnofficialWhatsApp::enabled()) {
            return $back('error', ['motivo' => 'forbidden']);
        }
        $code = $request->query('code');
        if ($request->query('error') !== null || ! is_string($code) || $code === '') {
            return $back('cancelado');
        }
        try {
            $this->authorization->complete($workspace->id, $userId, $code, $state['payload']);
        } catch (ImaginaWhatsError $e) {
            Log::warning('igr.imagina_whats.authorize_failed', ['reason' => $e->errorCode, 'status' => $e->status, 'workspace' => $workspace->publicId()]);

            return $back('error', ['motivo' => $e->errorCode === 'connection' ? 'provider' : 'exchange']);
        }

        return $back('ok');
    }
}
