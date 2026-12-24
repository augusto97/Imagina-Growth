<?php

declare(strict_types=1);

namespace App\Domain\Platform\Support;

use App\Domain\Platform\Models\Impersonation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de «Entrar como esta persona» (0.68.0, modulos.md M22): quien administra la plataforma usa la cuenta de
 * una persona de un cliente para ver y hacer lo mismo que ella (sus negocios, su menú, sus permisos y su pantalla).
 *
 * - Solo quien administra la plataforma con la verificación en dos pasos (`PlatformSupport::eligible`), con un motivo,
 *   hacia una persona que no administra la plataforma, que no es ella misma y que tiene al menos un negocio (`refusal`).
 * - La sesión del navegador pasa a ser de la persona (`start`): la misma cookie, con el ID de sesión nuevo, la persona en
 *   la sesión del guard `web` y su huella de contraseña (la de `AuthenticateSession`). No dispara el evento `Login`: ni
 *   «último ingreso» ni el correo de «nuevo equipo» a la persona. En la sesión queda `SESSION_KEY` con la entrada y quién
 *   entró; las sesiones activas siguen siendo las de quien entró (`TrackUserSession` usa `impersonatorIdFrom`).
 * - Cada petición la revisa `Http\ImpersonationGuard` (`resolve`): la entrada debe seguir abierta, con actividad en los
 *   últimos `IDLE_MINUTES` y a menos de `MAX_HOURS` de empezar, y quien entró debe seguir siendo de la plataforma con 2FA.
 *   Si no, se cierra y la sesión vuelve a quien entró (o sale del todo si ya no puede).
 * - «Volver a mi cuenta» (`leave`) cierra la entrada y devuelve la sesión a quien entró.
 * - Todo lo que se haga adentro queda en `audit_logs` con `user_id` = la persona e `impersonator_id` = quien entró
 *   (`RecordAuditLog` lo toma de `CurrentImpersonation`); la entrada y la salida, en cada negocio de la persona
 *   (`support.impersonation_started` y `support.impersonation_ended`), así el dueño lo ve en su registro de actividad.
 * - Adentro no se cambian la contraseña, el correo, la verificación ni las sesiones de la persona, ni se crean negocios,
 *   accesos o tokens que duren más que la entrada (`blocked` y `PlatformSupport::denyNewAccess`).
 */
final class Impersonations
{
    /** En la sesión: `['id' => ID interno de la entrada, 'by' => ID interno de quien entró]`. */
    public const SESSION_KEY = 'igr_impersonation';

    /** Minutos sin actividad que cierran la entrada. */
    public const IDLE_MINUTES = 30;

    /** Horas que dura como máximo una entrada. */
    public const MAX_HOURS = 2;

    public const REASON_MIN = PlatformSupport::REASON_MIN;

    public const REASON_MAX = PlatformSupport::REASON_MAX;

    /** Cómo termina una entrada. */
    public const ENDED_LEFT = 'left';

    public const ENDED_LOGOUT = 'logout';

    public const ENDED_EXPIRED = 'expired';

    public const ENDED_INVALID = 'invalid';

    public function __construct(
        private readonly RecordAuditLog $audit,
        private readonly CurrentImpersonation $current,
    ) {}

    /**
     * ¿Por qué no se puede entrar como esta persona? null si se puede; si no, la clave del motivo: `not_allowed` (quien
     * pide no es de la plataforma con 2FA), `self`, `platform_admin` (la persona también administra la plataforma) o
     * `no_business` (no tiene ningún negocio: no habría nada que ver).
     */
    public static function refusal(User $admin, User $target): ?string
    {
        if (! PlatformSupport::eligible($admin)) {
            return 'not_allowed';
        }
        if ($admin->is($target)) {
            return 'self';
        }
        if (PlatformSupport::isPlatformAdmin($target)) {
            return 'platform_admin';
        }

        return self::workspacesOf($target)->isEmpty() ? 'no_business' : null;
    }

    /**
     * Los negocios de la persona: los suyos directos y los de las cuentas de agencia donde está.
     *
     * @return Collection<int, Workspace>
     */
    public static function workspacesOf(User $user): Collection
    {
        $direct = $user->workspaces()->get();
        $accountIds = $user->accounts()->pluck('accounts.id')->all();
        $viaAccount = $accountIds === [] ? collect() : Workspace::query()->whereIn('account_id', $accountIds)
            ->whereNotIn('id', $direct->modelKeys())->get();

        return $direct->toBase()->concat($viaAccount)->values();
    }

