<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Agency\Support\SupportSessions;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Toma el espacio de trabajo de /api/w/{workspace}/..., verifica la membresía
 * (directa, como miembro de la agencia dueña de la cuenta o, desde la 0.44.0, como
 * administrador de la plataforma con una entrada de soporte abierta, `PlatformSupport`) y
 * exige 2FA a owner y admin (modulos.md M01, hub/CLAUDE.md §4). Quien entra por la agencia
 * sin ser miembro directo deja una sesión de soporte auditada (M22). Un negocio cerrado
 * («Cerrar este negocio», 0.34.0, A14) solo le responde al dueño, dentro de los 30 días, lo de
 * `WorkspaceClosure::ALLOWED`; a los demás, `workspace_closed`.
 */
final class ResolveWorkspace
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $workspace = Workspace::findByPublicId((string) $request->route('workspace'));
        if ($user === null || $workspace === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        [$role, , $via] = self::membership($user, $workspace);
        if ($role === null) {
            // 404 y no 403: no se confirma que el espacio de trabajo existe.
            return response()->json(['error' => 'not_found'], 404);
        }
        if (TwoFactorRequirement::missing($user, $role)) {
            return response()->json([
                'error' => 'two_factor_required',
                'message' => __('Activa la verificación en dos pasos para administrar este espacio de trabajo.'),
            ], 403);
        }

        if (WorkspaceClosure::isClosed($workspace)) {
            if (! WorkspaceClosure::withinExport($workspace)) {
                return response()->json(['error' => 'not_found'], 404);
            }
            if (! $role->can('deleteWorkspace') || ! WorkspaceClosure::allows($request)) {
                return response()->json([
                    'error' => 'workspace_closed',
                    'message' => __('Este negocio está cerrado. Solo su dueño puede descargar sus datos o volver a abrirlo.'),
                ], 403);
            }
        }

        $this->current->set($workspace, $role);
        $request->route()?->forgetParameter('workspace');
        if ($via === 'agency') {
            app(SupportSessions::class)->onAgencyAccess($user, $workspace, $request->ip());
        } elseif ($via === 'platform') {
            app(PlatformSupport::class)->keepAlive($user, $workspace);
        }

        // Los mensajes y errores de la petición salen en el idioma del espacio de trabajo.
        return WorkspaceLocale::run($workspace, fn (): Response => $next($request));
    }

    public static function roleFor(User $user, Workspace $workspace): ?WorkspaceRole
    {
        return self::membership($user, $workspace)[0];
    }

    /**
     * El rol, si es miembro directo y por dónde entra.
     *
     * @return array{0: WorkspaceRole|null, 1: bool, 2: 'direct'|'agency'|'platform'|null}
     */
    public static function membership(User $user, Workspace $workspace): array
    {
        $direct = $workspace->users()->whereKey($user->id)->first()?->pivot?->getAttribute('role');
        if (is_string($direct)) {
            return [WorkspaceRole::from($direct), true, 'direct'];
        }
        $accountRole = $user->accounts()->whereKey($workspace->account_id)->first()?->pivot?->getAttribute('role');
        $role = self::roleFrom(null, $accountRole);
        if ($role !== null) {
            return [$role, false, 'agency'];
        }
        // 0.44.0: el administrador de la plataforma solo mientras tenga una entrada de soporte abierta en este negocio.
        if (PlatformSupport::isPlatformAdmin($user) && PlatformSupport::active($user, $workspace) !== null) {
            return [PlatformSupport::ROLE, false, 'platform'];
        }

        return [null, false, null];
    }

    /**
     * El rol efectivo con los roles ya leídos: el de miembro directo gana; si no, el de la cuenta (agencia). Lo usa
     * `/api/me` para resolver todos los espacios de trabajo con dos consultas en vez de dos por espacio.
     */
    public static function roleFrom(mixed $directRole, mixed $accountRole): ?WorkspaceRole
    {
        if (is_string($directRole)) {
            return WorkspaceRole::from($directRole);
        }

        return is_string($accountRole) ? WorkspaceRole::fromAccountRole(AccountRole::from($accountRole)) : null;
    }
}
