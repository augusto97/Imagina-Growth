<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Calendars;

use RuntimeException;

/**
 * No se pudo leer lo ocupado del calendario de una persona (0.69.8). `permission`: el calendario no deja leer la
 * disponibilidad (403; en Google, la casilla «Ver tu disponibilidad» desmarcada al conectar) y la agenda lo avisa.
 */
final class BusyLookupFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permission = false)
    {
        parent::__construct($message);
    }
}