    /** Hasta cuándo vale la entrada si no hay más actividad (lo primero entre la inactividad y el tope). */
    public static function expiresAt(Impersonation $impersonation): Carbon
    {
        $idle = $impersonation->last_seen_at->copy()->addMinutes(self::IDLE_MINUTES);
        $max = $impersonation->started_at->copy()->addHours(self::MAX_HOURS);

        return $idle->lessThan($max) ? $idle : $max;
    }

    /** ¿La entrada sigue abierta (sin cerrar, con actividad reciente y dentro del tope)? */
    public static function isOpen(Impersonation $impersonation): bool
    {
        return $impersonation->ended_at === null && self::expiresAt($impersonation)->isFuture();
    }

    /** El ID interno de quien entró, leído de la sesión (sin revisar nada más); null si la sesión no va como otra persona. */
    public static function impersonatorIdFrom(Request $request): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }
        $data = $request->session()->get(self::SESSION_KEY);
        $by = is_array($data) ? ($data['by'] ?? null) : null;

        return is_string($by) && $by !== '' ? $by : null;
    }

    /**
     * Entra como la persona. La sesión de esta petición pasa a ser de ella; quien llama responde y la SPA vuelve a cargar.
     * La comprobación de `refusal` la hace quien llama.
     */
    public function start(Request $request, User $admin, User $target, string $reason): Impersonation
    {
        $now = now();
        $ip = $request->ip();
        $impersonation = Impersonation::query()->create([
            'impersonator_id' => $admin->id,
            'user_id' => $target->id,
            'reason' => mb_substr(trim($reason), 0, self::REASON_MAX),
            'started_at' => $now,
            'last_seen_at' => $now,
            'ip_hash' => $ip !== null && $ip !== '' ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
        ]);
        $this->current->set($impersonation, $admin);
        $this->record('support.impersonation_started', $impersonation, $target, ['reason' => $impersonation->reason]);

        self::switchTo($request, $target);
        $request->session()->put(self::SESSION_KEY, ['id' => $impersonation->id, 'by' => $admin->id]);

        return $impersonation;
    }

    /**
     * Desde `ImpersonationGuard`, en cada petición que va como otra persona: deja la entrada en `CurrentImpersonation`
     * y anota la actividad (como mucho una escritura por minuto). Si la entrada ya no vale, la cierra, devuelve la sesión
     * a quien entró (o la cierra del todo si ya no puede volver) y devuelve false.
     */
    public function resolve(Request $request): bool
    {
        $data = $request->session()->get(self::SESSION_KEY);
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        $impersonation = is_string($id) ? Impersonation::query()->find($id) : null;
        $admin = $impersonation !== null ? User::query()->find($impersonation->impersonator_id) : null;
        $userId = Auth::guard('web')->id();
        if ($impersonation === null || ! $admin instanceof User || ! PlatformSupport::eligible($admin) || (string) $userId !== $impersonation->user_id) {
            if ($impersonation !== null) {
                $this->end($impersonation, self::ENDED_INVALID);
            }
            $this->restore($request, $admin);

            return false;
        }
        if (! self::isOpen($impersonation)) {
            $this->end($impersonation, self::ENDED_EXPIRED);
            $this->restore($request, $admin);

            return false;
        }
        $this->current->set($impersonation, $admin);
        if (Cache::add('impersonation:'.$impersonation->id.':seen', 1, 60)) {
            $impersonation->forceFill(['last_seen_at' => now()])->save();
        }

        return true;
    }

    /** «Volver a mi cuenta»: cierra la entrada y la sesión vuelve a quien entró. false si la sesión no iba como otra persona. */
    public function leave(Request $request): bool
    {
        $data = $request->session()->get(self::SESSION_KEY);
        if (! is_array($data)) {
            return false;
        }
        $impersonation = $this->current->get() ?? (is_string($data['id'] ?? null) ? Impersonation::query()->find($data['id']) : null);
        $admin = is_string($data['by'] ?? null) ? User::query()->find($data['by']) : null;
        if ($impersonation !== null) {
            $this->end($impersonation, self::ENDED_LEFT);
        }
        $this->restore($request, $admin instanceof User && PlatformSupport::isPlatformAdmin($admin) ? $admin : null);

        return true;
    }

    /** «Cerrar sesión» adentro: cierra la entrada; Fortify cierra después la sesión completa. */
    public function logout(Request $request): void
    {
        $impersonation = $this->current->get();
        if ($impersonation !== null) {
            $this->end($impersonation, self::ENDED_LOGOUT);
        }
        $request->session()->forget(self::SESSION_KEY);
        $this->current->clear();
    }

    /**
     * Lo que no se hace como otra persona aunque su perfil lo permita: su contraseña, su correo, su verificación y lo
     * demás de `/auth` (salvo cerrar sesión, que atiende el guard), sus sesiones, crear negocios o salir de uno (0.81.0),
     * confirmar o cancelar un cambio de correo (0.81.0), aceptar invitaciones,
     * conectar productos del ecosistema o Claude, cerrar o reabrir un negocio y recibir sus notificaciones en este
     * navegador (0.85.0: seguirían llegando después de salir de la entrada). Lo demás de cada negocio lo decide su
     * perfil, y `PlatformSupport::denyNewAccess` frena los tokens, las invitaciones y los cambios de rol.
     */
    public static function blocked(Request $request): bool
    {
        if ($request->is('auth/*', 'api/ecosystem/*', 'api/mcp/*', 'api/invitations/*/accept', 'api/w/*/close', 'api/w/*/reopen')) {
            return true;
        }

        return ! $request->isMethodSafe() && $request->is('api/me/sessions', 'api/me/sessions/*', 'api/me/email', 'api/me/email/*', 'api/me/workspaces/*', 'api/workspaces',
            'api/w/*/inbox/push/subscriptions');
    }

    /** Cierra la entrada y lo deja en el registro de actividad de cada negocio de la persona. */
    private function end(Impersonation $impersonation, string $reason): void
    {
        $now = now();
        $closed = Impersonation::query()->whereKey($impersonation->id)->whereNull('ended_at')
            ->update(['ended_at' => $now, 'end_reason' => $reason, 'last_seen_at' => $now]);
        if ($closed === 0) {
            return;
        }
        $target = User::query()->find($impersonation->user_id);
        $admin = User::query()->find($impersonation->impersonator_id);
        if ($target instanceof User && $admin instanceof User) {
            $this->current->set($impersonation, $admin);
            $minutes = max(1, (int) round($impersonation->started_at->diffInSeconds($now) / 60));
            $this->record('support.impersonation_ended', $impersonation, $target, ['minutes_inside' => $minutes, 'ended' => $reason]);
        }
        $this->current->clear();
    }

    /**
     * La sesión vuelve a quien entró. Sin quien entró (o si ya no es de la plataforma con 2FA), sale del todo: nunca se
     * queda adentro como la otra persona.
     */
    private function restore(Request $request, ?User $admin): void
    {
        $request->session()->forget(self::SESSION_KEY);
        $this->current->clear();
        if ($admin instanceof User && PlatformSupport::eligible($admin)) {
            self::switchTo($request, $admin);

            return;
        }
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Auth::forgetGuards();
    }

    /**
     * La sesión pasa a esta persona sin el evento `Login` (como hace `SessionGuard::login` por dentro): el ID de sesión
     * cambia, la huella de la contraseña es la suya y se olvida la contraseña confirmada de antes.
     */
    private static function switchTo(Request $request, User $user): void
    {
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard) {
            return;
        }
        $session = $request->session();
        $session->migrate(true);
        $session->put($guard->getName(), $user->getAuthIdentifier());
        $session->forget(['auth.password_confirmed_at', 'login.id', 'login.remember']);
        $password = $user->getAuthPassword();
        if (is_string($password) && $password !== '') {
            $session->put('password_hash_web', $guard->hashPasswordForCookie($password));
        } else {
            $session->forget('password_hash_web');
        }
        // Los guards guardan a la persona de la petición; sin esto, el resto de la petición seguiría con la de antes.
        Auth::forgetGuards();
        Auth::guard('web')->setUser($user);
    }

    /**
     * La entrada y la salida en el registro de actividad de cada negocio de la persona, como ella y con quien entró.
     *
     * @param  array<string, mixed>  $changes
     */
    private function record(string $action, Impersonation $impersonation, User $target, array $changes): void
    {
        DB::transaction(function () use ($action, $impersonation, $target, $changes): void {
            foreach (self::workspacesOf($target) as $ws) {
                $this->audit->handle($action, $impersonation, $changes, (string) $ws->id, (string) $ws->account_id, (string) $target->id);
            }
        });
    }
}
