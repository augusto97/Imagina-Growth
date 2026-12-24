<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Capture\Models\FormSubmission;
use App\Domain\Capture\Models\LandingSubmission;
use App\Domain\Capture\Models\LeadAdLead;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;

/** El código de cada fila: el mismo id público que muestra la app en sus direcciones y en sus archivos. No dice nada de la persona. */
final class ExportCodes
{
    public const PREFIXES = [
        'lead' => Lead::ID_PREFIX, 'order' => Order::ID_PREFIX, 'charge' => PaymentLink::ID_PREFIX, 'appointment' => Appointment::ID_PREFIX, 'contact' => Contact::ID_PREFIX,
        'submission' => FormSubmission::ID_PREFIX, 'landing' => LandingSubmission::ID_PREFIX, 'ad' => LeadAdLead::ID_PREFIX, 'widget' => 'wc',
    ];

    public static function of(string $record, string $id): string
    {
        return self::PREFIXES[$record].'_'.$id;
    }

    /** @return array{0: string, 1: string}|null el registro y su id, o null si no es un código nuestro */
    public static function read(string $code): ?array
    {
        $record = preg_match('/^([a-z]{2,4})_([0-9A-Z]{1,26})$/', trim($code), $m) === 1 ? array_search($m[1], self::PREFIXES, true) : false;

        return $record === false ? null : [$record, $m[2]];
    }
}
