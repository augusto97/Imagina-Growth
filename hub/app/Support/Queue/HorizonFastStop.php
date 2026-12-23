<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Contracts\Events\Dispatcher;
use Laravel\Horizon\Events\SupervisorLooped;

/**
 * Horizon sale enseguida al reiniciar y los trabajos en curso terminan solos, con el código con que empezaron (0.84.0,
 * docs/despliegue.md §1). Antes esperaba al más largo: con una importación en marcha, cada actualización dejaba los chats, los
 * mensajes y las automatizaciones detenidos hasta 10 minutos, y a los 10 la cortaba.
 *
 * Es el `fast_termination` de Horizon, que solo sirve si systemd no corta lo que quede al salir el proceso principal
 * (`KillMode=process`). Por eso lo pide la misma unidad que trae ese modo, con una variable: en un servidor con la unidad
 * anterior Horizon espera como siempre. Y si una actualización vuelve atrás y repone la unidad anterior, también espera.
 */
final class HorizonFastStop
{
    /** La pone infra/systemd/growth-horizon.service junto con KillMode=process. */
    public const FLAG = 'GROWTH_HORIZON_FAST_STOP';

    public static function boot(Dispatcher $events): void
    {
        if (getenv(self::FLAG) !== '1') {
            return;
        }
        config(['horizon.fast_termination' => true]);
        $events->listen(SupervisorLooped::class, static function (): void {
            config(['horizon.fast_termination' => self::unitKeepsWorkers()]);
        });
    }

    /** ¿La unidad instalada deja terminar a los trabajadores? Si no se puede leer, manda la que lo arrancó. */
    public static function unitKeepsWorkers(?string $unit = null): bool
    {
        $text = @file_get_contents($unit ?? (string) config('growth.horizon_unit'));

        return $text === false || preg_match('/^KillMode=process\s*$/m', $text) === 1;
    }
}
