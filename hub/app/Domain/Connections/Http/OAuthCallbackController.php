<?php

declare(strict_types=1);

namespace App\Domain\Connections\Http;

use App\Domain\Backups\Drive\DriveAuthorization;
use App\Domain\Backups\Drive\DriveCallback;
use App\Domain\Connections\Actions\CompleteAuthorization;
use App\Domain\Connections\Actions\StartAuthorization;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Providers\LinkedInProvider;
use App\Domain\Connections\Providers\MicrosoftProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\OAuthStates;
use App\Domain\Connections\Support\ReturnUrl;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /oauth/{meta|google|tiktok|microsoft|linkedin}/callback — la vuelta del consentimiento (grupo `web`: necesita la sesión).
 *
 * 1. El `state` tiene que ser válido, no vencido, no usado y de la misma persona con sesión (OAuthStates).
 * 2. La persona sigue siendo del espacio de trabajo con permiso para conectar (y 2FA si su rol lo exige).
 * 3. Si canceló en el proveedor (`error`), vuelve con `estado=cancelado`; si no, se canjea el código.
 * 4. LinkedIn (0.66.0): si la app no tiene aprobado un producto, vuelve con `unauthorized_scope_error` y el permiso
 *    rechazado; se repite la autorización sin ese permiso (un `state` nuevo, hasta `max_scope_retries` veces) y la
 *    conexión queda para lo demás.
 * 5. Microsoft (0.69.7): la vuelta del enlace de aprobación del administrador (`MicrosoftProvider::ADMIN_CONSENT_STATE`)
 *    no es una conexión: muestra una página que dice si quedó aprobada, sin sesión y sin guardar nada. Si la empresa
 *    exige esa aprobación, la vuelta normal dice `admin_consent_required`.
 * 6. Google (0.80.0): el permiso para guardar las copias de la plataforma en Google Drive usa la misma dirección de
 *    vuelta; su `state` lleva otra firma y lo atiende `DriveCallback` (no es de un espacio de trabajo).
 * Siempre redirige al panel (APP_URL), sin el código ni tokens en la URL, salvo la página de la aprobación.
 */
final class OAuthCallbackController
{
    public function __construct(private readonly OAuthStates $states, private readonly CompleteAuthorization $complete, private readonly CurrentWorkspace $current) {}

    public function __invoke(Request $request, string $provider): Response
    {
        $p = ConnectionProvider::tryFrom($provider);
        abort_if($p === null || ! $p->usesRedirect(), 404);
        if ($p === ConnectionProvider::Microsoft && $request->query('state') === MicrosoftProvider::ADMIN_CONSENT_STATE) {
            return $this->adminConsent($request);
        }
        if ($p === ConnectionProvider::Google && OAuthStates::isFor((string) $request->query('state', ''), DriveAuthorization::STATE)) {
            return app(DriveCallback::class)->handle($request);
        }
        /** @var User|null $user */
        $user = $request->user();
        $state = $this->states->consume((string) $request->query('state', ''), $p, $user !== null ? (string) $user->getAuthIdentifier() : null);
        $workspace = $state !== null ? Workspace::query()->find($state['workspace_id']) : null;
        if ($state === null || $workspace === null || $user === null) {
            Log::notice('igr.connections.invalid_state', ['provider' => $p->value, 'signed_in' => $user !== null]);

            return redirect()->to(ReturnUrl::invalid());
        }
        $payload = $state['payload'];
        $return = (string) ($payload['return'] ?? 'conexiones');
        $back = fn (string $status, array $extra = []): RedirectResponse => redirect()->to(ReturnUrl::to($workspace->publicId(), $return, $p->value, $status, $extra));

        $role = ResolveWorkspace::roleFor($user, $workspace);
        $ability = ($payload['purpose'] ?? '') === 'calendar' ? 'manageServices' : 'manageWorkspace';
        if ($role === null || ! $role->can($ability) || TwoFactorRequirement::missing($user, $role)) {
            return $back('error', ['motivo' => 'forbidden']);
        }
        $code = $request->query($p === ConnectionProvider::TikTok ? 'auth_code' : 'code') ?? $request->query('code');
        $error = $request->query('error');
        if ($p === ConnectionProvider::LinkedIn && $error === 'unauthorized_scope_error') {
            return $this->retryWithoutScope($request, $workspace, $user, $payload, $back);
        }
        if ($p === ConnectionProvider::Microsoft && is_string($error)) {
            Log::notice('igr.connections.microsoft_denied', ['workspace' => $workspace->publicId(), 'error' => ConnectionError::code($error), 'aadsts' => MicrosoftProvider::aadsts($request->query('error_description'))]);
            if (MicrosoftProvider::needsAdminConsent($request->query('error_description'))) {
                return $back('error', ['motivo' => 'provider', 'detalle' => 'admin_consent_required']);
            }
        }
        // Un error distinto de «no aceptó» (Google: `admin_policy_enforced`, `invalid_scope`…) se dice con su código (0.52.1).
        if (is_string($error) && ! in_array($error, ['access_denied', 'user_denied', 'user_cancelled_login', 'user_cancelled_authorize'], true) && ConnectionError::code($error) !== null) {
            return $back('error', ['motivo' => 'provider', 'detalle' => $error]);
        }
        if ($error !== null || $request->query('error_reason') !== null || ! is_string($code) || $code === '') {
            return $back('cancelado');
        }

        return $this->current->run($workspace, function () use ($workspace, $user, $p, $code, $payload, $back): RedirectResponse {
            try {
                $connection = $this->complete->handle($workspace->id, (string) $user->getAuthIdentifier(), $p, $code, $payload);
            } catch (ConnectionError $e) {
                Log::warning('igr.connections.callback_failed', ['provider' => $p->value, 'reason' => $e->reason, 'workspace' => $workspace->publicId()]);

                return $back('error', array_filter(['motivo' => $e->reason, 'detalle' => $e->detail]));
            }

            return $back('ok', ['id' => $connection->publicId()]);
        });
    }

