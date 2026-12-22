<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que dice el evento de una cita en el calendario de quien atiende (0.80.0). El negocio elige cuánto (`calendar_event`):
 *
 * - `invite` (de fábrica): con quién es, cómo contactarlo y quién atiende, y se invita al cliente y a quien atiende
 *   (`EventGuests`). El cliente también lo lee: trae su enlace para confirmar, cambiar o cancelar.
 * - `details`: lo mismo, sin invitar a nadie.
 * - `service`: solo el servicio, el negocio y el enlace al panel, para un calendario que ven otras personas.
 *
 * Nunca lleva las notas, las respuestas a las preguntas del servicio ni lo que pagó: eso se ve en el panel.
 */
final class EventContent
{
    public static function title(Appointment $appointment, BookingService $service): string
    {
        $name = self::contact($appointment)?->displayName() ?? '';

        return mb_substr($service->name.($name !== '' ? ' · '.$name : ''), 0, 250);
    }

    /** No lleva la fecha: en Outlook este texto no se vuelve a escribir si la cita tiene reunión de Teams. */
    public static function body(Appointment $appointment, BookingStaff $staff): string
    {
        $workspace = Workspace::query()->findOrFail($appointment->workspace_id);
        $base = rtrim((string) (app(Branding::class)->for($workspace)->panelUrl ?: config('app.url')), '/');
        $contact = self::contact($appointment);
        $lines = [
            __('Cita con :business', ['business' => $workspace->name]),
            '',
            ...array_filter([
                ($name = $contact?->displayName() ?? '') !== '' ? __('Cliente: :name', ['name' => $name]) : '',
                is_string($contact?->phone) && $contact->phone !== '' ? __('Teléfono: :phone', ['phone' => $contact->phone]) : '',
                is_string($contact?->email) && $contact->email !== '' ? __('Correo: :email', ['email' => $contact->email]) : '',
            ]),
        ];
        $lines[] = __('Atiende: :name', ['name' => $staff->name]);
        $lines[] = '';
        if (BookingSettings::calendarEvent($workspace) === BookingSettings::EVENT_INVITE && $appointment->manage_token !== null) {
            $lines[] = __('Para confirmar, cambiar o cancelar: :url', ['url' => BookingSettings::manageUrl($workspace, $appointment->manage_token)]);
        }
        $lines[] = __('Si eres del equipo, ábrela en tu agenda: :url', ['url' => $base.'/w/'.$workspace->publicId().'/agenda?cita='.$appointment->publicId()]);

        return implode("\n", $lines);
    }

    /** La dirección, solo si la cita es presencial. */
    public static function place(BookingService $service): ?string
    {
        return $service->location === 'onsite' ? $service->locationDetail() : null;
    }

    /** Dónde se entra a una cita en línea que no crea su propia reunión: el enlace que ya tiene la cita o el fijo del servicio. */
    public static function link(Appointment $appointment, BookingService $service): ?string
    {
        return $service->location === 'online' ? ($appointment->meeting_url ?? $service->locationDetail()) : $appointment->meeting_url;
    }

    /** El cliente de la cita, si el negocio deja sus datos en el evento. */
    private static function contact(Appointment $appointment): ?Contact
    {
        $workspace = Workspace::query()->find($appointment->workspace_id);

        return $workspace !== null && BookingSettings::calendarEvent($workspace) !== BookingSettings::EVENT_SERVICE
            ? Contact::query()->find($appointment->contact_id) : null;
    }
}
