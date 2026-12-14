<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Agency\Models\SupportSession;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Http\Middleware\ResolveWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Entrar como soporte a un negocio de un cliente desde Plataforma → Clientes (0.44.0, modulos.md M22). Solo el
 * administrador de la plataforma (EnsurePlatformAdmin) y con la verificación en dos pasos (RequirePlatformTwoFactor
 * para entrar; `PlatformSupport::eligible` en cada petición de adentro). La regla está en `PlatformSupport`.
 */
final class PlatformSupportController
{
    public function __construct(private readonly PlatformSupport $support) {}

    /** GET /api/platform/support — mis entradas abiertas, para verlas y salir desde la plataforma. */
    public function index(Request $request): JsonResponse
    {
        $user = self::actor($request);
        $ids = PlatformSupport::workspaceIds($user);
        $workspaces = Workspace::query()->whereIn('id', $ids)->get()->keyBy('id');
        $sessions = $ids === [] ? collect() : SupportSession::withoutWorkspaceScope()
            ->where('kind', SupportSession::KIND_PLATFORM)->where('user_id', $user->id)->whereIn('workspace_id', $ids)
            ->whereNull('closed_at')->orderByDesc('started_at')->get()->unique('workspace_id');

        return response()->json(['data' => $sessions->map(function (SupportSession $s) use ($workspaces): ?array {
            $ws = $workspaces->get($s->workspace_id);

            return $ws instanceof Workspace ? [
                'workspace_id' => $ws->publicId(),
                'workspace_name' => $ws->name,
                'reason' => $s->reason,
                'started_at' => $s->started_at->toIso8601String(),
                'expires_at' => PlatformSupport::expiresAt($s)->toIso8601String(),
            ] : null;
        })->filter()->values()->all()]);
    }

    /** POST /api/platform/workspaces/{workspace}/support {reason} */
    public function enter(Request $request, string $workspace): JsonResponse
    {
        $user = self::actor($request);
        $model = self::workspace($workspace);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:'.PlatformSupport::REASON_MIN, 'max:'.PlatformSupport::REASON_MAX],
        ], [], ['reason' => __('motivo')]);
        if (WorkspaceClosure::isClosed($model)) {
            return response()->json([
                'message' => __('Este negocio está cerrado: solo su dueño puede descargar sus datos o volver a abrirlo.'),
                'errors' => ['reason' => [__('Este negocio está cerrado: solo su dueño puede descargar sus datos o volver a abrirlo.')]],
            ], 422);
        }
        // Si ya es del equipo o de la agencia dueña, entra como siempre: no hace falta una entrada de soporte.
        [$role, , $via] = ResolveWorkspace::membership($user, $model);
        if ($role !== null && $via !== 'platform') {
            return response()->json(['workspace_id' => $model->publicId(), 'support_session' => null, 'expires_at' => null]);
        }
        $session = $this->support->enter($user, $model, (string) $data['reason'], $request->ip());

        return response()->json([
            'workspace_id' => $model->publicId(),
            'support_session' => $session->publicId(),
            'expires_at' => PlatformSupport::expiresAt($session)->toIso8601String(),
        ], 201);
    }

    /** DELETE /api/platform/workspaces/{workspace}/support — «Salir del soporte». */
    public function leave(Request $request, string $workspace): JsonResponse
    {
        return response()->json(['closed' => $this->support->leave(self::actor($request), self::workspace($workspace))]);
    }

    private static function workspace(string $publicId): Workspace
    {
        return Workspace::findByPublicId($publicId) ?? abort(404);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
