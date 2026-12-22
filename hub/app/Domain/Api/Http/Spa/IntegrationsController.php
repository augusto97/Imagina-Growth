<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\Spa;

use App\Domain\Api\Actions\ConnectEcosystemProduct;
use App\Domain\Api\Actions\IssueApiToken;
use App\Domain\Api\Models\ApiClient;
use App\Domain\Api\Support\ApiMeter;
use App\Domain\Api\Support\ClientResolver;
use App\Domain\Api\Support\EcosystemAuthorization;
use App\Domain\Api\Support\EcosystemPresets;
use App\Domain\Api\Support\Scopes;
use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\ImaginaBase\Models\BaseConnection;
use App\Domain\ImaginaBase\Models\BaseSync;
use App\Domain\ImaginaProposals\Models\ProposalConnection;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Webhooks\Http\WebhookPresenter;
use App\Domain\Webhooks\Support\WebhookEvents;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Support\Net\SafeUrl;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pantalla «API e integraciones» (M19): resumen, tokens y las integraciones del ecosistema.
 * Solo quien puede `manageApi` (dueño y administrador).
 */
final class IntegrationsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET integrations */
    public function overview(Entitlements $entitlements, ClientResolver $resolver): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $workspace = $this->current->get();
        $base = rtrim((string) config('app.url'), '/');
        $active = ApiClient::query()->whereNull('revoked_at')->whereNotNull('preset')->orderByDesc('created_at')->get(['id', 'preset', 'created_at', 'last_used_at'])->groupBy('preset');
        $connectUrls = (array) config('igr.api.ecosystem.connect_urls', []);
        $links = ['base' => self::baseLink(), 'proposals' => self::proposalsLink()];

        return new JsonResponse([
            'plan' => ['api' => $entitlements->allows($workspace, 'api'), 'mcp' => $entitlements->allows($workspace, 'mcp')],
            'rate_limit_per_minute' => $resolver->perMinute($workspace),
            'requests_this_month' => ApiMeter::count($workspace),
            'base_url' => $base.'/api/v1',
            'mcp_url' => $base.'/api/mcp',
            'docs_url' => $base.'/api/docs',
            'scopes' => Scopes::ALL,
            'default_scopes' => Scopes::DEFAULT,
            'events' => WebhookEvents::GROUPS,
            // Ecosistema primero (0.34.0, A14): si está conectado, desde cuándo y su último uso, y dónde empieza
            // «Conectar» en el producto (si su equipo ya lo tiene; sin eso, se conecta desde el producto o a mano).
            'ecosystem' => array_map(function (string $key, array $p) use ($active, $connectUrls, $links): array {
                $clients = $active->get($key) ?? collect();
                $url = is_string($connectUrls[$key] ?? null) && str_starts_with((string) $connectUrls[$key], 'https://') ? (string) $connectUrls[$key] : null;

                $link = $links[$key] ?? null;

                return [
                    'key' => $key, 'name' => $p['name'], 'scopes' => $p['scopes'], 'events' => $p['events'],
                    'way' => EcosystemPresets::WAYS[$key] ?? null,
                    // Conectado también es sincronizar o recibir sus avisos, sin token (0.80.0).
                    'connected' => $clients->isNotEmpty() || $link !== null,
                    'link' => $link,
                    'connections' => $clients->count(),
                    'connected_at' => $clients->min('created_at')?->toIso8601String(),
                    'last_used_at' => $clients->max('last_used_at')?->toIso8601String(),
                    'connect_url' => $url,
                ];
            }, array_keys(EcosystemPresets::ALL), EcosystemPresets::ALL),
            'authorize_url' => $base.'/oauth/ecosystem/authorize',
            'token_url' => $base.'/oauth/ecosystem/token',
        ]);
    }

    /**
     * La sincronización con Imagina Base y su último paso (0.80.0).
     *
     * @return array{status: 'ok'|'error'|'pending', since: string|null, at: string|null, detail: string|null}|null
     */
    private static function baseLink(): ?array
    {
        $connection = BaseConnection::query()->first();
        if ($connection === null) {
            return null;
        }
        $syncs = BaseSync::query()->where('enabled', true)->orderByDesc('last_synced_at')->get();
        $failed = $connection->isActive() ? $syncs->firstWhere('status', 'error') : $connection;
        $last = $syncs->first(fn (BaseSync $s): bool => $s->last_synced_at !== null);

        return [
            'status' => $failed !== null ? 'error' : ($last !== null ? 'ok' : 'pending'),
            'since' => $connection->created_at?->toIso8601String(),
            'at' => $last?->last_synced_at?->toIso8601String(),
            'detail' => $failed !== null ? $failed->last_error : $last?->list_name,
        ];
    }

    /** @return array{status: 'ok'|'error'|'pending', since: string|null, at: string|null, detail: string|null}|null */
    private static function proposalsLink(): ?array
    {
        $c = ProposalConnection::query()->first();

        return $c === null || ! $c->isReady() ? null : ['status' => $c->last_event_at !== null ? 'ok' : 'pending', 'since' => $c->created_at?->toIso8601String(), 'at' => $c->last_event_at?->toIso8601String(), 'detail' => $c->last_result];
    }

    /** GET integrations/tokens */
    public function tokens(): JsonResponse
    {
        Gate::authorize('ws.manageApi');

        $clients = ApiClient::query()->orderByDesc('created_at')->limit(200)->get();
        // Conectados con OAuth (Claude): quién lo conectó, para saber de quién es cada conexión.
        $people = User::query()->whereIn('id', $clients->pluck('user_id')->filter()->unique()->values())->pluck('name', 'id');

        return new JsonResponse(['data' => $clients->map(fn (ApiClient $c) => self::client($c, $c->user_id !== null ? (string) ($people[$c->user_id] ?? '') : null))->values()->all()]);
    }

    /** POST integrations/tokens — el token se muestra una sola vez. */
    public function createToken(Request $request, IssueApiToken $issue): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $this->denyPlatformSupport($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'kind' => ['sometimes', Rule::in(['token', 'mcp'])],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => [Rule::in(Scopes::ALL)],
        ]);
        if (ApiClient::query()->whereNull('revoked_at')->count() >= IssueApiToken::MAX_ACTIVE) {
            return new JsonResponse(['message' => __('Llegaste al máximo de :n tokens activos. Revoca los que no uses.', ['n' => IssueApiToken::MAX_ACTIVE])], 422);
        }
        [$client, $plain] = $issue->handle($this->current->id(), (string) $data['name'], (string) ($data['kind'] ?? 'token'), array_values($data['scopes']), $request->user()?->getAuthIdentifier());

        return new JsonResponse(['data' => self::client($client), 'token' => $plain], 201);
    }

    /** DELETE integrations/tokens/{client} */
    public function revokeToken(string $client, IssueApiToken $issue): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $model = ApiClient::findByPublicId($client) ?? abort(404);
        $issue->revoke($model);

        return new JsonResponse(['data' => self::client($model->refresh())]);
    }

    /**
     * POST integrations/ecosystem/{preset} — «Conectar a mano» un producto de Imagina: token con sus alcances y, si tiene
     * eventos y se da la URL, el webhook. El token se muestra una sola vez.
     */
    public function connectPreset(Request $request, string $preset, ConnectEcosystemProduct $connect): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $this->denyPlatformSupport($request);
        isset(EcosystemPresets::ALL[$preset]) || abort(404);
        $data = $request->validate(['webhook_url' => ['nullable', 'url', 'max:500']]);
        $userId = $request->user()?->getAuthIdentifier();
        $result = $connect->handle($this->current->id(), $preset, is_string($userId) ? $userId : null, $data['webhook_url'] ?? null, ConnectEcosystemProduct::VIA_MANUAL);

        return new JsonResponse([
            'data' => self::client($result['client']), 'token' => $result['token'],
            'webhook' => $result['webhook'] !== null ? WebhookPresenter::subscription($result['webhook']) : null, 'secret' => $result['secret'],
        ], 201);
    }

    /**
     * POST integrations/ecosystem/{preset}/authorize — la persona aprueba que el producto se conecte a este negocio
     * (0.34.0, A14; docs/api-publica.md §8.1). Deja el código de un solo uso y devuelve la URL de vuelta al producto.
     * El token sale solo cuando el producto canjea el código (`POST /oauth/ecosystem/token`).
     */
    public function authorizePreset(Request $request, string $preset, EcosystemAuthorization $codes, Entitlements $entitlements, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        $this->denyPlatformSupport($request);
        isset(EcosystemPresets::ALL[$preset]) || abort(404);
        $check = EcosystemAuthorization::request(['client_id' => $preset] + $request->only(['redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'webhook_url']));
        if (! $check['ok']) {
            throw ValidationException::withMessages(['redirect_uri' => __('El enlace para conectar no es válido. Vuelve a empezar desde el producto.')]);
        }
        $workspace = $this->current->get();
        if (! $entitlements->allows($workspace, 'api')) {
            throw ValidationException::withMessages(['workspace' => __('El plan de este negocio no incluye la API. Cambia de plan para conectar productos.')]);
        }
        if ($check['webhook_url'] !== null && ($problem = SafeUrl::problem($check['webhook_url'])) !== null) {
            throw ValidationException::withMessages(['webhook_url' => $problem]);
        }
        $userId = (string) $request->user()?->getAuthIdentifier();
        $code = $codes->issue($this->current->id(), $userId, $preset, $check['redirect_uri'], $check['challenge'], $check['webhook_url']);
        $audit->handle('integration.ecosystem_authorized', null, ['preset' => $preset, 'host' => parse_url($check['redirect_uri'], PHP_URL_HOST), 'webhook' => $check['webhook_url'] !== null], $this->current->id());

        return new JsonResponse(['redirect_url' => EcosystemAuthorization::redirectWith($check['redirect_uri'], ['code' => $code, 'state' => $check['state']])]);
    }

    /** DELETE integrations/ecosystem/{preset} — revoca los tokens del producto y borra sus webhooks. */
    public function disconnectPreset(string $preset, ConnectEcosystemProduct $connect): JsonResponse
    {
        Gate::authorize('ws.manageApi');
        isset(EcosystemPresets::ALL[$preset]) || abort(404);

        return new JsonResponse(['revoked' => $connect->disconnect($this->current->id(), $preset)]);
    }

    /** @return array<string, mixed> */
    public static function client(ApiClient $c, ?string $connectedBy = null): array
    {
        return [
            'id' => $c->publicId(),
            'name' => $c->name,
            'kind' => $c->kind,
            'preset' => $c->preset,
            'scopes' => array_values((array) $c->scopes),
            'token_prefix' => $c->token_prefix,
            'last_used_at' => $c->last_used_at?->toIso8601String(),
            'revoked_at' => $c->revoked_at?->toIso8601String(),
            'created_at' => $c->created_at?->toIso8601String(),
            'oauth' => $c->oauth_client_id !== null,
            'connected_by' => $connectedBy,
        ];
    }

    /** 0.67.0 (D6): desde el soporte de la plataforma no se crean tokens ni conexiones que duran más que la entrada. */
    private function denyPlatformSupport(Request $request): void
    {
        $user = $request->user();
        if ($user instanceof User) {
            PlatformSupport::denyNewAccess($user, $this->current->get());
        }
    }
}
