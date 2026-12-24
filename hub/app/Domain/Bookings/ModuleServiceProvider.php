<?php

declare(strict_types=1);

namespace App\Domain\Bookings;

use App\Domain\Bookings\Balance\ApplyBalancePayment;
use App\Domain\Bookings\Chat\CancelAppointmentRunner;
use App\Domain\Bookings\Chat\ChatBookingReply;
use App\Domain\Bookings\Chat\HoldChatMessages;
use App\Domain\Bookings\Chat\MoveAppointmentRunner;
use App\Domain\Bookings\Chat\PackageLinkRunner;
use App\Domain\Bookings\Console\BookingHoldsCommand;
use App\Domain\Bookings\Console\BookingPackagesCommand;
use App\Domain\Bookings\Console\BookingTickCommand;
use App\Domain\Bookings\Console\CalendarChangesCommand;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Holds\ConfirmPaidHold;
use App\Domain\Bookings\Holds\RefundPaidBooking;
use App\Domain\Bookings\Listeners\AppointmentReply;
use App\Domain\Bookings\Packages\ApplyPackagePayment;
use App\Domain\Bookings\Watches\AppointmentUnconfirmed;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Intelligence\Ai\Agent\Runners\ActionRunner;
use App\Domain\Payments\Events\PaymentLinkReversed;
use App\Domain\Payments\Events\PaymentLinkSettled;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Agenda de citas (M18): recordatorios y no asistencias cada 5 minutos, las
 * respuestas «Confirmo» / «Reprogramar» al recordatorio por WhatsApp y los toques a
 * los horarios que ofrece el agente en el chat (ChatBookingReply). Desde la 0.79.0, las
 * horas apartadas que esperan un pago, cada minuto. Desde la 0.83.0, los paquetes de sesiones que vencen, cada hora.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Los mensajes de una hora apartada (0.79.0): los llama quien cobra y los manda el chat.
        $this->app->bindIf(BookingChatMessages::class, HoldChatMessages::class);
        // Lo que el agente hace con la agenda cuando lo autoriza el equipo o lo hace sin preguntar (0.90.0, `OwnThings`).
        $this->app->tag([CancelAppointmentRunner::class, MoveAppointmentRunner::class, PackageLinkRunner::class], ActionRunner::TAG);
        $this->app->tag([AppointmentUnconfirmed::class], WatchedMoment::TAG); // «Cuando algo no pasa» (0.93.0)
    }

    public function boot(): void
    {
        Event::listen(InboundMessageReceived::class, AppointmentReply::class);
        Event::listen(InboundMessageReceived::class, ChatBookingReply::class);
        // El dinero de una cita (0.79.0): cobros avisa y la agenda le busca hora o la suelta. El de su saldo (0.82.0) solo cambia lo que falta.
        // El de un paquete (0.83.0) lo activa o lo cierra.
        Event::listen(PaymentLinkSettled::class, function (PaymentLinkSettled $event): void {
            if ($event->bookingId !== null) {
                ConfirmPaidHold::dispatch($event->workspaceId, $event->linkId);
            }
            if ($event->balanceFor !== null) {
                ApplyBalancePayment::dispatch($event->workspaceId, $event->balanceFor, $event->linkId);
            }
            if ($event->packageFor !== null) {
                ApplyPackagePayment::dispatch($event->workspaceId, $event->linkId);
            }
        });
        Event::listen(PaymentLinkReversed::class, function (PaymentLinkReversed $event): void {
            if ($event->bookingId !== null) {
                RefundPaidBooking::dispatch($event->workspaceId, $event->linkId, $event->userId);
            }
            if ($event->balanceFor !== null) {
                ApplyBalancePayment::dispatch($event->workspaceId, $event->balanceFor, $event->linkId, $event->userId);
            }
            if ($event->packageFor !== null) {
                ApplyPackagePayment::dispatch($event->workspaceId, $event->linkId, $event->userId);
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([BookingTickCommand::class, BookingHoldsCommand::class, CalendarChangesCommand::class, BookingPackagesCommand::class]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('igr:bookings:tick')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('igr:bookings:holds')->everyMinute()->withoutOverlapping(10)->onOneServer();
            $schedule->command('igr:bookings:calendar-changes')->everyTenMinutes()->withoutOverlapping()->onOneServer();
            // Vencer paquetes y avisar los que están por vencer (0.83.0): sin paquetes vendidos no hace nada.
            $schedule->command('igr:bookings:packages')->hourly()->withoutOverlapping()->onOneServer();
        });
    }
}
