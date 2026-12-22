<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Api\Support\McpOAuthTokens;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\UserSession;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Ingest\Enrichment\DeviceDetector;
use App\Providers\SecurityAuthServiceProvider;
use App\Support\Auth\DeviceTrust;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * **La** regla de lo que pasa con una cuenta cuando algo la toca (0.67.0, auditoría de seguridad A2, A4, A8, A11, A19).
 * La llaman los listeners de `SecurityAuthServiceProvider` y `Http\Middleware\AuthRouteLimits`:
 *
 * - `loggedIn()`: marca el navegador (`DeviceTrust`) y avisa por correo si es un equipo nuevo (sin la marca y sin una
 *   sesión con ese navegador y ese sistema en los últimos `UserSessions::KEEP_DAYS` días; una cuenta de menos de una hora
 *   no recibe el aviso).
 * - `passwordChanged()`: cambiar o restablecer la contraseña cierra las demás sesiones (también las de «recordarme»),
 *   desconecta las aplicaciones conectadas con OAuth, vacía los topes de esa cuenta (el dueño entra aunque un atacante los
 *   haya llenado), avisa y queda en el registro. Este equipo sigue dentro (`keepThisDevice`). También cancela un cambio de
 *   correo sin confirmar (0.81.0, `EmailChange`).
 * - `kickOut()` (0.81.0): cierra **todas** sus sesiones y desconecta las aplicaciones, cuando la plataforma le quita la 2FA.
 * - `closeOtherSessions()`: lo mismo desde «Cerrar las demás sesiones», sin aviso.
 * - `loginFailed()`, `twoFactorFailed()` y `passwordCheckFailed()`: cuentan los fallos. Al `FAILURES` fallo en la ventana
 *   del contador: el ingreso queda en el registro; la 2FA corta el reto (vuelve a pedir la contraseña) y avisa; la
 *   confirmación de contraseña cierra esa sesión, cambia el token de «recordarme» y avisa.
 *
 * Nada de esto guarda contraseñas, códigos ni la IP completa (solo `UserSessions::ipHint`).
 */
final class AccountSecurity
{
    /** Fallos seguidos que disparan la acción. */
    public const FAILURES = 10;

    public function __construct(
        private readonly UserSessions $sessions,
        private readonly RecordAuditLog $audit,
        private readonly DeviceDetector $devices,
    ) {}

    public function loggedIn(User $user, Request $request): void
    {
        $known = DeviceTrust::knows($request, $user->id);
        DeviceTrust::remember($request, $user->id);
        $created = $user->getAttribute('created_at');
        if ($known || ($created instanceof \DateTimeInterface && $created > now()->subHour())) {
            return;
        }
        $device = $this->devices->detect(Str::limit((string) $request->userAgent(), 512, ''));
        $seen = UserSession::query()->where('user_id', $user->id)
            ->where('browser', Str::limit($device['browser'], 40, ''))->where('os', Str::limit($device['os'], 40, ''))
            ->where('last_seen_at', '>=', now()->subDays(UserSessions::KEEP_DAYS))->exists();
        if (! $seen) {
            $user->notify(new SecurityNotice('new_device', $this->where($request)));
        }
    }

    public function loginFailed(User $user, Request $request): void
    {
        $count = $this->bump('login:'.$user->id, 3600);
        if ($count === self::FAILURES) {
            $this->audit->handle('user.login_failures', $user, ['count' => $count, 'network' => (string) UserSessions::ipHint($request->ip())], null, null, $user->id);
        }
    }

    public function twoFactorFailed(User $user, Request $request): void
    {
        $count = $this->bump('2fa:'.$user->id, 86400);
        if ($count < self::FAILURES) {
            return;
        }
        Cache::forget(self::counterKey('2fa:'.$user->id));
        if ($request->hasSession()) {
            // Sin el reto, hay que volver a escribir la contraseña (y eso tiene su propio tope).
            $request->session()->forget(['login.id', 'login.remember']);
        }
        $this->audit->handle('user.two_factor_failures', $user, ['count' => $count, 'network' => (string) UserSessions::ipHint($request->ip())], null, null, $user->id);
        $user->notify(new SecurityNotice('two_factor_failures', $this->where($request)));
    }

    public function twoFactorPassed(User $user): void
    {
        Cache::forget(self::counterKey('2fa:'.$user->id));
    }

    /** La verificación en dos pasos cambió (A11): queda en el registro y le llega un correo a la persona. */
    public function twoFactorChanged(User $user, Request $request, string $kind): void
    {
        match ($kind) {
            'two_factor_enabled' => $this->audit->handle('user.two_factor_enabled', $user, [], null, null, $user->id),
            'two_factor_disabled' => $this->audit->handle('user.two_factor_disabled', $user, [], null, null, $user->id),
            'recovery_codes_regenerated' => $this->audit->handle('user.recovery_codes_regenerated', $user, [], null, null, $user->id),
            'recovery_code_used' => $this->audit->handle('user.recovery_code_used', $user, [], null, null, $user->id),
            default => null,
        };
        if ($kind === 'two_factor_enabled' && $user->two_factor_reset_at !== null) {
            $user->forceFill(['two_factor_reset_at' => null])->save();
        }
        $user->notify(new SecurityNotice($kind, $this->where($request)));
    }

