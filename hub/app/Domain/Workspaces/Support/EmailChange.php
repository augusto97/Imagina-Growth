<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\ConfirmEmailChange;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Support\Auth\EmailKey;
use App\Support\Pii\Pii;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * **La** regla de cambiar el correo de la cuenta (0.81.0, modulos.md M01). El correo es con lo que se entra y con lo que
 * se recupera la cuenta, así que el nuevo tiene que probar que existe antes de reemplazar al de siempre:
 *
 * - `request()` (la llama `UpdateUserProfileInformation`, que ya revisó la contraseña actual): guarda el correo pendiente,
 *   le manda el enlace y avisa al de siempre. Hasta que se confirme no cambia nada.
 * - `confirm()`: con el enlace **y la sesión de esa misma cuenta**. Si alguien escribe mal su correo, el dueño de ese
 *   buzón ajeno no se queda con la cuenta con solo abrir el enlace.
 * - `forget()`: cancelarlo; también al cambiar o restablecer la contraseña (`AccountSecurity::passwordChanged`), que es lo
 *   que hace el dueño cuando el aviso le dice que él no lo pidió.
 */
final class EmailChange
{
    /** Horas que sirve el enlace. */
    public const HOURS = 24;

    /** Cambios que puede pedir una persona por hora, y correos que recibe por hora un mismo destino. */
    public const PER_HOUR = 5;

    public const PER_HOUR_TO = 3;

    private const EMPTY = ['pending_email' => null, 'pending_email_token' => null, 'pending_email_expires_at' => null];

    public function __construct(private readonly RecordAuditLog $audit, private readonly AccountSecurity $security) {}

    /** @throws ValidationException si el correo ya es de otra cuenta o hubo demasiados pedidos */
    public function request(User $user, string $email, Request $request): void
    {
        // Antes de decir si el correo ya tiene cuenta: con tope, nadie usa esta pantalla para averiguar correos.
        foreach (['email-change:'.$user->id => self::PER_HOUR, 'email-change-to:'.EmailKey::key($email) => self::PER_HOUR_TO] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages(['email' => __('Pediste el cambio varias veces seguidas. Espera una hora y vuelve a intentarlo.')]);
            }
            RateLimiter::hit($key, 3600);
        }
        if (self::taken($email, $user)) {
            throw ValidationException::withMessages(['email' => __('Ese correo ya tiene una cuenta. Escribe otro.')]);
        }
        $token = Str::random(64);
        $user->forceFill([
            'pending_email' => $email,
            'pending_email_token' => hash('sha256', $token),
            'pending_email_expires_at' => now()->addHours(self::HOURS),
        ])->save();
        $this->audit->handle('user.email_change_requested', $user, ['email' => $email], null, null, $user->id);
        Notification::route('mail', $email)->notify(new ConfirmEmailChange($token));
        $user->notify(new SecurityNotice('email_change_requested', ['email' => Pii::maskEmail($email)] + $this->security->where($request)));
    }

    /** @throws ValidationException si el enlace no es de esta cuenta, ya venció o el correo lo tomó otra persona */
    public function confirm(User $user, string $token, Request $request): void
    {
        $previous = (string) $user->email;
        try {
            $email = DB::transaction(function () use ($user, $token): string {
                $fresh = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
                $hash = $fresh->getAttribute('pending_email_token');
                if (self::pending($fresh) === null || ! is_string($hash) || ! hash_equals($hash, hash('sha256', $token))) {
                    throw ValidationException::withMessages(['token' => __('Este enlace ya no sirve. Entra con la cuenta que pidió el cambio o pídelo otra vez en «Mi cuenta».')]);
                }
                $email = (string) $fresh->getAttribute('pending_email');
                if (self::taken($email, $fresh)) {
                    throw ValidationException::withMessages(['token' => __('Ese correo ya tiene otra cuenta. Pide el cambio con otro correo.')]);
                }
                // Los enlaces de «Olvidé mi contraseña» que se hayan pedido para el correo de antes dejan de servir.
                Password::deleteToken($fresh);
                $fresh->forceFill(['email' => $email, 'email_verified_at' => now()] + self::EMPTY)->save();

                return $email;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['token' => __('Ese correo ya tiene otra cuenta. Pide el cambio con otro correo.')]);
        }
        $user->refresh();
        $this->audit->handle('user.email_changed', $user, ['from' => Pii::maskEmail($previous), 'to' => Pii::maskEmail($email)], null, null, $user->id);
        // Al correo anterior: si fue alguien con una sesión robada, el dueño se entera (0.67.0, A11).
        Notification::route('mail', $previous)->notify(new SecurityNotice('email_changed', ['email' => Pii::maskEmail($email)] + $this->security->where($request)));
    }

    /** Olvida el cambio pendiente, si lo hay. */
    public static function forget(User $user): void
    {
        User::query()->whereKey($user->id)->whereNotNull('pending_email')->update(self::EMPTY);
        $user->forceFill(self::EMPTY)->syncOriginalAttributes(array_keys(self::EMPTY));
    }

    /**
     * El correo que falta confirmar y hasta cuándo sirve su enlace; null si no hay o ya venció.
     *
     * @return array{email: string, expires_at: string}|null
     */
    public static function pending(User $user): ?array
    {
        // Lee el arreglo crudo primero: un modelo recién creado en memoria no trae la columna.
        $email = $user->getAttributes()['pending_email'] ?? null;
        $until = $email !== null ? $user->getAttribute('pending_email_expires_at') : null;

        return is_string($email) && $until instanceof Carbon && $until->isFuture() ? ['email' => $email, 'expires_at' => $until->toIso8601String()] : null;
    }

    private static function taken(string $email, User $user): bool
    {
        return User::query()->where('email', $email)->whereKeyNot($user->id)->exists();
    }
}
