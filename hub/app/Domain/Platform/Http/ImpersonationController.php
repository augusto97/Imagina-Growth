<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\Support\Impersonations;
use App\Domain\Platform\Support\PlatformPanel;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «Entrar como esta persona» desde Plataforma → Clientes y «Volver a mi cuenta» (0.68.0, modulos.md M22). La regla está
 * en `Support\Impersonations`; entrar pide ser de la plataforma con 2FA (EnsurePlatformAdmin y RequirePlatformTwoFactor).
 */
final class ImpersonationController
{
    public function __construct(private readonly Impersonations $impersonations) {}

    /**
     * POST /api/platform/users/{user}/impersonate {reason, workspace_id?}. Responde a dónde ir (`redirect`): el negocio
     * desde el que se pidió si la persona está en él, o el inicio. La SPA carga la página completa.
     */
    public function start(Request $request, string $user): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 401);
        // Solo desde el panel (sesión del navegador), nunca con un token.
        abort_unless($request->hasSession(), 400);
        $target = User::findByPublicId($user) ?? abort(404);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:'.Impersonations::REASON_MIN, 'max:'.Impersonations::REASON_MAX],
            'workspace_id' => ['nullable', 'string', 'max:40'],
        ], [], ['reason' => __('motivo')]);
        if ($request->session()->has(Impersonations::SESSION_KEY)) {
            return response()->json(['message' => __('Ya estás dentro de la cuenta de otra persona. Vuelve a tu cuenta primero.')], 409);
        }
        $refusal = Impersonations::refusal($admin, $target);
        if ($refusal !== null) {
            $message = match ($refusal) {
                'self' => __('Esa es tu propia cuenta.'),
                'platform_admin' => __('No se entra como otra persona que también administra la plataforma.'),
                'no_business' => __('Esta persona todavía no está en ningún negocio: no hay nada que ver con su cuenta.'),
                default => __('Activa la verificación en dos pasos para entrar como otra persona.'),
            };

            return response()->json(['error' => 'impersonation_refused', 'reason' => $refusal, 'message' => $message], 422);
        }
        $landing = self::landing($target, $data['workspace_id'] ?? null);
        $impersonation = $this->impersonations->start($request, $admin, $target, (string) $data['reason']);

        return response()->json([
            'redirect' => $landing,
            'expires_at' => Impersonations::expiresAt($impersonation)->toIso8601String(),
        ], 201);
    }

    /** POST /api/impersonation/leave — «Volver a mi cuenta». Responde a dónde ir (Plataforma → Clientes). */
    public function leave(Request $request): JsonResponse
    {
        if (! $this->impersonations->leave($request)) {
            return response()->json(['message' => __('No estás dentro de la cuenta de otra persona.')], 409);
        }
        $admin = $request->user();
        $home = $admin instanceof User ? Impersonations::workspacesOf($admin)->sortBy('name')->first() : null;

        return response()->json([
            'redirect' => $home instanceof Workspace ? '/w/'.$home->publicId().'/plataforma' : PlatformPanel::path(),
        ]);
    }

    /** El negocio pedido si la persona está en él; si no, el inicio (la SPA elige su primer negocio). */
    private static function landing(User $target, ?string $workspaceId): string
    {
        $ws = $workspaceId !== null ? Workspace::findByPublicId($workspaceId) : null;
        if ($ws instanceof Workspace && Impersonations::workspacesOf($target)->contains(fn (Workspace $w) => $w->is($ws))) {
            return '/w/'.$ws->publicId();
        }

        return '/';
    }
}