    public function passwordCheckFailed(User $user, Request $request): void
    {
        $count = $this->bump('password:'.$user->id, 3600);
        if ($count < self::FAILURES) {
            return;
        }
        Cache::forget(self::counterKey('password:'.$user->id));
        $where = $this->where($request);
        // `logout()` también cambia el token de «recordarme»: ningún navegador vuelve a entrar con su cookie.
        $guard = Auth::guard('web');
        $guard->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
        $this->audit->handle('user.password_check_failures', $user, ['count' => $count, 'network' => (string) UserSessions::ipHint($request->ip())], null, null, $user->id);
        $user->notify(new SecurityNotice('password_check_failures', $where));
    }

    /** Cambió la contraseña (`$viaReset` = con el enlace del correo, sin sesión). */
    public function passwordChanged(User $user, Request $request, bool $viaReset): void
    {
        $closed = $this->sessions->closeOthers($user, $viaReset ? null : UserSessions::currentId($request));
        $apps = McpOAuthTokens::revokeAllFor($user);
        if (! $viaReset) {
            $this->keepThisDevice($user, $request);
        }
        SecurityAuthServiceProvider::clearAccountLimits($user->id);
        Cache::forget(self::counterKey('2fa:'.$user->id));
        Cache::forget(self::counterKey('password:'.$user->id));
        // Quien pidió cambiar el correo con la contraseña de antes ya no puede terminarlo (0.81.0).
        EmailChange::forget($user);
        $this->audit->handle($viaReset ? 'user.password_reset' : 'user.password_changed', $user, ['sessions' => $closed, 'apps' => $apps], null, null, $user->id);
        $user->notify(new SecurityNotice($viaReset ? 'password_reset' : 'password_changed', $this->where($request)));
    }

    /** @return array{closed: int, apps: int} */
    public function closeOtherSessions(User $user, Request $request): array
    {
        $closed = $this->sessions->closeOthers($user, UserSessions::currentId($request));
        $apps = McpOAuthTokens::revokeAllFor($user);
        $this->keepThisDevice($user, $request);

        return ['closed' => $closed, 'apps' => $apps];
    }

    /**
     * Saca a la persona de todas partes (la plataforma le quitó la 2FA, `ResetTwoFactor`); quien llama lo deja en el registro.
     *
     * @return array{closed: int, apps: int}
     */
    public function kickOut(User $user): array
    {
        return ['closed' => $this->sessions->closeAll($user), 'apps' => McpOAuthTokens::revokeAllFor($user)];
    }

    /**
     * Este equipo sigue dentro tras cambiar la contraseña o el token de «recordarme»: la sesión guarda el hash nuevo (el
     * `AuthenticateSession` de Sanctum no la saca) y, si tenía «Mantener la sesión iniciada», recibe la cookie nueva.
     */
    public function keepThisDevice(User $user, Request $request): void
    {
        $guard = Auth::guard('web');
        if (! $guard instanceof SessionGuard || $guard->id() !== $user->id) {
            return;
        }
        if ($request->hasSession()) {
            $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($user->getAuthPassword()));
        }
        if ($request->cookies->has($guard->getRecallerName()) && (string) $user->getRememberToken() !== '') {
            $jar = $guard->getCookieJar();
            $jar->queue($jar->make(
                $guard->getRecallerName(),
                $user->getAuthIdentifier().'|'.$user->getRememberToken().'|'.$guard->hashPasswordForCookie($user->getAuthPassword()),
                (int) config('auth.guards.web.remember', 43200),
            ));
        }
    }

    /** @return array<string, string> el equipo, la red (dos bloques) y la hora, para los avisos */
    public function where(Request $request): array
    {
        $device = $this->devices->detect(Str::limit((string) $request->userAgent(), 512, ''));
        $label = (string) __(':browser en :os', [
            'browser' => $device['browser'] !== '' ? $device['browser'] : __('Un navegador'),
            'os' => $device['os'] !== '' ? $device['os'] : __('un equipo'),
        ]);

        return array_filter([
            'device' => $label,
            'ip' => (string) UserSessions::ipHint($request->ip()),
            'at' => self::at(),
        ], fn (string $v): bool => $v !== '');
    }

    /** La hora de un aviso: «22/12/2026 14:05 UTC». */
    public static function at(): string
    {
        return now()->format('d/m/Y H:i').' UTC';
    }

    private function bump(string $name, int $seconds): int
    {
        $key = self::counterKey($name);
        Cache::add($key, 0, $seconds);

        return (int) Cache::increment($key);
    }

    private static function counterKey(string $name): string
    {
        return 'igr:auth-fail:'.$name;
    }
}
