<?php

declare(strict_types=1);

namespace App\Domain\Flows\Watches;

/**
 * Un momento en el que la automatización le recuerda a una persona que pague (0.93.0): un enlace sin pagar o una suscripción que se va a cobrar.
 * Lo que mande sigue las reglas de un recordatorio de pago (`Support\MoneyReminder`).
 */
interface RemindsMoney extends WatchedMoment
{
    /** La tabla de lo que se cobra: su `reminded_at` dice cuándo se le recordó por última vez, por aquí o por donde sea. */
    public function reminderTable(): string;
}
