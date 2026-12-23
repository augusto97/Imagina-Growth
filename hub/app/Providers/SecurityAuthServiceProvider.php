<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Api\Support\ApiError;
use App\Domain\Api\Support\KnownBearers;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\AccountSecurity;
use App\Http\Middleware\AuthRouteLimits;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Responses\Auth\FailedPasswordResetResponse;
use App\Http\Responses\Auth\FailedTwoFactorLoginResponse;
use App\Http\Responses\Auth\NeutralPasswordResetLinkResponse;
use App\Support\Auth\DeviceTrust;
use App\Support\Auth\EmailKey;
use App\Support\Auth\FailedAttempt;
use App\Support\Net\ClientIp;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse as FailedTwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Events\PasswordUpdatedViaController;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\LoginRequest as FortifyLoginRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seguridad del ingreso y de las cuentas (0.67.0, auditoría de seguridad, frente A): los limitadores con nombre de todo lo
 * que revisa una contraseña o un código, de lo que crea cuentas, espacios e invitaciones y de lo que llega sin
 * autenticar a la API pública, al MCP y a su OAuth; y los listeners que avisan y cierran sesiones (`AccountSecurity`).
 *
 * Reglas de los topes (hub/CLAUDE.md §2):
 * - Toda clave de red es `ClientIp::key()` (IPv4 tal cual, IPv6 por su /64, en HMAC). Los topes por red son generosos (en
 *   LATAM muchas personas comparten una IPv4 por el CGNAT de los operadores) y van siempre con uno por cuenta o correo.
 * - Los correos van normalizados y en hash (`EmailKey`); el ingreso usa el ID de la cuenta si existe, así que cualquier
 *   forma de escribir el mismo correo cae en el mismo balde.
 * - En el ingreso y la 2FA cuentan solo los fallos (respuesta 422), y los intentos desde un navegador donde la persona ya
 *   entró (`DeviceTrust`) van en otro balde: quien prueba contraseñas no deja fuera al dueño real.
 * - Toda respuesta 429 lleva `Retry-After` y un mensaje en español.
 */
final class SecurityAuthServiceProvider extends ServiceProvider
{
    /** Fallos de ingreso por minuto para un correo desde una red. */
    public const LOGIN_PER_EMAIL_IP = 5;

    /** Fallos de ingreso por minuto desde una red, con cualquier correo. */
    public const LOGIN_PER_IP = 50;

    /** Fallos de ingreso cada 10 minutos para una cuenta, desde cualquier red (aparte para sus navegadores conocidos). */
    public const LOGIN_PER_EMAIL = 20;

    /** Códigos de 2FA fallidos por persona: por minuto, por hora y por día (A4). */
    public const TWO_FACTOR_PER_MINUTE = 5;

    public const TWO_FACTOR_PER_HOUR = 15;

    public const TWO_FACTOR_PER_DAY = 30;

    /** Códigos de 2FA fallidos por minuto desde una red. */
    public const TWO_FACTOR_PER_IP = 20;

    public const PASSWORD_CHECK = 'auth-password-check';

    public const PASSWORD_FORGOT = 'auth-password-forgot';

    public const PASSWORD_RESET = 'auth-password-reset';

    public const REGISTER = 'auth-register';

    public const WORKSPACE_CREATE = 'workspace-create';

    public const INVITATIONS = 'invitations';

    public const API_UNAUTHENTICATED = 'api-unauthenticated';

    public const OAUTH_PUBLIC = 'oauth-public';

    /** Respuestas 401 por minuto desde una red en la API pública y el MCP (tokens malos, A14). */
    public const API_UNAUTHENTICATED_PER_MINUTE = 120;

    /** Clientes de OAuth registrados por día desde una red (B23). */
    public const OAUTH_REGISTER_PER_DAY = 200;

