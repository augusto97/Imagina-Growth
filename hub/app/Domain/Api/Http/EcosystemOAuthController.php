<?php

declare(strict_types=1);

namespace App\Domain\Api\Http;

use App\Domain\Api\Actions\ConnectEcosystemProduct;
use App\Domain\Api\Support\EcosystemAuthorization;
use App\Domain\Api\Support\EcosystemPresets;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Webhooks\Http\WebhookPresenter;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * El lado público de «conectar un producto de Imagina sin copiar el token» (0.34.0, A14; docs/api-publica.md §8.1).
 * Sin sesión ni CSRF (routes/public/ecosystem.php).
 *
 * - `GET /oauth/ecosystem/authorize`: valida lo que manda el producto y lleva a la persona a la pantalla de
 *   consentimiento de la SPA (`/conectar-producto`). Un producto o una URL de vuelta que no sirven nunca redirigen
 *   afuera; lo demás mal vuelve al producto con `error=invalid_request`.
 * - `POST /oauth/ecosystem/token`: canjea el código (`authorization_code`, PKCE S256) por el token del producto y, si
 *   lo pidió, el webhook con su secreto. Errores de RFC 6749 §5.2 y `Cache-Control: no-store`.
 */
final class EcosystemOAuthController
{
    public function authorize(Request $request): RedirectResponse
    {
        $check = EcosystemAuthorization::request($request->query());
        $home = rtrim((string) config('app.url'), '/');
        if (! $check['ok']) {
            if ($check['redirect'] === null) {
                return redirect()->to($home.'/conectar-producto?error='.$check['error']);
            }

            return redirect()->to(EcosystemAuthorization::redirectWith($check['redirect'], ['error' => $check['error'], 'state' => $check['state']]));
        }
        $params = [
            'client_id' => $check['preset'], 'redirect_uri' => $check['redirect_uri'], 'state' => $check['state'],
            'code_challenge' => $check['challenge'], 'code_challenge_method' => 'S256', 'webhook_url' => $check['webhook_url'],
        ];

        return redirect()->to($home.'/conectar-producto?'.http_build_query(array_filter($params, fn ($v) => $v !== null), '', '&', PHP_QUERY_RFC3986));
    }

    public function token(Request $request, EcosystemAuthorization $codes, ConnectEcosystemProduct $connect, Entitlements $entitlements, CurrentWorkspace $current): JsonResponse
    {
        if ($request->input('grant_type') !== 'authorization_code') {
            return self::error('unsupported_grant_type', __('Solo se acepta authorization_code.'));
        }
        $preset = $request->input('client_id');
        $code = $request->input('code');
        $redirect = $request->input('redirect_uri');
        $verifier = $request->input('code_verifier');
        if (! is_string($preset) || ! isset(EcosystemPresets::ALL[$preset])) {
            return self::error('invalid_client', __('El producto no existe.'), 401);
        }
        if (! is_string($code) || ! is_string($redirect) || ! is_string($verifier)) {
            return self::error('invalid_request', __('Faltan code, redirect_uri o code_verifier.'));
        }
        $grant = $codes->redeem($code, $preset, $redirect, $verifier);
        $workspace = $grant !== null ? Workspace::query()->find($grant['workspace_id']) : null;
        $user = $grant !== null ? User::query()->find($grant['user_id']) : null;
        if ($grant === null || $workspace === null || $user === null) {
            Log::notice('igr.api.ecosystem_invalid_grant', ['preset' => $preset]);

            return self::error('invalid_grant', __('El código no es válido, venció o ya se usó.'));
        }
        // Quien aprobó tiene que seguir pudiendo conectar productos y el plan, incluir la API.
        $role = ResolveWorkspace::roleFor($user, $workspace);
        if ($role === null || ! $role->can('manageApi') || $workspace->status === WorkspaceClosure::STATUS || ! $entitlements->allows($workspace, 'api')) {
            return self::error('invalid_grant', __('La persona que autorizó ya no puede conectar productos en ese negocio, o su plan no incluye la API.'));
        }

        return $current->run($workspace, function () use ($connect, $workspace, $user, $preset, $grant): JsonResponse {
            try {
                $result = $connect->handle($workspace->id, $preset, (string) $user->getAuthIdentifier(), $grant['webhook_url'], ConnectEcosystemProduct::VIA_AUTHORIZATION, lenientWebhook: true);
            } catch (ValidationException $e) {
                // P. ej. el tope de tokens activos del negocio.
                return self::error('invalid_grant', (string) (collect($e->errors())->flatten()->first() ?? __('No se pudo conectar el producto.')));
            }

            return new JsonResponse([
                'access_token' => $result['token'],
                'token_type' => 'Bearer',
                'scope' => implode(' ', (array) $result['client']->scopes),
                'workspace' => ['id' => $workspace->publicId(), 'name' => $workspace->name],
                'api_base' => rtrim((string) config('app.url'), '/').'/api/v1',
                'webhook' => $result['webhook'] !== null ? WebhookPresenter::subscription($result['webhook']) + ['secret' => $result['secret']] : null,
                'webhook_error' => $result['webhook_error'],
            ], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        });
    }

    private static function error(string $code, string $description, int $status = 400): JsonResponse
    {
        return new JsonResponse(['error' => $code, 'error_description' => $description], $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }
}
