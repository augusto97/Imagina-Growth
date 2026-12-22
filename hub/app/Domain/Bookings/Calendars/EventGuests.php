<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;

/**
 * A quién se invita al evento de una cita (0.80.0): al cliente, si dejó su correo, y a quien atiende cuando el calendario
 * conectado es de otra cuenta (la del negocio, por ejemplo). Los invitados no ven el correo de los demás.
 */
final class EventGuests
{
    /** @return list<array{email: string, name: string, who: 'customer'|'staff'}> */
    public static function for(Workspace $workspace, Appointment $appointment, BookingStaff $staff): array
    {
        if (BookingSettings::calendarEvent($workspace) !== BookingSettings::EVENT_INVITE) {
            return [];
        }
        $account = self::account($staff);
        $contact = Contact::query()->find($appointment->contact_id);
        $guests = [];
        $email = self::email($contact?->email);
        if ($contact !== null && $email !== null && $email !== $account) {
            $guests[$email] = ['email' => $email, 'name' => $contact->displayName(), 'who' => 'customer'];
        }
        $email = self::email($staff->email) ?? self::email($staff->user_id !== null ? User::query()->find($staff->user_id)?->email : null);
        // Sin saber de qué cuenta es el calendario no se agrega: podría ser su dueño, que ya tiene el evento.
        if ($email !== null && $account !== null && $email !== $account && ! isset($guests[$email])) {
            $guests[$email] = ['email' => $email, 'name' => $staff->name, 'who' => 'staff'];
        }

        return array_values($guests);
    }

    /** El correo de la cuenta de Google o de Microsoft que se conectó. */
    private static function account(BookingStaff $staff): ?string
    {
        $id = $staff->calendar['connection_id'] ?? null;
        $name = is_string($id) && $id !== '' ? OAuthConnection::withoutWorkspaceScope()->where('workspace_id', $staff->workspace_id)->whereKey($id)->first()?->account_name : null;

        return self::email($name ?? $staff->calendar['email'] ?? null);
    }

    private static function email(mixed $value): ?string
    {
        $email = is_string($value) ? mb_strtolower(trim($value)) : '';

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }
}
