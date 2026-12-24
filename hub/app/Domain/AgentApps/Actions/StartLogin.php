<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Actions;

use App\Domain\AgentApps\Login\LoginClient;
use App\Domain\AgentApps\Login\LoginDiscovery;
use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\AgentApps\Support\AppLimits;
use App\Domain\Connections\Support\OAuthStates;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Client\OAuth\WwwAuthenticateChallenge;
use SensitiveParameter;

/**
 * Entrar a una app con la cuenta de la persona (0.90.0, docs/diseno/conexiones-abiertas.md §4.2): averigua dónde se entra, se identifica allá y
 * arma la dirección a la que se manda a la persona. Vuelve a `/oauth/apps/callback` (`AppLoginCallbackController`), que termina con `FinishLogin`.
 *
 * Todo lo que hace falta para terminar va cifrado en el `state` de un solo uso (`OAuthStates`), amarrado a la persona y al negocio.
 */
final class StartLogin
{
    /** La clave de este flujo en `OAuthStates`. */
    public const STATE = 'agent_app';

    public function __construct(private readonly OAuthStates $states) {}

    /**
     * @param  AgentApp|null  $app  a la que se vuelve a entrar
     * @return string la dirección de la app
     *
     * @throws AppError
     */
    public function handle(Workspace $workspace, string $userId, #[SensitiveParameter] string $url, string $service, ?AgentApp $app = null): string
    {
        if ($app === null && AppLimits::connected($workspace->id) >= AppLimits::apps()) {
            throw ValidationException::withMessages(['link' => __('Ya tienes :max apps conectadas, que es el tope. Desconecta una que no uses.', ['max' => AppLimits::apps()])]);
        }
        $deadline = Deadline::in(AppClient::seconds());
        $server = LoginDiscovery::find($url, self::challenge($url, $deadline), $deadline) ?? throw new AppError('no_login');
        $us = LoginClient::register($server, $deadline);
        [$verifier, $challenge] = OAuthStates::pkce();
        $state = $this->states->issue($workspace->id, $userId, self::STATE, [
            'app' => $app?->id, 'url' => $url, 'service' => $service, 'code_verifier' => $verifier, 'says_who' => $server->saysWho,
            'login' => $us + ['token_endpoint' => $server->tokenEndpoint, 'revoke_endpoint' => $server->revocationEndpoint, 'issuer' => $server->issuer, 'resource' => $server->resource, 'scope' => $server->scope],
        ]);

        return LoginClient::authorizeUrl($server, $us['client_id'], $state, $challenge);
    }

    /** Lo que dice la app al no dejarnos entrar: ahí viene dónde se entra. */
    private static function challenge(#[SensitiveParameter] string $url, Deadline $deadline): ?WwwAuthenticateChallenge
    {
        $client = new AppClient(new AppAccess($url), null, $deadline);
        try {
            $client->tools();
        } catch (AppError $e) {
            if (! $e->needsAccess()) {
                throw $e;
            }

            return $e->challenge;
        } finally {
            $client->close();
        }

        return null; // deja ver lo que hace sin entrar, pero puede pedir la cuenta para hacerlo
    }
}
