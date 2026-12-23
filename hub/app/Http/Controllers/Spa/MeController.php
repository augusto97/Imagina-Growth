<?php

declare(strict_types=1);

namespace App\Http\Controllers\Spa;

use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Platform\Support\CurrentImpersonation;
use App\Domain\Platform\Support\Impersonations;
use App\Domain\Platform\Support\PlatformSupport;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Domain\Workspaces\Support\EmailChange;
use App\Domain\Workspaces\Support\MenuNotice;
use App\Domain\Workspaces\Support\NavTools;
use App\Domain\Workspaces\Support\TwoFactorRequirement;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Http\Controllers\Spa\Concerns\Presenters;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\AppVersion;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/me: la persona, su 2FA y sus espacios de trabajo con el rol efectivo. */
final class MeController
{
    public function __invoke(Request $request, WorkspaceFeatures $features): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Los roles salen de las dos membresías ya cargadas (directa y por cuenta), no de dos consultas por espacio:
        // una agencia con 40 clientes hacía más de 200 consultas en cada carga del panel.
        $direct = $user->workspaces()->get();
        $accountRoles = $user->accounts()->get()->mapWithKeys(fn ($a) => [(string) $a->getKey() => $a->getRelationValue('pivot')?->getAttribute('role')]);
        $viaAgency = Workspace::query()->whereIn('account_id', $accountRoles->keys())->whereNotIn('id', $direct->modelKeys())->get();
        // 0.44.0: los negocios donde el administrador de la plataforma tiene una entrada de soporte abierta.
        $supportIds = PlatformSupport::workspaceIds($user);
        $viaPlatform = $supportIds === [] ? new EloquentCollection : Workspace::query()->whereIn('id', $supportIds)
            ->whereNotIn('id', [...$direct->modelKeys(), ...$viaAgency->modelKeys()])->get();
        $platform = array_flip(array_map('strval', $viaPlatform->modelKeys()));

        $all = $direct->concat($viaAgency)->concat($viaPlatform)->values();
        $computed = $features->forMany($all);
        $billing = Presenters::billingFor($all);
        // «Fijar en el menú» (0.15.0): lo de la persona en todos sus espacios, en una consulta.
        $ids = array_values($all->map(fn (Workspace $ws) => (string) $ws->id)->all());
        $pins = NavTools::pins((string) $user->getKey(), $ids);
        // Llamadas de WhatsApp (0.35.0) de todos los espacios en una consulta, no una por espacio.
        $calls = CallingAccount::forWorkspaces($ids);
        $workspaces = $all
            ->map(function (Workspace $ws) use ($accountRoles, $computed, $billing, $pins, $calls, $platform): ?array {
                $directRole = $ws->relationLoaded('pivot') ? $ws->getRelationValue('pivot')?->getAttribute('role') : null;
                $viaPlatform = isset($platform[(string) $ws->id]);
                $role = $viaPlatform ? PlatformSupport::ROLE
                    : (ResolveWorkspace::roleFrom($directRole, $accountRoles->get((string) $ws->account_id)) ?? WorkspaceRole::Viewer);
                // Un negocio cerrado (0.34.0, A14) solo lo ve su dueño y solo dentro de los 30 días para descargar o reabrirlo.
                if (WorkspaceClosure::isClosed($ws) && (! $role->can('deleteWorkspace') || ! WorkspaceClosure::withinExport($ws))) {
                    return null;
                }

                return [
                    ...Presenters::workspace($ws, $role, $computed[$ws->id] ?? null, $billing[(string) $ws->id] ?? null, $pins[$ws->id] ?? [], $calls[(string) $ws->id] ?? null),
                    // 0.34.0 (A14): entra por la agencia sin ser del equipo del negocio (la franja «Estás como soporte en…»);
                    // desde la 0.44.0 también como soporte de la plataforma (`support_via`).
                    'support' => ! is_string($directRole),
                    'support_via' => is_string($directRole) ? null : ($viaPlatform ? 'platform' : 'agency'),
                ];
            })
            ->filter()
            ->sortBy('name')
            ->values();

        return response()->json([
            'user' => [
                'id' => $user->publicId(),
                'name' => $user->name,
                'email' => $user->email,
                'locale' => $user->locale,
                'two_factor_enabled' => $user->hasTwoFactorEnabled(),
                'two_factor_pending' => ($user->getAttributes()['two_factor_secret'] ?? null) !== null && ! $user->hasTwoFactorEnabled(),
                // 0.81.0: la plataforma le quitó la 2FA; se le pide activarla otra vez, con cualquier rol.
                'two_factor_reset' => TwoFactorRequirement::resetPending($user),
                // 0.81.0: el correo nuevo que falta confirmar (Mi cuenta).
                'pending_email' => EmailChange::pending($user),
                'is_platform_admin' => $user->is_platform_admin,
                // 0.20.0: el aviso de que el menú cambió, solo para quien usó el menú de antes (MenuNotice).
                'menu_notice' => MenuNotice::pending($user),
            ],
            'workspaces' => $workspaces,
            // 0.44.1: una cuenta para el revisor de Meta o Google no ve la pantalla que obliga a activar la 2FA.
            'require_two_factor' => TwoFactorRequirement::requiredFor($user),
            // 0.68.0: quien administra la plataforma entró como esta persona (la franja «Estás dentro como…»).
            'impersonation' => $this->impersonation($user),
            // 0.84.0: una pestaña abierta durante una actualización se entera y ofrece «Actualizar» (app/AppNotice.tsx).
            'version' => AppVersion::current(),
        ]);
    }

    /** @return array{id: string, by: string, user: string, started_at: string, expires_at: string, needs_two_factor: bool}|null */
    private function impersonation(User $user): ?array
    {
        $current = app(CurrentImpersonation::class);
        $impersonation = $current->get();
        $by = $current->impersonator();
        if ($impersonation === null || $by === null) {
            return null;
        }

        return [
            'id' => (string) $impersonation->getKey(),
            'by' => (string) $by->name,
            'user' => (string) $user->name,
            'started_at' => $impersonation->started_at->toIso8601String(),
            'expires_at' => Impersonations::expiresAt($impersonation)->toIso8601String(),
            // Si la persona entrara ella misma, la app le pediría activar la verificación en dos pasos.
            'needs_two_factor' => TwoFactorRequirement::pendingFor($user),
        ];
    }
}
