<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Watches\WatchedRun;
use App\Domain\Messaging\Models\Message;

/**
 * La única puerta para saber si un recorrido ya no hace falta (0.93.0): el pedido por el que empezó se cerró (`TriggerOrder`), la
 * cotización ya no espera respuesta (0.92.0, `TriggerQuote`) o ya pasó lo que no pasaba (`WatchedRun`). Devuelve el motivo con el que termina, que es el mismo de `flow.exited` y del mensaje que no sale.
 */
final class RunOver
{
    /** Los motivos con los que un recorrido sale antes de tiempo, y no «terminó». */
    public const REASONS = [TriggerOrder::REASON, TriggerQuote::REASON, WatchedRun::REASON];

    /** Al retomar una espera. */
    public static function reason(FlowRun $run): ?string
    {
        return TriggerOrder::closed($run) ? TriggerOrder::REASON : self::rest($run);
    }

    /** Justo antes de escribirle a la persona. */
    public static function silences(FlowRun $run): ?string
    {
        return TriggerOrder::silences($run) ? TriggerOrder::REASON : self::rest($run);
    }

    /** Lo mismo para un mensaje que ya había salido del recorrido y esperaba en la fila. */
    public static function silencesMessage(Message $message): ?string
    {
        $run = PurchaseSinceTrigger::run($message);

        return $run !== null ? self::silences($run) : null;
    }

    /** Lo que se mira igual en los dos momentos. */
    private static function rest(FlowRun $run): ?string
    {
        return TriggerQuote::closed($run) ? TriggerQuote::REASON : (WatchedRun::over($run) ? WatchedRun::REASON : null);
    }
}
