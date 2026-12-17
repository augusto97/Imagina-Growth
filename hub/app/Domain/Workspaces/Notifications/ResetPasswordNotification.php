<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * El correo de «Olvidé mi contraseña» por la cola (0.67.0, auditoría de seguridad A5): mandarlo dentro de la petición
 * tardaba más con un correo que existe que con uno que no, y eso decía qué correos tienen cuenta. Cifrado en la cola
 * porque lleva el token. El enlace sigue siendo el de `ResetPassword::createUrlUsing` (dominio del panel, S4).
 */
final class ResetPasswordNotification extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
}
