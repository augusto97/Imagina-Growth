<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use Illuminate\Support\Str;

/**
 * El agente nunca confirma un pago (0.16.0, inteligencia.md §6.13): si el cliente mandó un comprobante, una respuesta que
 * lo da por recibido, aprobado o confirmado se corrige una vez y, si insiste, sale un texto fijo y seguro. «Recibimos tu
 * comprobante» sí se puede decir: es el pago lo que verifica el equipo.
 */
final class PaymentClaims
{
    private const PATTERNS = [
        // «pago confirmado», «tu pago de $85.000 quedó aprobado», «la transferencia que hiciste ya fue recibida».
        '/\b(pago|transferencia|consignacion|abono|deposito)s?\b(?:\s+(?:de|por|del|que|hiciste|realizaste|enviaste|cop|pesos|\$?[\d.,]+))*\s+(ya\s+)?(fue\s+|esta\s+|quedo\s+|queda\s+|ha\s+sido\s+|aparece\s+)?(confirmad|aprobad|recibid|verificad|registrad|acreditad|validad|exitos)[oa]s?\b/',
        '/\b(confirm|verific|valid|acredit)(o|amos|e|ado|ada)\s+(tu|el|su|la)\s+(pago|transferencia|consignacion|abono|deposito)\b/',
        '/\b(ya\s+)?(recibimos|recibi|nos\s+llego|me\s+llego|llego|entro|vimos|vi|tenemos|esta)\s+(tu|el|su|la)\s+(pago|dinero|plata|transferencia|consignacion|abono|deposito)\b/',
        '/\b(tu|el|su)\s+(pago|dinero|plata|transferencia)\s+(ya\s+)?(llego|entro|esta\s+listo|quedo\s+listo|se\s+reflejo|esta\s+reflejado)\b/',
        '/\bpago\s+(ok|listo)\b/',
    ];

    public static function confirms(string $reply): bool
    {
        $text = strtolower(Str::ascii($reply));
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Lo que se le pide al modelo en la corrección. */
    public static function correction(): string
    {
        return 'El cliente envió un comprobante y tú no puedes confirmar pagos: no digas que el pago llegó, entró, quedó aprobado o confirmado. '
            .'Agradécele y dile que el equipo lo verifica y le confirma.';
    }

    /** El texto fijo si la corrección también lo confirma. */
    public static function safeReply(): string
    {
        return __('¡Gracias por enviar el comprobante! Nuestro equipo lo verifica y te avisamos apenas quede listo.');
    }
}
