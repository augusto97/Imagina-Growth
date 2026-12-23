<?php

declare(strict_types=1);

namespace App\Support\Queue;

/**
 * Los correos de la cuenta y los informes que van por la cola se reintentan (0.84.0): al minuto, a los 5, a los 15 y a la hora. Los
 * trabajadores de `default` intentan una sola vez (`config/horizon.php`), y un tropiezo del servidor de correo dejaba a la persona
 * esperando un enlace que no iba a llegar.
 */
trait RetriesMail
{
    public int $tries = 5;

    /** @return list<int> Segundos de espera antes de cada intento. */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }
}
