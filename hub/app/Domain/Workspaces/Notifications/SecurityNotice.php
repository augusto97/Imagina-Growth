<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Notifications;

use App\Domain\Platform\Branding\PlatformBrandStore;
use App\Support\Queue\RetriesMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avisos de seguridad de la cuenta (0.67.0, auditoría de seguridad A11): a la persona le llega un correo cuando cambia
 * algo que protege su cuenta o cuando alguien la está atacando. Va por la cola (el correo nunca frena la petición ni
 * dice por su tiempo si la cuenta existe) y cifrado en la cola. Nunca lleva contraseñas, códigos ni el correo completo
 * de nadie: solo el tipo de equipo, los dos primeros bloques de la IP y la hora.
 *
 * `KINDS`: el asunto y el texto de cada aviso.
 */
final class SecurityNotice extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, RetriesMail;

    public const KINDS = [
        'new_device', 'password_changed', 'password_reset', 'email_changed', 'two_factor_enabled', 'two_factor_disabled',
        'recovery_codes_regenerated', 'recovery_code_used', 'two_factor_failures', 'password_check_failures',
        'platform_invitation', 'email_change_requested', 'two_factor_reset',
    ];

    /** @param  array<string, string>  $context  `device`, `ip`, `at`, `email`, `workspace`, `role` según el aviso */
    public function __construct(public string $kind, public array $context = []) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->context;
        $where = trim(implode(' · ', array_filter([$c['device'] ?? null, isset($c['ip']) ? (string) __('red :ip', ['ip' => $c['ip']]) : null, $c['at'] ?? null])));
        $app = PlatformBrandStore::name();
        $url = rtrim((string) config('app.url'), '/').'/seguridad';
        $notYou = __('Si no fuiste tú, cambia tu contraseña ya mismo en «Mi cuenta» y revisa tus sesiones abiertas en Seguridad.');

        [$subject, $lines] = match ($this->kind) {
            'new_device' => [__('Entraste a :app desde un equipo nuevo', ['app' => $app]), [
                __('Alguien entró a tu cuenta desde un navegador que no habíamos visto.'), $where, $notYou,
            ]],
            'password_changed' => [__('Cambiaste la contraseña de :app', ['app' => $app]), [
                __('La contraseña de tu cuenta cambió y cerramos tus sesiones en los demás equipos.'), $where, $notYou,
            ]],
            'password_reset' => [__('Restableciste la contraseña de :app', ['app' => $app]), [
                __('La contraseña de tu cuenta se restableció con el enlace de tu correo y cerramos todas tus sesiones abiertas.'), $where,
                __('Si no fuiste tú, pide otro enlace para restablecerla y revisa quién tiene acceso a tu correo.'),
            ]],
            'email_changed' => [__('El correo de tu cuenta de :app cambió', ['app' => $app]), [
                __('El correo para entrar a tu cuenta ahora es :email. Este es el correo anterior.', ['email' => $c['email'] ?? '']), $where,
                __('Si no fuiste tú, escríbele a quien administra la plataforma para recuperar tu cuenta.'),
            ]],
            // 0.81.0: el correo de siempre se entera antes de que cambie nada.
            'email_change_requested' => [__('Pidieron cambiar el correo de tu cuenta de :app', ['app' => $app]), [
                __('Pidieron que tu cuenta entre con :email. Todavía no cambia nada: falta confirmarlo con el enlace que llegó a ese correo.', ['email' => $c['email'] ?? '']), $where,
                __('Si no fuiste tú, cambia tu contraseña ya mismo en «Mi cuenta»: eso cancela el cambio.'),
            ]],
            'two_factor_reset' => [__('Restablecimos tu verificación en dos pasos de :app', ['app' => $app]), [
                __('El equipo de :app quitó la verificación en dos pasos de tu cuenta y cerró todas tus sesiones. Entra con tu contraseña de siempre: te pediremos activarla otra vez con tu celular de ahora.', ['app' => $app]),
                $c['at'] ?? '',
                __('Si no lo pediste, alguien puede estar intentando entrar a tu cuenta: cambia tu contraseña con «Olvidé mi contraseña» y escríbele a quien administra la plataforma.'),
            ]],
            'two_factor_enabled' => [__('Activaste la verificación en dos pasos en :app', ['app' => $app]), [
                __('Desde ahora, al entrar te pediremos el código de tu aplicación de autenticación.'), $where, $notYou,
            ]],
            'two_factor_disabled' => [__('Apagaste la verificación en dos pasos en :app', ['app' => $app]), [
                __('Tu cuenta ya no pide el código al entrar.'), $where, $notYou,
            ]],
            'recovery_codes_regenerated' => [__('Generaste códigos de recuperación nuevos en :app', ['app' => $app]), [
                __('Los códigos de recuperación anteriores ya no sirven.'), $where, $notYou,
            ]],
            'recovery_code_used' => [__('Se usó un código de recuperación en :app', ['app' => $app]), [
                __('Alguien entró a tu cuenta con uno de tus códigos de recuperación (cada código sirve una sola vez).'), $where, $notYou,
            ]],
            'two_factor_failures' => [__('Alguien está probando códigos para entrar a tu cuenta de :app', ['app' => $app]), [
                __('Alguien escribió bien tu contraseña pero falló varias veces el código de verificación. Lo frenamos y tiene que volver a empezar.'),
                $where,
                __('Si no fuiste tú, tu contraseña ya no es secreta: cámbiala ya mismo en «Mi cuenta».'),
            ]],
            'password_check_failures' => [__('Cerramos una sesión de tu cuenta de :app', ['app' => $app]), [
                __('Desde una sesión abierta de tu cuenta escribieron mal la contraseña varias veces seguidas. La cerramos y también los equipos que tenían «Mantener la sesión iniciada».'),
                $where, $notYou,
            ]],
            'platform_invitation' => [__('La plataforma invitó a alguien a :workspace', ['workspace' => $c['workspace'] ?? '']), [
                __('El equipo de :app invitó a :email a tu negocio :workspace con el rol «:role».', [
                    'app' => $app, 'email' => $c['email'] ?? '', 'workspace' => $c['workspace'] ?? '', 'role' => $c['role'] ?? '',
                ]),
                __('Si no lo pediste, quita esa invitación en Equipo y escríbele a quien administra la plataforma.'),
            ]],
            default => [__('Aviso de seguridad de :app', ['app' => $app]), [$where]],
        };

        $mail = (new MailMessage)->subject($subject);
        foreach (array_filter($lines, fn (?string $l): bool => $l !== null && $l !== '') as $line) {
            $mail->line($line);
        }

        return $this->kind === 'platform_invitation' ? $mail : $mail->action(__('Revisar mi seguridad'), $url);
    }
}
