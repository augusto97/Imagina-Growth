<?php

declare(strict_types=1);

namespace App\Domain\Platform\Actions;

use App\Domain\Platform\Support\Impersonations;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Domain\Workspaces\Support\AccountSecurity;
use App\Providers\SecurityAuthServiceProvider;
use Illuminate\Support\Facades\DB;

/**
 * Restablecer la verificación en dos pasos de quien perdió el celular y los códigos de recuperación (0.81.0, modulos.md
 * M22). La llaman la ficha del cliente (`PlatformTwoFactorResetController`, con motivo, contraseña y código de quien lo
 * hace) y el comando `igr:two-factor:reset`.
 *
 * Quita el secreto y los códigos, cierra **todas** sus sesiones y aplicaciones conectadas, le avisa por correo y queda en
 * el registro de cada negocio donde está. La contraseña no cambia. Al volver a entrar, la app se la pide otra vez con
 * cualquier rol (`users.two_factor_reset_at`, `TwoFactorRequirement::resetPending`).
 */
final class ResetTwoFactor
{
    public const REASON_MIN = 5;

    public const REASON_MAX = 255;

    public function __construct(private readonly AccountSecurity $security, private readonly RecordAuditLog $audit) {}

    /**
     * Por qué no se puede desde el panel; null si sí. Quien administra la plataforma no se restablece desde una sesión del
     * navegador: con una sola sesión robada se quitarían las llaves a todos los demás. Para eso está la consola.
     */
    public static function refusal(User $target): ?string
    {
        return match (true) {
            (bool) ($target->getAttributes()['is_platform_admin'] ?? false) => 'platform_admin',
            ! $target->hasTwoFactorEnabled() => 'not_enabled',
            default => null,
        };
    }

    /** @return array{closed: int, apps: int} las sesiones y las aplicaciones que se cerraron */
    public function handle(User $target, string $reason, ?User $actor): array
    {
        $done = DB::transaction(function () use ($target, $reason, $actor): array {
            $target->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_reset_at' => now(),
            ])->save();
            $done = $this->security->kickOut($target);
            $changes = ['reason' => $reason, 'email' => $target->email];
            $workspaces = Impersonations::workspacesOf($target);
            foreach ($workspaces as $ws) {
                $this->audit->handle('support.platform_two_factor_reset', $target, $changes, (string) $ws->id, (string) $ws->account_id, $actor?->id);
            }
            if ($workspaces->isEmpty()) {
                $this->audit->handle('support.platform_two_factor_reset', $target, $changes, null, null, $actor?->id);
            }

            return $done;
        });
        // Los códigos que falló buscando los suyos no la dejan afuera ahora.
        SecurityAuthServiceProvider::clearAccountLimits($target->id);
        $target->notify(new SecurityNotice('two_factor_reset', ['at' => AccountSecurity::at()]));

        return $done;
    }
}
