<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use Illuminate\Support\Str;

/**
 * El agente nunca confirma un pago (0.16.0, inteligencia.md §6.13): una respuesta que lo da por recibido, aprobado o
 * confirmado se corrige una vez y, si insiste, sale un texto fijo y seguro. «Recibimos tu comprobante» sí se puede decir:
 * es el pago lo que verifica el equipo. Desde la 0.42.0 se revisa en toda respuesta, no solo cuando llegó un comprobante
 * (un «ya te pagué» escrito basta para que el modelo lo dé por bueno); lo que va en condición («apenas recibimos tu
 * pago, te enviamos el pedido») no es una confirmación.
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
        // «El banco ya nos avisó» (0.96.0): aunque sea cierto, falta que una persona diga de quién es.
        '/\b(?:el|tu|nuestro)\s+banco\s+(?:ya\s+)?(?:nos\s+|me\s+|lo\s+)?(?:aviso|confirmo|notifico|reporto|registro|informo|avisa|confirma|reporta|registra)\b/',
    ];

    /** Una parte de la frase que empieza así habla de lo que pasará, no de lo que ya pasó. */
    private const CONDITION = '/^(?:cuando|apenas|una\s+vez(?:\s+que)?|en\s+cuanto|tan\s+pronto(?:\s+como)?|despues\s+de\s+que|si|al)\b/';

    /** Lo que va justo antes de «llegó tu pago» y lo niega. */
    private const DENIES = '/\b(?:no|aun|todavia|tampoco|nunca)(?:\s+(?:no|nos|me|se|te|lo|la|ha|han|ya))*\s+$/';

    public static function confirms(string $reply): bool
    {
        $text = strtolower(Str::ascii($reply));
        foreach (preg_split('/[!?;:\n]+|[.,](?=\s|$)/', $text) ?: [] as $part) {
            $part = trim($part, " \t\r\n\"'*_~-");
            if ($part === '' || preg_match(self::CONDITION, $part) === 1) {
                continue;
            }
            foreach (self::PATTERNS as $pattern) {
                // «Todavía no nos llegó tu pago» no lo da por bueno (0.87.0: una persona puede contestar que no ha llegado).
                if (preg_match($pattern, $part, $m, PREG_OFFSET_CAPTURE) === 1 && preg_match(self::DENIES, substr($part, 0, $m[0][1])) !== 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Lo que se le pide al modelo en la corrección; `$receipt`: el cliente mandó un comprobante en este chat. */
    public static function correction(bool $receipt = true): string
    {
        return ($receipt ? 'El cliente envió un comprobante y tú' : 'Tú').' no puedes confirmar pagos: no digas que el pago llegó, entró, quedó aprobado o confirmado. '
            .($receipt ? 'Agradécele y dile que el equipo lo verifica y le confirma.' : 'Dile que el equipo verifica los pagos y le confirma.');
    }

    /** El texto fijo si la corrección también lo confirma. */
    public static function safeReply(bool $receipt = true): string
    {
        return $receipt
            ? __('¡Gracias por enviar el comprobante! Nuestro equipo lo verifica y te avisamos apenas quede listo.')
            : __('Nuestro equipo verifica los pagos y te avisamos apenas quede confirmado.');
    }
}
