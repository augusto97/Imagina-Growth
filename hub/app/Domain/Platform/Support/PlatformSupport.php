<?php

declare(strict_types=1);

namespace App\Domain\Platform\Support;

use App\Domain\Agency\Models\SupportSession;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Http\Middleware\ResolveWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Soporte de la plataforma (0.44.0, modulos.md M22, hub/CLAUDE.md §4): quien administra la plataforma entra a un
 * negocio de un cliente desde Plataforma → Clientes para darle soporte. Es **la** regla de ese acceso:
 *
 * - Solo con `is_platform_admin` y la verificación en dos pasos encendida (`eligible`): sin 2FA no hay entrada.
 * - Entra con un motivo (`enter`): una sesión `support_sessions` de `kind = platform` y la entrada
 *   `support.platform_entered` en el registro de actividad del negocio, que su dueño ve con «Soporte de la plataforma
 *   (nombre)». Lo que haga adentro queda con su nombre como cualquier cambio.
 * - Mientras la sesión esté abierta (`active`: sin `closed_at`, con actividad en los últimos `IDLE_MINUTES` y a menos
 *   de `MAX_HOURS` de la entrada) `ResolveWorkspace` le da el rol `ROLE` (administrador: no paga ni cierra el negocio,
 *   eso se hace desde la plataforma) y `/api/me` le muestra el negocio con `support_via = platform`.
 * - «Salir del soporte» (`leave`) cierra la sesión (`support.platform_left`); si no, vence sola.
 */
final class PlatformSupport
{
    /** Minutos sin actividad que cierran la entrada. */
    public const IDLE_MINUTES = 60;

    /** Horas que dura como máximo una entrada; después se vuelve a entrar con un motivo. */
    public const MAX_HOURS = 8;

    /** El rol adentro: todo lo de administrar el negocio, sin cobros ni cerrarlo. */
    public const ROLE = WorkspaceRole::Admin;

    public const REASON_MIN = 5;

    public const REASON_MAX = 255;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** ¿Puede entrar como soporte de la plataforma? */
    public static function eligible(User $user): bool
    {
        return self::isPlatformAdmin($user) && $user->hasTwoFactorEnabled();
    }

    /** ¿Es del equipo de la plataforma? Se lee de los atributos: un usuario armado en memoria puede no traer la columna. */
    public static function isPlatformAdmin(User $user): bool
    {
        return (bool) ($user->getAttributes()['is_platform_admin'] ?? false);
    }

    /**
     * Desde una entrada de soporte no se crean accesos que duran más que la entrada (0.67.0, auditoría de seguridad D6):
     * tokens de la API, conexiones del ecosistema o de Claude, invitaciones ni cambios de rol. Responde 403 si esta
     * persona está en el negocio solo por el soporte de la plataforma; como miembro directo o de la agencia, no hace nada.
     */
    public static function denyNewAccess(User $user, Workspace $workspace): void
    {
        // 0.68.0: dentro de la cuenta de otra persona tampoco: el token, la conexión o la invitación quedarían a su
        // nombre sin que ella lo hiciera.
        if (CurrentImpersonation::active()) {
            throw new AuthorizationException(__('Mientras entras como otra persona no se crean accesos nuevos (tokens, conexiones, invitaciones ni roles). Vuelve a tu cuenta para hacerlo.'));
        }
        if (! self::isPlatformAdmin($user)) {
            return;
        }
        [, , $via] = ResolveWorkspace::membership($user, $workspace);
        if ($via === 'platform') {
            throw new AuthorizationException(__('Desde el soporte de la plataforma no se crean accesos nuevos (tokens, conexiones, invitaciones ni roles). Pídele al dueño del negocio que lo haga.'));
        }
    }

    /** La entrada abierta de esta persona en este negocio, o null. */
    public static function active(User $user, Workspace $workspace): ?SupportSession
    {
        if (! self::eligible($user)) {
            return null;
        }

        return self::open()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->orderByDesc('started_at')->first();
    }

    /**
     * Los negocios con una entrada abierta de esta persona (IDs internos), para `/api/me`.
     *
     * @return list<string>
     */
    public static function workspaceIds(User $user): array
    {
        if (! self::eligible($user)) {
            return [];
        }

        return array_values(self::open()->where('user_id', $user->id)->distinct()->pluck('workspace_id')->map(fn ($id) => (string) $id)->all());
    }

    /** Hasta cuándo vale la entrada si no hay más actividad (lo primero entre la inactividad y el tope). */
    public static function expiresAt(SupportSession $session): Carbon
    {
        $idle = ($session->ended_at ?? $session->started_at)->copy()->addMinutes(self::IDLE_MINUTES);
        $max = $session->started_at->copy()->addHours(self::MAX_HOURS);

        return $idle->lessThan($max) ? $idle : $max;
    }

    /** Entra con un motivo. Una entrada abierta de antes en el mismo negocio se cierra: cada motivo es una sesión. */
    public function enter(User $user, Workspace $workspace, string $reason, ?string $ip = null): SupportSession
    {
        $now = now();
        $session = DB::transaction(function () use ($user, $workspace, $reason, $ip, $now): SupportSession {
            self::open()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->update(['closed_at' => $now]);

            return SupportSession::withoutWorkspaceScope()->create([
                'workspace_id' => $workspace->id,
                'user_id' => $user->id,
                'kind' => SupportSession::KIND_PLATFORM,
                'reason' => mb_substr(trim($reason), 0, self::REASON_MAX),
                'started_at' => $now,
                'ended_at' => $now,
                'ip_hash' => $ip !== null && $ip !== '' ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
            ]);
        });
        Cache::forget(self::seenKey($user, $workspace));
        $this->audit->handle('support.platform_entered', $session, ['reason' => $session->reason], $workspace->id, (string) $workspace->account_id, $user->id);

        return $session;
    }

    /** Desde ResolveWorkspace: anota la última actividad (como mucho una escritura por minuto). */
    public function keepAlive(User $user, Workspace $workspace): void
    {
        if (Cache::add(self::seenKey($user, $workspace), 1, 60)) {
            self::open()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->update(['ended_at' => now()]);
        }
    }

    /** «Salir del soporte»: cierra la entrada abierta. false si no había ninguna. */
    public function leave(User $user, Workspace $workspace): bool
    {
        $session = self::open()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->orderByDesc('started_at')->first();
        if ($session === null) {
            return false;
        }
        $now = now();
        self::open()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->update(['closed_at' => $now, 'ended_at' => $now]);
        Cache::forget(self::seenKey($user, $workspace));
        $minutes = max(1, (int) round($session->started_at->diffInSeconds($now) / 60));
        $this->audit->handle('support.platform_left', $session, ['minutes_inside' => $minutes], $workspace->id, (string) $workspace->account_id, $user->id);

        return true;
    }

    /** @return Builder<SupportSession> */
    private static function open(): Builder
    {
        return SupportSession::withoutWorkspaceScope()
            ->where('kind', SupportSession::KIND_PLATFORM)
            ->whereNull('closed_at')
            ->where('ended_at', '>=', now()->subMinutes(self::IDLE_MINUTES))
            ->where('started_at', '>=', now()->subHours(self::MAX_HOURS));
    }

    private static function seenKey(User $user, Workspace $workspace): string
    {
        return RedisKey::for($workspace->id, 'psupport:'.$user->id.':seen');
    }
}
