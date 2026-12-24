<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Support\Ids\PrefixedId;
use Illuminate\Support\Str;

/**
 * IDs de los botones con los que el cliente confirma o rechaza una acción que cambia algo (0.22.0,
 * docs/diseno/acciones-revisor.md §3.2), como `ChatBookingIds` de la agenda:
 *
 * - `act1:y:{ejecución}`: «Sí, confirmar».
 * - `act1:n:{ejecución}`: «No».
 *
 * Vuelven como `button_payload` (o como número en un canal sin botones, `InboundHandler::numberedChoice`) y los atiende
 * `ActionConfirmationReply` sin pasar por el modelo. Nada se confía: la ejecución se busca en el espacio de trabajo del
 * número que recibió y debe ser de la misma conversación.
 */
final class ActionConfirmationIds
{
    public const PREFIX = 'act1:';

    /** Lo que confirma escrito (sin tildes, signos ni cortesías). */
    private const YES = ['si', 'sii', 'siii', 'confirmo', 'si confirmo', 'si confirmar', 'confirmar', 'dale', 'de acuerdo', 'hagale', 'correcto', 'ok', 'okay', 'oki', 'si dale', 'si de acuerdo', 'si correcto',
        // Lo que se le contesta a «¿Abro el caso?» o a un resumen (0.93.0).
        'abrelo', 'si abrelo', 'abre el caso', 'si abre el caso', 'registralo', 'si registralo', 'hazlo', 'si hazlo', 'adelante', 'si adelante', 'claro', 'si claro', 'claro que si', 'esta bien', 'si esta bien'];

    /** Lo que rechaza escrito. */
    private const NO = ['no', 'nop', 'cancelar', 'cancela', 'mejor no', 'no confirmo', 'no mejor no'];

    /** Cortesías que no cambian la respuesta («sí, gracias», «no, por favor»). */
    private const COURTESY = ['gracias', 'muchas gracias', 'por favor', 'porfa', 'porfavor'];

    public static function yes(string $runId): string
    {
        return self::PREFIX.'y:'.$runId;
    }

    public static function no(string $runId): string
    {
        return self::PREFIX.'n:'.$runId;
    }

    public static function is(?string $payload): bool
    {
        return is_string($payload) && str_starts_with($payload, self::PREFIX);
    }

    /** @return array{confirm: bool, run: string}|null */
    public static function parse(?string $payload): ?array
    {
        if (! self::is($payload) || preg_match('/^act1:([yn]):([0-9A-Z]{26})$/', (string) $payload, $m) !== 1 || ! PrefixedId::isUlid($m[2])) {
            return null;
        }

        return ['confirm' => $m[1] === 'y', 'run' => $m[2]];
    }

    /**
     * Un texto corto (hasta 4 palabras) que confirma (true), rechaza (false) o no dice ninguna de las dos (null). Solo vale
     * cuando hay una sola acción esperando en el chat. Es una lista cerrada: «sí, pero cambia la dirección» no confirma.
     */
    public static function shortAnswer(string $text): ?bool
    {
        $t = ' '.trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9 ]+/', ' ', strtolower(Str::ascii($text))))).' ';
        if (trim($t) === '' || count(explode(' ', trim($t))) > 4) {
            return null;
        }
        foreach (self::COURTESY as $c) {
            $t = str_replace(' '.$c.' ', ' ', $t);
        }
        $t = trim($t);
        if (in_array($t, self::NO, true)) {
            return false;
        }

        return in_array($t, self::YES, true) ? true : null;
    }
}
