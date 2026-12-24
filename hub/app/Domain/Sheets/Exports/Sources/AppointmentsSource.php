<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports\Sources;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Sheets\Exports\ExportRecord;
use App\Domain\Sheets\Exports\ExportScope;
use Illuminate\Support\Facades\DB;

/**
 * Las citas, por su hora: entran las que se agendan desde que se empezó a guardar y las que ya estaban agendadas para después, aunque no
 * se pida «lo anterior»: una hoja de citas sin las de mañana no sirve.
 */
final class AppointmentsSource extends ExportSource
{
    public function columns(ExportScope $scope): array
    {
        $paid = Appointment::query()->whereNotNull('payment_status')->exists();
        $deposits = $paid && Appointment::query()->whereNotNull('total')->exists();
        $decimals = self::decimals($scope->currency());

        return [
            self::column('starts_at', 'datetime', true),
            self::column('service', 'text', true),
            ...array_values(self::personColumns('customer', email: false)),
            self::column('staff', 'text', true),
            self::column('status', 'text', true),
            self::column('price', 'money', $paid, $decimals, 'value'),
            self::column('payment', 'text', $paid),
            self::column('due', 'money', $deposits, $decimals),
            self::column('via'),
            self::column('booked_at', 'datetime'),
            self::column('url'),
        ];
    }

    public function values(ExportScope $scope, array $ids): array
    {
        $appointments = Appointment::query()->whereIn('id', $ids['appointment'] ?? [])->get();
        $people = self::people($appointments->pluck('contact_id'));
        $services = BookingService::query()->whereIn('id', $appointments->pluck('service_id')->unique()->values()->all())->pluck('name', 'id')->all();
        $staff = BookingStaff::query()->whereIn('id', $appointments->pluck('staff_id')->filter()->unique()->values()->all())->pluck('name', 'id')->all();
        $out = [];
        foreach ($appointments as $a) {
            $due = self::money($a->balance_due);
            $out[$a->id] = new ExportRecord([
                'starts_at' => self::time($scope, $a->starts_at),
                'service' => $services[$a->service_id] ?? null,
                ...self::person($people[$a->contact_id] ?? null),
                'staff' => $staff[(string) $a->staff_id] ?? null,
                'status' => self::word('sheets.appointment', $a->status),
                'price' => self::money($a->total ?? $a->price),
                'payment' => $a->payment_status === null ? null : self::word('sheets.appointment_payment', $a->payment_status === 'paid' && (float) $due > 0 ? 'deposit' : $a->payment_status),
                'due' => (float) $due > 0 ? $due : null,
                'via' => self::word('sheets.appointment_via', $a->channel),
                'booked_at' => self::time($scope, $a->getAttribute('created_at')),
                'url' => $scope->url('agenda?cita='.$a->publicId()),
            ], $a->contact_id, $scope->reaches($a->getAttribute('created_at')) || $scope->reaches($a->starts_at));
        }

        return $out;
    }

    protected function parts(ExportScope $scope): array
    {
        return [['record' => 'appointment', 'query' => DB::table('appointments')->where('appointments.workspace_id', $scope->workspace->id),
            'id' => 'appointments.id', 'at' => 'appointments.starts_at', 'contact' => 'appointments.contact_id']];
    }
}
