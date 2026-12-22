<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Support;

use App\Domain\Api\Models\ApiClient;
use App\Domain\Api\Support\ApiContext;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * El token y el espacio de trabajo de la sesión MCP. Los pone AuthenticateApiClient (con el
 * módulo `mcp`) antes de que el servidor atienda la llamada.
 */
final class McpContext
{
    public static function client(): ?ApiClient
    {
        $client = request()->attributes->get(ApiContext::ATTRIBUTE);

        return $client instanceof ApiClient ? $client : null;
    }

    public static function can(string $scope): bool
    {
        return self::client()?->can($scope) ?? false;
    }

    public static function workspace(): Workspace
    {
        return app(CurrentWorkspace::class)->get();
    }

    /** Error de alcance o null si el token lo tiene. */
    public static function deny(string $scope): ?Response
    {
        return self::can($scope) ? null : Response::error(__('Este token no tiene el alcance «:scope». Créalo de nuevo en API e integraciones con ese alcance.', ['scope' => $scope]));
    }

    /**
     * Una página de una lista (0.81.0): las filas de `page` (desde 1), cuántas hay en total y la página que sigue, o null
     * si ya no hay más.
     *
     * @template T
     *
     * @param  Collection<int, T>  $rows  las de la página, ya cortadas
     * @return array{total: int, page: int, next_page: int|null}
     */
    public static function paging(Collection $rows, int $total, int $page, int $limit): array
    {
        return ['total' => $total, 'page' => $page, 'next_page' => $rows->isNotEmpty() && $page * $limit < $total ? $page + 1 : null];
    }

    public static function page(Request $request): int
    {
        return max(1, min(1000, (int) ($request->get('page') ?? 1)));
    }

    /**
     * El rol hoy de la persona de una conexión con OAuth (0.70.0); null con un token sin persona (los que se crean en
     * API e integraciones) o si ya no es parte del negocio.
     */
    public static function role(): ?WorkspaceRole
    {
        $userId = self::client()?->user_id;
        $user = $userId !== null ? User::query()->find($userId) : null;
        if (! $user instanceof User) {
            return null;
        }
        [$role, , $via] = ResolveWorkspace::membership($user, self::workspace());

        return $via === 'platform' ? null : $role;
    }

    public static function panelUrl(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/w/'.self::workspace()->publicId().'/'.ltrim($path, '/');
    }
}