    public function register(): void
    {
        // A9: el ingreso rechaza correos con caracteres invisibles (Fortify resuelve su LoginRequest del contenedor).
        $this->app->bind(FortifyLoginRequest::class, LoginRequest::class);
        // A5: «Olvidé mi contraseña» responde igual exista o no la cuenta, y restablecer con un enlace malo da un solo error.
        $this->app->singleton(SuccessfulPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
        $this->app->singleton(FailedPasswordResetLinkRequestResponse::class, NeutralPasswordResetLinkResponse::class);
        $this->app->singleton(FailedPasswordResetResponseContract::class, FailedPasswordResetResponse::class);
        // A4: un código equivocado siempre es un 422 que cuenta (sin JSON, el de Fortify terminaba en un error 500).
        $this->app->singleton(FailedTwoFactorLoginResponseContract::class, FailedTwoFactorLoginResponse::class);
    }

    public function boot(): void
    {
        $this->limiters();
        $this->listeners();
    }

    /**
     * Vacía los topes por cuenta del ingreso y de la 2FA (al cambiar o restablecer la contraseña): quien los llenó probando
     * contraseñas ya no tiene la buena, y el dueño debe poder entrar desde un equipo nuevo.
     */
    public static function clearAccountLimits(string $userId): void
    {
        foreach (['login-email:u:', 'login-known:u:'] as $prefix) {
            RateLimiter::clear(md5('login'.$prefix.$userId));
        }
        foreach (['2fa-m:', '2fa-h:', '2fa-d:'] as $window) {
            foreach (['known:', 'other:'] as $device) {
                RateLimiter::clear(md5('two-factor'.$window.$device.$userId));
            }
        }
    }

    private function limiters(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $raw = $request->input(Fortify::username());
            $email = is_string($raw) && mb_check_encoding($raw, 'UTF-8') ? mb_strtolower(trim(mb_substr($raw, 0, 255))) : '';
            // El ID de la cuenta, si existe: la base compara igual `ana@x.co` y sus variantes (A9).
            $userId = $email !== '' ? User::query()->where('email', $email)->value('id') : null;
            $account = is_string($userId) ? 'u:'.$userId : 'e:'.EmailKey::key($email);
            $known = is_string($userId) && DeviceTrust::knows($request, $userId);
            $net = ClientIp::key($request);

            return [
                self::failures(Limit::perMinute(self::LOGIN_PER_EMAIL_IP)->by('login:'.$account.'|'.$net), $request),
                self::failures(Limit::perMinute(self::LOGIN_PER_IP)->by('login-ip:'.$net), $request),
                // A8: el balde por cuenta de los navegadores conocidos va aparte; el de los demás lo llena quien ataca.
                self::failures(Limit::perMinutes(10, self::LOGIN_PER_EMAIL)->by(($known ? 'login-known:' : 'login-email:').$account), $request),
            ];
        });

        RateLimiter::for('two-factor', function (Request $request): array {
            $limits = [self::failures(Limit::perMinute(self::TWO_FACTOR_PER_IP)->by('2fa-ip:'.ClientIp::key($request)), $request)];
            $id = $request->hasSession() ? $request->session()->get('login.id') : null;
            if (is_string($id) && $id !== '') {
                $who = (DeviceTrust::knows($request, $id) ? 'known:' : 'other:').$id;
                $limits[] = self::failures(Limit::perMinute(self::TWO_FACTOR_PER_MINUTE)->by('2fa-m:'.$who), $request);
                $limits[] = self::failures(Limit::perHour(self::TWO_FACTOR_PER_HOUR)->by('2fa-h:'.$who), $request);
                $limits[] = self::failures(Limit::perDay(self::TWO_FACTOR_PER_DAY)->by('2fa-d:'.$who), $request);
            }

            return $limits;
        });

