<?php

declare(strict_types=1);

use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Notifications\ConfirmEmailChange;
use App\Domain\Workspaces\Notifications\ResetPasswordNotification;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Finder\Finder;

/*
 * El correo de la cuenta se reintenta (0.84.0, P11): si el servidor de correo tropieza un momento, el enlace para restablecer la
 * contraseña, la invitación o el aviso de seguridad llegan unos minutos después. Antes se intentaba una sola vez.
 */

it('el correo para restablecer la contraseña se reintenta mientras el enlace sirve', function (): void {
    Queue::fake();
    $user = $this->userWith2fa();

    $this->postJson('/auth/forgot-password', ['email' => $user->email])->assertOk();

    Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job): bool {
        expect($job->notification)->toBeInstanceOf(ResetPasswordNotification::class)
            ->and($job->tries)->toBe(4)
            ->and($job->backoff())->toBe([60, 300, 900]);

        // El último intento sale antes de que el enlace venza.
        return array_sum($job->backoff()) < (int) config('auth.passwords.users.expire') * 60;
    });
});

it('la invitación, el correo nuevo por confirmar y los avisos de seguridad se reintentan durante una hora y media', function (): void {
    Queue::fake();
    $user = $this->userWith2fa();
    $ws = $this->workspaceFor($user, 'Pinturas La 14');

    Mail::to('sara@example.com')->queue(new InvitationMail($ws, $user, 'token', WorkspaceRole::Agent));
    $user->notify(new SecurityNotice('new_device', []));
    $user->notify(new ConfirmEmailChange('token'));

    Queue::assertPushed(SendQueuedMailable::class, fn (SendQueuedMailable $job): bool => $job->tries === 5 && $job->backoff() === [60, 300, 900, 3600]);
    Queue::assertPushed(SendQueuedNotifications::class, 2);
    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->tries === 5 && $job->backoff() === [60, 300, 900, 3600]);
});

it('ningún correo que va por la cola se queda con un solo intento', function (): void {
    $single = [];
    foreach (Finder::create()->files()->name('*.php')->in(app_path('Domain'))->contains('ShouldQueue') as $file) {
        $class = 'App\\Domain\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (! class_exists($class) || ! is_subclass_of($class, ShouldQueue::class) || ! (is_subclass_of($class, Mailable::class) || is_subclass_of($class, Notification::class))) {
            continue;
        }
        if ((new ReflectionClass($class))->newInstanceWithoutConstructor()->tries < 2) {
            $single[] = $class;
        }
    }

    expect($single)->toBe([]);
});