    /**
     * La vuelta del enlace de aprobación del administrador de Microsoft: `admin_consent=True` sin `error` es que quedó
     * aprobada para toda su empresa. El inquilino de la URL no se usa para nada (lo puede cambiar cualquiera).
     */
    private function adminConsent(Request $request): Response
    {
        $error = $request->query('error');
        $approved = ! is_string($error) && strcasecmp((string) $request->query('admin_consent', ''), 'true') === 0;
        $code = MicrosoftProvider::aadsts($request->query('error_description'));
        Log::notice('igr.connections.microsoft_admin_consent', ['approved' => $approved, 'error' => ConnectionError::code($error), 'aadsts' => $code]);

        return response()->view('connections.admin-consent', [
            'approved' => $approved,
            'cancelled' => $error === 'access_denied' || $code === 'AADSTS65004',
            'code' => $approved ? null : ($code ?? ConnectionError::code($error)),
            'brand' => LegalPages::brandName(),
        ], $approved ? 200 : 400)->header('Cache-Control', 'no-store');
    }

    /**
     * LinkedIn rechazó un permiso porque la app no tiene aprobado su producto: se vuelve a pedir la autorización sin
     * él. Si el rechazado es el de las cuentas publicitarias (sin él no sirve nada) o ya se intentó demasiadas veces,
     * vuelve con el error y el código para decir qué falta.
     *
     * @param  array<string, mixed>  $payload
     * @param  callable(string, array<string, string>): RedirectResponse  $back
     */
    private function retryWithoutScope(Request $request, Workspace $workspace, User $user, array $payload, callable $back): RedirectResponse
    {
        $denied = LinkedInProvider::deniedScope($request->query('error_description'));
        $before = array_values(array_filter((array) ($payload['without'] ?? []), 'is_string'));
        Log::notice('igr.connections.linkedin_scope_denied', ['workspace' => $workspace->publicId(), 'scope' => $denied, 'attempt' => count($before) + 1]);
        if ($denied === null || in_array($denied, LinkedInProvider::scopesFor('ads'), true) || in_array($denied, $before, true)
            || count($before) >= (int) config('igr-connections.linkedin.max_scope_retries', 6)) {
            return $back('error', ['motivo' => 'scopes', 'detalle' => 'unauthorized_scope_error']);
        }
        try {
            $url = app(StartAuthorization::class)->handle($workspace->id, (string) $user->getAuthIdentifier(), ConnectionProvider::LinkedIn,
                (string) ($payload['purpose'] ?? 'business'), (string) ($payload['subject'] ?? ''), (string) ($payload['return'] ?? 'conexiones'), [...$before, $denied]);
        } catch (ConnectionError $e) {
            return $back('error', array_filter(['motivo' => $e->reason, 'detalle' => $e->detail]));
        }

        return redirect()->away($url);
    }
}
