<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Las citas que alguien movió o borró en su Google Calendar u Outlook y esperan una respuesta (0.80.0). Moverla o cancelarla
 * es lo mismo que desde el panel de la cita (`reschedule`, `cancel`); aquí se listan y se dejan como estaban.
 */
final class CalendarChangeController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET bookings/calendar-changes — las que faltan por decidir, también las que ya pasaron hace poco */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $rows = $this->pending()->where('starts_at', '>', now()->subDays(2))->orderBy('starts_at')->limit(50)->get();
        $contacts = Contact::query()->whereIn('id', $rows->pluck('contact_id')->unique())->get()->keyBy('id');
        $services = BookingService::query()->whereIn('id', $rows->pluck('service_id')->unique())->get()->keyBy('id');

        return response()->json(['data' => $rows->map(fn (Appointment $a) => BookingController::appointment($a, $contacts->get($a->contact_id), $services->get($a->service_id)))->values()]);
    }

    /**
     * POST bookings/appointments/{appointment}/calendar-keep — la cita se queda como estaba y su evento vuelve a su hora en el
     * calendario. Al cliente no se le escribe, salvo que con el evento se haya borrado su reunión de Teams: recibe la nueva.
     */
    public function keep(string $appointment, RecordAuditLog $audit, ChangeAppointment $change): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $model = Appointment::findByPublicId($appointment) ?? abort(404);
        abort_unless($this->pending()->whereKey($model->id)->exists(), 404);
        $newLink = $model->needsNewMeeting();
        // Sin la hora escrita: hasta que el evento vuelva a su sitio no se pregunta otra vez por lo mismo.
        $model->forceFill(['calendar_change' => null, 'calendar_start_at' => null] + ($newLink ? ['meeting_url' => null, 'meeting_provider' => null] : []))->save();
        $change->settle($this->current->get(), $model, $newLink);
        $audit->handle('appointment.calendar_kept', $model, [], $this->current->id());
        $model->refresh();

        return response()->json(BookingController::appointment($model, Contact::query()->find($model->contact_id), BookingService::query()->find($model->service_id)));
    }

    /** @return Builder<Appointment> las de las personas que ve quien pregunta (las mismas de la agenda) */
    private function pending(): Builder
    {
        $query = Appointment::query()->whereIn('status', Appointment::ACTIVE)->whereNotNull('calendar_change');
        if (! Gate::allows('ws.viewAllContacts')) {
            $visible = Contact::query();
            ContactAccess::scope($visible);
            $query->whereIn('contact_id', $visible->select('contacts.id'));
        }

        return $query;
    }
}