        // A3: confirmar la contraseña, cambiarla y cambiar el correo con una sesión abierta.
        RateLimiter::for(self::PASSWORD_CHECK, function (Request $request): array {
            $net = ClientIp::key($request);
            $id = $request->user()?->getAuthIdentifier();
            $who = is_string($id) ? 'u:'.$id : $net;

            return [
                self::wrongPasswords(Limit::perMinute(5)->by('pwd-m:'.$who), $request),
                self::wrongPasswords(Limit::perHour(30)->by('pwd-h:'.$who), $request),
                self::wrongPasswords(Limit::perMinute(30)->by('pwd-ip:'.$net), $request),
            ];
        });

        // A5: pedir el enlace (cada uno es un correo) y usarlo (cada intento revisa el token con bcrypt).
        RateLimiter::for(self::PASSWORD_FORGOT, function (Request $request): array {
            $net = ClientIp::key($request);

            return [
                self::message(Limit::perMinute(5)->by('forgot-ip:'.$net)),
                self::message(Limit::perHour(30)->by('forgot-ip-h:'.$net)),
                self::message(Limit::perHour(3)->by('forgot-mail:'.EmailKey::key($request->input('email')))),
            ];
        });
        RateLimiter::for(self::PASSWORD_RESET, fn (Request $request): array => [
            self::message(Limit::perMinute(10)->by('reset-ip:'.ClientIp::key($request))),
            self::failures(Limit::perHour(10)->by('reset-mail:'.EmailKey::key($request->input('email'))), $request),
        ]);

        // A6: crear cuentas.
        RateLimiter::for(self::REGISTER, function (Request $request): array {
            $net = ClientIp::key($request);

            return [
                self::message(Limit::perMinute(10)->by('register-ip:'.$net)),
                self::message(Limit::perDay(60)->by('register-ip-d:'.$net)),
            ];
        });

        // A7/D4: crear espacios de trabajo (además del tope de cuentas propias de `CreateWorkspace`).
        RateLimiter::for(self::WORKSPACE_CREATE, fn (Request $request): Limit => self::message(
            Limit::perHour(10)->by('ws-create:'.($request->user()?->getAuthIdentifier() ?? ClientIp::key($request)))
        ));

        // A16: invitar, reenviar y cancelar invitaciones, por persona y espacio de trabajo.
        // El negocio sale de la URL (`/api/w/{ws}/…`): este tope corre antes de `ResolveWorkspace`.
        RateLimiter::for(self::INVITATIONS, fn (Request $request): Limit => self::message(
            Limit::perHour(30)->by('invite:'.$request->segment(3).'|'.($request->user()?->getAuthIdentifier() ?? ClientIp::key($request)))
        ));

        // A14: tokens malos en la API pública y el MCP, antes de autenticar (cuentan solo las respuestas 401).
        RateLimiter::for(self::API_UNAUTHENTICATED, fn (Request $request): Limit => KnownBearers::seen($request->bearerToken())
            ? Limit::none()
            : Limit::perMinute(self::API_UNAUTHENTICATED_PER_MINUTE)
                ->by('api-unauth:'.ClientIp::key($request))
                ->after(fn (Response $response): bool => $response->getStatusCode() === 401)
                ->response(fn (Request $request, array $headers): JsonResponse => ApiError::make(429, 'rate_limited', self::tooManyText($headers), headers: $headers)));

