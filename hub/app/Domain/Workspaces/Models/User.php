<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Models;

use App\Domain\Workspaces\Notifications\ResetPasswordNotification;
use App\Support\Ids\HasPrefixedUlid;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string $locale
 * @property bool $is_platform_admin
 * @property Carbon|null $two_factor_confirmed_at
 * @property Carbon|null $two_factor_exempt_until cuenta para el revisor sin 2FA (0.44.1, TwoFactorRequirement)
 * @property Carbon|null $two_factor_reset_at la plataforma quitó su 2FA y la app se la pide otra vez (0.81.0, TwoFactorRequirement)
 * @property string|null $pending_email el correo nuevo sin confirmar (0.81.0, EmailChange)
 * @property array<string, mixed>|null $mail_signature cómo firma los correos que responde (0.96.0, `MailSignatures`)
 * @property-read Pivot|null $pivot rol en workspace_user o account_user
 */
#[UseFactory(UserFactory::class)]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasPrefixedUlid, Notifiable, TwoFactorAuthenticatable;

    public const ID_PREFIX = 'usr';

    protected $fillable = ['name', 'email', 'password', 'locale'];

    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'pending_email', 'pending_email_token', 'mail_signature'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'mail_signature' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_exempt_until' => 'datetime',
            'two_factor_reset_at' => 'datetime',
            'pending_email_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_platform_admin' => 'boolean',
            'password' => 'hashed',
        ];
    }

    /** @return BelongsToMany<Workspace, $this> */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'workspace_user')->withPivot('role')->withTimestamps();
    }

    /** @return BelongsToMany<Account, $this> */
    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class)->withPivot('role')->withTimestamps();
    }

    /** El enlace de «Olvidé mi contraseña» sale por la cola (0.67.0, A5): el tiempo de la respuesta no dice si la cuenta existe. */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function hasTwoFactorEnabled(): bool
    {
        // Lee el arreglo crudo: un modelo recién creado en memoria puede no traer estas columnas.
        return ($this->attributes['two_factor_confirmed_at'] ?? null) !== null
            && ($this->attributes['two_factor_secret'] ?? null) !== null;
    }
}
