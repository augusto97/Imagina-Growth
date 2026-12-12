<?php

declare(strict_types=1);

namespace App\Domain\Api;

use App\Domain\Api\Http\McpAuthorizationController;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;

/**
 * API pública v1 y servidor MCP (modulos.md M19): tokens por espacio de trabajo con
 * alcances, documentación OpenAPI con Scramble (solo para quien administra la API) y las
 * pantallas de «API e integraciones». El servidor MCP también acepta OAuth (Laravel Passport, 0.34.0, A14): sus rutas
 * van en routes/ai.php, no las de Passport.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::ignoreRoutes();
        $this->app->when(McpAuthorizationController::class)->needs(StatefulGuard::class)->give(fn () => Auth::guard('web'));
    }

    public function boot(): void
    {
        // OAuth del servidor MCP: un solo alcance (`mcp:use`), tokens de una hora que Claude renueva y la pantalla para
        // aprobar en la SPA (/conectar-mcp).
        Passport::tokensCan([Registrar::OAUTH_SCOPE => (string) __('Usar el servidor MCP de Imagina Growth')]);
        Passport::defaultScopes([Registrar::OAUTH_SCOPE]);
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::authorizationView(fn () => redirect()->to('/conectar-mcp'));

        // La documentación (/api/docs) la ve quien puede administrar la API en algún espacio de trabajo.
        Gate::define('viewApiDocs', fn (?User $user): bool => $user !== null && DB::table('workspace_user')
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('role', array_map(fn (WorkspaceRole $r) => $r->value, array_filter(WorkspaceRole::cases(), fn (WorkspaceRole $r) => $r->can('manageApi'))))
            ->exists());

        if (class_exists(Scramble::class)) {
            // En /api/docs: /docs/* lo atiende la SPA (routes/web.php).
            Scramble::configure()
                ->expose(ui: 'api/docs', document: 'api/docs.json')
                ->routes(fn (Route $route): bool => str_starts_with($route->uri, 'api/v1/') && ! $route->isFallback)
                ->withDocumentTransformers(function (OpenApi $openApi): void {
                    $openApi->info->setDescription((string) __('API pública de Imagina Growth. Autenticación con un token del espacio de trabajo (`Authorization: Bearer igr_…`) creado en «API e integraciones». Cada token tiene alcances; los errores vienen como `{"error": {"code", "message", "fields"}}`. Guía completa: docs/api-publica.md.'));
                    $openApi->secure(SecurityScheme::http('bearer'));
                });
        }
    }
}