        // B23: los metadatos de OAuth del MCP y el registro dinámico de clientes (cada registro crea un cliente).
        RateLimiter::for(self::OAUTH_PUBLIC, function (Request $request): array {
            $net = ClientIp::key($request);
            if ($request->route()?->getName() === 'mcp.oauth.register') {
                return [
                    self::message(Limit::perMinute(10)->by('oauth-reg-m:'.$net)),
                    self::message(Limit::perDay(self::OAUTH_REGISTER_PER_DAY)->by('oauth-reg-d:'.$net)),
                ];
            }

            return [self::message(Limit::perMinute(60)->by('oauth-meta:'.$net))];
        });
    }

    private function listeners(): void
    {
        // Crear la cuenta es escribir la contraseña (0.84.0): activar enseguida la verificación en dos pasos, que a los dueños y
        // administradores les toca, no la vuelve a pedir. Dura lo mismo que confirmarla (`auth.password_timeout`, 15 minutos).
        Event::listen(Registered::class, function (): void {
            if (request()->hasSession()) {
                request()->session()->put('auth.password_confirmed_at', now()->getTimestamp());
            }
        });
        Event::listen(Login::class, function (Login $event): void {
            if ($event->guard === 'web' && $event->user instanceof User) {
                app(AccountSecurity::class)->loggedIn($event->user, request());
            }
        });
        Event::listen(Failed::class, function (Failed $event): void {
            if ($event->user instanceof User) {
                app(AccountSecurity::class)->loginFailed($event->user, request());
            }
        });
        Event::listen(TwoFactorAuthenticationFailed::class, function (TwoFactorAuthenticationFailed $event): void {
            if ($event->user instanceof User) {
                app(AccountSecurity::class)->twoFactorFailed($event->user, request());
            }
        });
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, function (ValidTwoFactorAuthenticationCodeProvided $event): void {
            if ($event->user instanceof User) {
                app(AccountSecurity::class)->twoFactorPassed($event->user);
            }
        });
        Event::listen(PasswordUpdatedViaController::class, function (PasswordUpdatedViaController $event): void {
            if ($event->user instanceof User) {
                app(AccountSecurity::class)->passwordChanged($event->user, request(), false);
            }
        });
        Event::listen(PasswordReset::class, function (PasswordReset $event): void {
            if ($event->user instanceof User) {
                app(AccountSecurity::class)->passwordChanged($event->user, request(), true);
            }
        });

        // A11: lo que cambia la verificación en dos pasos queda en el registro y le llega a la persona.
        $twoFactor = [
            TwoFactorAuthenticationConfirmed::class => 'two_factor_enabled',
            TwoFactorAuthenticationDisabled::class => 'two_factor_disabled',
            RecoveryCodesGenerated::class => 'recovery_codes_regenerated',
            RecoveryCodeReplaced::class => 'recovery_code_used',
        ];
        foreach ($twoFactor as $event => $kind) {
            Event::listen($event, function (object $event) use ($kind): void {
                $user = property_exists($event, 'user') ? $event->user : null;
                if ($user instanceof User) {
                    app(AccountSecurity::class)->twoFactorChanged($user, request(), $kind);
                }
            });
        }
    }

    /** Cuenta solo los fallos (422 en JSON o una redirección con errores, `FailedAttempt`) y responde en español. */
    private static function failures(Limit $limit, Request $request): Limit
    {
        return self::message($limit->after(fn (Response $response): bool => FailedAttempt::is($request, $response)));
    }

    /** Cuenta solo una contraseña actual equivocada (`AuthRouteLimits::wrongPassword`). */
    private static function wrongPasswords(Limit $limit, Request $request): Limit
    {
        return self::message($limit->after(fn (Response $response): bool => AuthRouteLimits::wrongPassword($request, $response)));
    }

    private static function message(Limit $limit): Limit
    {
        return $limit->response(fn (Request $request, array $headers): JsonResponse => new JsonResponse([
            'error' => 'rate_limited',
            'message' => self::tooManyText($headers),
        ], 429, $headers));
    }

    /** @param  array<string, mixed>  $headers */
    private static function tooManyText(array $headers): string
    {
        $seconds = (int) ($headers['Retry-After'] ?? 60);
        $minutes = max(1, (int) ceil($seconds / 60));

        return (string) trans_choice(
            '{1} Demasiados intentos seguidos. Espera un minuto y vuelve a intentarlo.|[2,*] Demasiados intentos seguidos. Espera :minutes minutos y vuelve a intentarlo.',
            $minutes,
            ['minutes' => $minutes],
        );
    }
}
