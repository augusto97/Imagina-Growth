<?php

declare(strict_types=1);

namespace App\Domain\Platform\Http;

use App\Domain\Platform\Actions\ResetTwoFactor;
use App\Domain\Platform\Support\Impersonations;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\AccountSecurity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

/**
 * «Restablecer verificación» en la ficha del cliente (0.81.0, `ResetTwoFactor`). Es la llave de repuesto de la cuenta de
 * otra persona, así que pide todo a quien la usa aunque ya tenga la sesión abierta: motivo, su contraseña y un código de
 * su aplicación (`RequirePlatformTwoFactor` en la ruta exige que la tenga). Un código de recuperación no sirve: son para
 * entrar uno mismo.
 *
 * Con `MAX_FAILURES` fallos en una hora se frena y queda en el registro, y cada fallo suma además a los de
 * `AccountSecurity::passwordCheckFailed`, que cierra la sesión: quien se sentó en un computador abierto no prueba claves.
 */
final class PlatformTwoFactorResetController
{
    public const MAX_FAILURES = 5;

    /** POST /api/platform/users/{user}/reset-two-factor {reason, password, code} */
    public function store(Request $request, string $user, ResetTwoFactor $reset, AccountSecurity $security, RecordAuditLog $audit): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 401);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:'.ResetTwoFactor::REASON_MIN, 'max:'.ResetTwoFactor::REASON_MAX],
            'password' => ['required', 'string', 'max:200'],
            'code' => ['required', 'string', 'max:20'],
        ], [], ['reason' => __('motivo'), 'password' => __('contraseña'), 'code' => __('código')]);

        $key = 'two-factor-reset:'.$actor->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            return response()->json(['error' => 'rate_limited', 'message' => __('Fallaste varias veces. Espera una hora y vuelve a intentarlo.')], 429);
        }
        $problem = match (true) {
            ! Hash::check((string) $data['password'], (string) $actor->getAuthPassword()) => ['password' => __('Tu contraseña no es correcta.')],
            ! self::validCode($actor, (string) $data['code']) => ['code' => __('El código no es correcto o ya se usó. Espera el siguiente en tu aplicación.')],
            default => null,
        };
        if ($problem !== null) {
            if (RateLimiter::hit($key, 3600) === self::MAX_FAILURES) {
                $audit->handle('platform.two_factor_reset_failures', $actor, ['count' => self::MAX_FAILURES]);
            }
            $security->passwordCheckFailed($actor, $request);

            throw ValidationException::withMessages($problem);
        }
        RateLimiter::clear($key);

        $target = User::findByPublicId($user);
        abort_if($target === null || Impersonations::workspacesOf($target)->isEmpty(), 404);
        $refusal = ResetTwoFactor::refusal($target);
        if ($refusal !== null) {
            return response()->json(['error' => $refusal, 'message' => $refusal === 'platform_admin'
                ? __('Esta persona administra la plataforma: su verificación se restablece desde la consola del servidor.')
                : __('Esta persona no tiene activa la verificación en dos pasos: puede entrar con su contraseña.')], 422);
        }
        $done = $reset->handle($target, trim((string) $data['reason']), $actor);

        return response()->json(['user' => ['id' => $target->publicId(), 'two_factor' => false], 'sessions' => $done['closed']]);
    }

    private static function validCode(User $actor, string $code): bool
    {
        $code = (string) preg_replace('/\s+/', '', $code);
        $secret = Fortify::currentEncrypter()->decrypt((string) $actor->two_factor_secret);

        return preg_match('/^\d{6}$/', $code) === 1 && is_string($secret) && app(TwoFactorAuthenticationProvider::class)->verify($secret, $code);
    }
}
