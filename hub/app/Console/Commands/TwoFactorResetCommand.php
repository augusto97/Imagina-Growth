<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Platform\Actions\ResetTwoFactor;
use App\Domain\Workspaces\Models\User;
use Illuminate\Console\Command;

/**
 * Restablece la verificación en dos pasos de una persona desde la consola del servidor (0.81.0, docs/despliegue.md §7).
 * Hace lo mismo que la ficha del cliente (`ResetTwoFactor`) y es la única forma con quien administra la plataforma: quien
 * tiene la consola ya manda sobre la instalación. Sin esto, si la única persona que la administra pierde el celular, nadie
 * más podría ayudarla.
 */
final class TwoFactorResetCommand extends Command
{
    protected $signature = 'igr:two-factor:reset
        {email : Correo de la persona}
        {--reason= : Por qué, para el registro de actividad}
        {--force : No preguntar antes}';

    protected $description = 'Restablece la verificación en dos pasos de una persona que perdió su celular';

    public function handle(ResetTwoFactor $reset): int
    {
        $user = User::query()->where('email', mb_strtolower(trim((string) $this->argument('email'))))->first();
        if (! $user instanceof User) {
            $this->error(__('No hay ninguna cuenta con ese correo.'));

            return self::FAILURE;
        }
        if (! $user->hasTwoFactorEnabled()) {
            $this->warn(__(':email no tiene activa la verificación en dos pasos: puede entrar con su contraseña.', ['email' => $user->email]));

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm(__('¿Quitar la verificación en dos pasos de :name (:email) y cerrar todas sus sesiones?', ['name' => $user->name, 'email' => $user->email]))) {
            return self::FAILURE;
        }
        $reason = trim((string) $this->option('reason'));
        $done = $reset->handle($user, mb_substr($reason !== '' ? $reason : (string) __('Desde la consola del servidor'), 0, ResetTwoFactor::REASON_MAX), null);
        $this->info(__('Listo. Se cerraron :n sesiones y le llegó un aviso a su correo. Al entrar con su contraseña, la app le pedirá activarla otra vez.', ['n' => $done['closed']]));

        return self::SUCCESS;
    }
}
