<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /** Intentos de inicio de sesión por minuto desde una misma IP, con cualquier correo. */
    public const LOGIN_PER_IP = 50;

    /** Intentos de inicio de sesión cada 10 minutos para un mismo correo, desde cualquier IP. */
    public const LOGIN_PER_EMAIL = 20;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::redirectUserForTwoFactorAuthenticationUsing(RedirectIfTwoFactorAuthenticatable::class);

        // Tres topes a la vez (0.42.0): 5 por minuto para un correo desde una IP (el de siempre), LOGIN_PER_IP por minuto
        // desde una IP con cualquier correo (probar muchas cuentas) y LOGIN_PER_EMAIL cada 10 minutos para un correo
        // desde cualquier IP (probar una cuenta desde muchas IP). Las claves llevan el correo con hash, nunca en claro.
        RateLimiter::for('login', function (Request $request) {
            $email = Str::transliterate(Str::lower(trim((string) $request->input(Fortify::username()))));
            $ip = (string) $request->ip();
            $emailKey = hash('sha256', $email);

            return [
                Limit::perMinute(5)->by('login:'.$emailKey.'|'.$ip),
                Limit::perMinute(self::LOGIN_PER_IP)->by('login-ip:'.$ip),
                Limit::perMinutes(10, self::LOGIN_PER_EMAIL)->by('login-email:'.$emailKey),
            ];
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}
