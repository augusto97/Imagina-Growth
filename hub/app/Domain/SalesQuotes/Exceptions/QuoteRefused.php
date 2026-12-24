<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Exceptions;

use RuntimeException;

/**
 * No se puede hacer eso con la cotización (0.92.0). El mensaje es para el equipo; la página del cliente pone el suyo según `reason`.
 *
 * @phpstan-type Reason 'conflict'|'locked'|'draft'|'nobody'|'empty'|'missing_price'|'too_big'|'date'|'expired'|'cancelled'|'changed'|'no_name'|'no_signature'|'no_code'|'paid'|'declined'|'settled'|'processing'|'no_account'|'currency'
 */
final class QuoteRefused extends RuntimeException
{
    /**
     * @param  Reason  $reason
     * @param  list<array<string, string|null>>  $changes  con `changed`: qué cambió desde la que la persona estaba viendo (`QuoteContent::changes`)
     */
    private function __construct(public readonly string $reason, string $message, public readonly array $changes = [])
    {
        parent::__construct($message);
    }

    /**
     * @param  Reason  $reason
     * @param  list<array<string, string|null>>  $changes
     */
    public static function because(string $reason, array $changes = []): self
    {
        return new self($reason, match ($reason) {
            'conflict' => __('Otra persona de tu equipo la cambió mientras la editabas. Ábrela de nuevo para ver cómo quedó.'),
            'locked' => __('Esta cotización ya no se cambia. Duplícala para hacer otra.'),
            'draft' => __('Esta cotización todavía no se ha mandado.'),
            'nobody' => __('Elige para quién es la cotización.'),
            'empty' => __('La cotización necesita al menos un renglón que sume.'),
            'missing_price' => __('Falta el precio de un renglón. Escríbelo o quita el renglón.'),
            'too_big' => __('El total es más de lo que se puede cobrar. Revisa las cantidades y los precios.'),
            'date' => __('Elige hasta qué día vale: entre hoy y dentro de un año.'),
            'expired' => __('Esta cotización ya venció. Renuévala para que se pueda aceptar.'),
            'cancelled' => __('Esta cotización se retiró.'),
            'changed' => __('La cotización cambió mientras la persona la estaba viendo.'),
            'no_name' => __('Falta el nombre de quien acepta.'),
            'no_signature' => __('Falta la firma, o la imagen no se pudo leer.'),
            'no_code' => __('Falta comprobar el código.'),
            'paid' => __('Ya pagaron algo de esta cotización, así que no se puede retirar.'),
            'declined' => __('Dijeron que no a esta cotización. Si cambiaron de opinión, anótala como aceptada y cóbrala.'),
            'settled' => __('Ya está todo pagado.'),
            'processing' => __('Hay un pago en camino. Espera a que se confirme antes de cobrar otra vez.'),
            'no_account' => __('Conecta tu pasarela en Conexiones → Cobros para cobrarla con un enlace.'),
            'currency' => __('Tu cuenta de cobros cobra en otra moneda. Cóbrala por fuera y anota el pago.'),
        }, $changes);
    }
}
