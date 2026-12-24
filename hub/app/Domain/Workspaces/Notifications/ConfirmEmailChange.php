<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Notifications;

use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Domain\Workspaces\Support\EmailChange;
use App\Support\Queue\RetriesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * El enlace para confirmar el correo nuevo de una cuenta (0.81.0, `EmailChange`). Llega a un buzón que quizá no es de la
 * persona, así que no lleva su nombre ni nada que ella haya escrito. Cifrado en la cola porque lleva el token.
 */
final class ConfirmEmailChange extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, RetriesMail;

    public function __construct(public string $token) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = PlatformBrandStore::name();

        return (new MailMessage)->subject(__('Confirma tu correo nuevo de :app', ['app' => $app]))
            ->line(__('Pidieron usar este correo para entrar a una cuenta de :app. Si fuiste tú, confírmalo:', ['app' => $app]))
            ->action(__('Confirmar este correo'), rtrim((string) config('app.url'), '/').'/confirmar-correo/'.$this->token)
            ->line(__('El enlace sirve :n horas. Si te pide entrar, usa tu correo de siempre: el nuevo empieza a servir cuando lo confirmes.', ['n' => EmailChange::HOURS]))
            ->line(__('Si no fuiste tú, no hagas nada: sin confirmarlo no cambia nada.'));
    }
}
