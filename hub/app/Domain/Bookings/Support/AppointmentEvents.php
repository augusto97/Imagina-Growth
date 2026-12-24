<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;

/** Eventos del hub de la agenda (eventos.md v5; el pago, v20): `appointment.*`, sin datos personales. */
final class AppointmentEvents
{
    public static function booked(Workspace $workspace, Appointment $a, BookingService $service): void
    {
        app(HubEvents::class)->emit($workspace, 'appointment.booked', self::props($a, $service), $a->contact_id, BookingSettings::site($workspace), eventId: self::id($a, 'booked'));
    }

    /**
     * Lo que dice una cita, con los nombres de `appointment.booked`. También lo lleva la automatización que empieza cuando sigue sin
     * confirmar (0.93.0, `Watches\AppointmentUnconfirmed`): sus mensajes y sus condiciones son los mismos.
     *
     * @return array<string, mixed>
     */
    public static function props(Appointment $a, BookingService $service): array
    {
        return [
            'appointment_id' => $a->publicId(), 'service_id' => $service->publicId(), 'service_name' => $service->name,
            'staff_id' => $a->staff_id !== null ? PrefixedId::encode('sf', $a->staff_id) : null,
            'starts_at' => CarbonImmutable::instance($a->starts_at)->utc()->toIso8601ZuluString(),
            'duration_min' => $service->duration_min, 'location' => $service->location, 'channel' => $a->channel,
            'lead_id' => $a->lead_id !== null ? PrefixedId::encode('ld', $a->lead_id) : null,
            // Lo que valía al agendar y si ya lo pagó (0.79.0); sin precio no van.
        ] + ($a->price !== null ? ['paid' => $a->payment_status === 'paid', 'price' => (string) $a->price, 'currency' => $a->currency] : [])
            // Se reservó con un anticipo (v23, 0.82.0): `price` es lo que pagó, `total` lo que vale y lo que falta.
            + ($a->hasDeposit() ? ['total' => (string) $a->total, 'balance_due' => (string) $a->balance_due] : [])
            // Usó una sesión de su paquete (v24, 0.83.0): cuál y cuántas le quedan.
            + self::package($a);
    }

    public static function rescheduled(Workspace $workspace, Appointment $a, CarbonImmutable $from, string $by): void
    {
        app(HubEvents::class)->emit($workspace, 'appointment.rescheduled', [
            'appointment_id' => $a->publicId(), 'from_starts_at' => $from->utc()->toIso8601ZuluString(),
            'starts_at' => CarbonImmutable::instance($a->starts_at)->utc()->toIso8601ZuluString(), 'by' => $by,
        ], $a->contact_id, BookingSettings::site($workspace));
    }

    /** `reason` (texto libre del equipo); `refunded`: se devolvió el pago y la cita se canceló sola (0.79.0). */
    public static function cancelled(Workspace $workspace, Appointment $a, string $by, ?string $reason): void
    {
        app(HubEvents::class)->emit($workspace, 'appointment.cancelled', ['appointment_id' => $a->publicId(), 'by' => $by, 'reason' => $reason],
            $a->contact_id, BookingSettings::site($workspace), eventId: self::id($a, 'cancelled'));
    }

    /**
     * v8: la cita quedó confirmada (botón o «Confirmo» por WhatsApp, enlace de la cita o el panel). Una vez por hora de
     * la cita: si se reprograma y se vuelve a confirmar, sale otra.
     *
     * @param  'contact'|'staff'|'system'  $by
     */
    public static function confirmed(Workspace $workspace, Appointment $a, string $by): void
    {
        $starts = CarbonImmutable::instance($a->starts_at)->utc();
        app(HubEvents::class)->emit($workspace, 'appointment.confirmed', [
            'appointment_id' => $a->publicId(), 'service_id' => PrefixedId::encode('bs', $a->service_id),
            'starts_at' => $starts->toIso8601ZuluString(), 'by' => $by,
        ], $a->contact_id, BookingSettings::site($workspace), eventId: self::id($a, 'confirmed:'.$starts->getTimestamp()));
    }

    /** @param  bool  $startsFlows  false (0.94.0): cuenta, pero no empieza automatizaciones ni encuestas (una cita vieja que se marca tarde) */
    public static function status(Workspace $workspace, Appointment $a, string $status, bool $startsFlows = true): void
    {
        $event = $status === 'no_show' ? 'appointment.no_show' : 'appointment.completed';
        app(HubEvents::class)->emit($workspace, $event, ['appointment_id' => $a->publicId(), 'service_id' => PrefixedId::encode('bs', $a->service_id)],
            $a->contact_id, BookingSettings::site($workspace), eventId: self::id($a, $status), startsFlows: $startsFlows);
    }

    /** @return array{package_id?: string, sessions_left?: int} */
    private static function package(Appointment $a): array
    {
        $purchase = $a->package_purchase_id !== null ? PackagePurchase::query()->find($a->package_purchase_id) : null;

        return $purchase !== null ? ['package_id' => PrefixedId::encode(BookingPackage::ID_PREFIX, $purchase->package_id), 'sessions_left' => $purchase->remaining] : [];
    }

    /** UUID determinista: el mismo cambio nunca se emite dos veces. */
    private static function id(Appointment $a, string $what): string
    {
        return Uuid::uuid5('6f1b3c2a-4d5e-5f60-8a9b-0c1d2e3f4a5b', 'appointment:'.$a->id.':'.$what)->toString();
    }
}
