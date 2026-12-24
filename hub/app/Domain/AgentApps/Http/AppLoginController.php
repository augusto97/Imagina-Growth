<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Http;

use App\Domain\AgentApps\Actions\FinishLogin;
use App\Domain\AgentApps\Actions\StartLogin;
use App\Domain\AgentApps\Login\LoginClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Connections\Support\OAuthStates;
use App\Domain\Connections\Support\ReturnUrl;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Entrar con la cuenta a otra app (0.90.0, docs/diseno/conexiones-abiertas.md §4.2).
 *
 * `callback` — GET /oauth/apps/callback (grupo `web`: necesita la sesión), con el mismo cuidado que las demás conexiones:
 * 1. El `state` es válido, no vencido, no usado y de la misma persona (`OAuthStates`, clave `agent_app`).
 * 2. La persona sigue en ese negocio con `manageWorkspace` (y verificación en dos pasos si su rol la exige).
 * 3. Contesta el servidor donde empezamos, no otro (`iss`, RFC 9207).
 * 4. Si dijo que no, vuelve con `entrada=cancelada`; si no, se cambia el código por el permiso y se lee lo que sabe hacer (`FinishLogin`).
 * Siempre vuelve a Agente → Acciones, sin el código ni un permiso en la dirección.
 *
 * `client` — GET /oauth/apps/client.json: quiénes somos, para el servidor que lo lee en vez de registrarnos.
 */
final class AppLoginController
{
    /** Lo que se le dice a la persona: con esto basta para saber qué hacer. */
    private const SLOW = ['timeout', 'connection', 'http_5xx', 'busy'];

    public function __construct(private readonly OAuthStates $states, private readonly FinishLogin $finish, private readonly CurrentWorkspace $current) {}

    public function callback(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $state = $this->states->consume(self::text($request, 'state'), StartLogin::STATE, $user !== null ? (string) $user->getAuthIdentifier() : null);
        $workspace = $state !== null ? Workspace::query()->find($state['workspace_id']) : null;
        if ($state === null || $workspace === null || $user === null) {
            Log::notice('igr.agent.app_login_invalid_state', ['signed_in' => $user !== null]);

            return redirect()->to(ReturnUrl::invalid());
        }
        $payload = $state['payload'];
        $service = (string) ($payload['service'] ?? 'other');
        $before = is_string($payload['app'] ?? null) ? PrefixedId::encode(AgentApp::ID_PREFIX, $payload['app']) : null;
        $back = fn (string $status, ?string $app, ?string $reason = null): RedirectResponse => redirect()->to(ReturnUrl::home().'w/'.$workspace->publicId().'/bandeja/agente?'
            .http_build_query(array_filter(['seccion' => 'atiende', 'parte' => 'acciones', 'app' => $app, 'entrada' => $status, 'motivo' => $reason, 'servicio' => $app === null ? $service : null])));

        $role = ResolveWorkspace::roleFor($user, $workspace);
        if ($role === null || ! $role->can('manageWorkspace') || TwoFactorRequirement::missing($user, $role)) {
            return $back('error', $before, 'permiso');
        }
        $error = self::text($request, 'error');
        $code = self::text($request, 'code');
        if (! self::sameServer($request, $payload)) {
            Log::warning('igr.agent.app_login_other_server', ['workspace' => $workspace->publicId(), 'service' => $service]);

            return $back('error', $before, 'entrada');
        }
        if ($error !== '' || $code === '') {
            return $error === 'access_denied' || $error === '' ? $back('cancelada', $before) : $back('error', $before, 'entrada');
        }

        return $this->current->run($workspace, function () use ($workspace, $user, $payload, $code, $service, $before, $back): RedirectResponse {
            try {
                return $back('ok', $this->finish->handle($workspace, (string) $user->getAuthIdentifier(), $payload, $code)->publicId());
            } catch (AppError $e) {
                Log::warning('igr.agent.app_login_failed', ['reason' => $e->reason, 'http_status' => $e->status, 'service' => $service, 'workspace' => $workspace->publicId()]);

                return $back('error', $before, in_array($e->reason, self::SLOW, true) ? 'lenta' : 'entrada');
            } catch (LockTimeoutException) {
                return $back('error', $before, 'lenta');
            } catch (ValidationException) {
                return $back('error', $before, 'tope');
            }
        });
    }

    public function client(): JsonResponse
    {
        return response()->json(['client_id' => LoginClient::document()] + LoginClient::about() + ['token_endpoint_auth_method' => 'none'])
            ->header('Cache-Control', 'public, max-age=3600');
    }

    /**
     * ¿Contesta el servidor donde mandamos a la persona? Si dice quién es, tiene que ser ese; si prometió decirlo y no lo dice, no vale.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function sameServer(Request $request, array $payload): bool
    {
        $says = self::text($request, 'iss');
        if ($says === '') {
            return ($payload['says_who'] ?? false) !== true;
        }

        return hash_equals(rtrim((string) (((array) ($payload['login'] ?? []))['issuer'] ?? ''), '/'), rtrim($says, '/'));
    }

    private static function text(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? $value : '';
    }
}
