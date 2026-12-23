<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Actions;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\AppointmentEvents;
use App\Domain\Bookings\Support\ManageToken;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Bookings\Support\SlotTaken;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Agenda una cita sin doble reserva (M18): un candado por negocio (0.79.0, `AgendaLock`: dos servicios que
 * atiende la misma persona no se cruzan) y, dentro de la transacción, se vuelve a revisar que el horario siga
 * libre —citas y horas apartadas— y dentro de la disponibilidad. Después crea el lead (`LeadIntake`, origen booking), emite
 * `appointment.booked`, lleva la cita al calendario de quien atiende (`AppointmentCalendar`: con Meet o Teams, antes
 * del aviso para que lleve el enlace; si no, en cola) y manda la confirmación (con `confirmedInChat`, la del chat ya
 * salió: solo el correo). Con `team` (0.78.0, el panel) no pesan la anticipación mínima ni el tope del día, y con
 * `otherTime` tampoco el horario de atención: solo que la hora no choque con otra cita.
 *
 * La que usa una sesión de un paquete (0.83.0) no crea un lead: ya se vendió al comprar el paquete, y un lead abierto por cada sesión
 * contaría la misma venta otra vez.
 */
final class BookAppointment
{
    public function __construct(
        private readonly SlotFinder $slots,
        private readonly LeadIntake $leads,
        private readonly AppointmentNotifier $notifier,
        private readonly AppointmentCalendar $calendar,
    ) {}

    /**
     * @param  array<string, mixed>  $source  canal o página de origen (para el lead)
     * @param  list<array{id: string, label: string, value: string}>  $answers  respuestas a las preguntas del servicio (página)
     * @param  (Closure(): void)|null  $guard  lo que hay que volver a revisar dentro del candado (el máximo por persona, 0.79.0)
     * @param  array{payment_status?: string, price?: string|null, currency?: string|null}  $payment  si se cobraba antes y no pagó (`waived`, 0.79.0)
     * @param  (Closure(Appointment): void)|null  $created  lo que se guarda junto con la cita, en su misma transacción (la sesión de su paquete, 0.83.0)
     * @param  (Closure(): (Appointment|null))|null  $already  la cita que ya hizo este mismo pedido (0.84.0): se devuelve esa, sin avisar otra vez
     *
     * @throws SlotTaken
     * @throws BookingBusy otra reserva no soltó la agenda a tiempo
     */
    public function handle(Workspace $workspace, BookingService $service, CarbonImmutable $start, ?string $staffId, string $contactId,
        string $channel = 'page', ?string $notes = null, array $source = [], ?string $siteId = null, bool $confirmedInChat = false, array $answers = [],
        bool $team = false, bool $otherTime = false, ?Closure $guard = null, array $payment = [], ?Closure $created = null, ?Closure $already = null): Appointment
    {
        $start = $start->utc()->startOfMinute();
        $slots = ($team ? $this->slots->forTeam() : $this->slots)->askingOnce();
        $any = $team && $otherTime;
        $find = fn (): string|null|false => $any ? ($start->isPast() ? false : $slots->openAt($workspace, $service, $start, $staffId)) : $slots->freeAt($workspace, $service, $start, $staffId);
        $find(); // los calendarios de Google y Outlook se consultan antes del candado
        $appointment = AgendaLock::run($workspace->id, function () use ($find, $any, $slots, $workspace, $service, $start, $contactId, $channel, $notes, $answers, $guard, $payment, $created, $already): Appointment {
            $same = $already !== null ? $already() : null;
            if ($same !== null) {
                return $same;
            }
            if ($guard !== null) {
                $guard();
            }
            $free = $find();
            // Revisión final contra las citas que se acaban de crear en otra petición (con el tiempo libre de cada servicio).
            if ($free === false || $slots->clashes($service, $start, $free)) {
                throw $any ? SlotTaken::otherTime($start) : new SlotTaken(__('Ese horario ya no está disponible. Elige otro.'));
            }

            $appointment = Appointment::query()->create($payment + [
                'workspace_id' => $workspace->id, 'contact_id' => $contactId, 'service_id' => $service->id, 'staff_id' => $free,
                'starts_at' => $start, 'ends_at' => $start->addMinutes($service->duration_min), 'status' => 'booked',
                'channel' => $channel, 'manage_token' => ManageToken::generate(), 'notes' => $notes, 'reminders' => [],
                'answers' => $answers !== [] ? $answers : null,
            ]);
            if ($created !== null) {
                $created($appointment);
            }

            return $appointment;
        });
        if (! $appointment->wasRecentlyCreated) {
            return $appointment; // ya estaba: ni otro lead, ni otro aviso
        }

        $leadId = $appointment->package_purchase_id !== null ? null : $this->leads->capture(new LeadIntakeInput(
            workspaceId: $workspace->id, contactId: $contactId, origin: 'booking', originRef: $appointment->publicId(),
            service: $service->name, value: $service->price !== null ? (string) $service->price : null, source: $source, siteId: $siteId,
        ));
        // El contrato no fija si el ID viene con prefijo (ld_…): la columna guarda el ULID.
        $leadUlid = $leadId !== null ? (string) preg_replace('/^[a-z]+_/', '', $leadId) : null;
        if ($leadUlid !== null && strlen($leadUlid) === 26) {
            $appointment->forceFill(['lead_id' => $leadUlid])->save();
        }
        AppointmentEvents::booked($workspace, $appointment, $service);
        $this->calendar->afterChange($workspace->id, $appointment, $service);
        $this->notifier->send($workspace, $appointment, 'confirmation', whatsapp: ! $confirmedInChat);

        return $appointment;
    }
}
