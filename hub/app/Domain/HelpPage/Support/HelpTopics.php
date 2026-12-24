<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Knowledge\Support\KnowledgeText;

/**
 * Los temas de la página de ayuda (0.91.0): los de siempre para empezar, y el que se propone para cada respuesta por sus palabras, sin IA. El
 * negocio los cambia, los ordena y agrega los suyos (`HelpSettings`). Lo que no tiene tema va en «Otras preguntas», al final.
 *
 * @phpstan-type Topic array{key: string, name: string}
 */
final class HelpTopics
{
    /** El tema de lo que no tiene uno. Va en la dirección, así que nadie lo puede usar para otro. */
    public const OTHER = 'otras';

    public const MAX = 20;

    public const NAME_MAX = 60;

    /** Con qué palabras se reconoce cada uno; la primera lista que gana, gana. */
    private const WORDS = [
        'pagos' => 'pago pagar pagan nequi daviplata pse tarjeta efectivo contraentrega transferencia cuota oxxo paypal zelle factura credito addi sistecredito consignar consignacion',
        'envios' => 'envio enviar envian domicilio despacho despachan entrega entregan llega flete cobertura transportadora guia paqueteria delivery',
        'cambios' => 'cambio cambiar cambian devolucion devolver devuelvo devuelven reembolso garantia retracto danado defectuoso roto reclamo',
        'citas' => 'cita reserva reservar agendar agenda turno reprogramar valoracion',
        'horarios' => 'horario hora abren abierto cierran atienden sabado domingo festivo direccion ubicacion ubicado sede sucursal parqueadero queda quedan',
        'pedidos' => 'pedido orden compra comprar rastrear seguimiento carrito cancelar',
    ];

    /** @return list<Topic> con los que empieza. `$services`: un negocio que no vende productos (`HelpAudience`) */
    public static function defaults(bool $services = false): array
    {
        if ($services) {
            return [
                ['key' => 'citas', 'name' => (string) __('Citas')],
                ['key' => 'cambios', 'name' => (string) __('Cancelaciones y garantías')],
                ['key' => 'pagos', 'name' => (string) __('Pagos')],
                ['key' => 'horarios', 'name' => (string) __('Horarios y dónde estamos')],
            ];
        }

        return [
            ['key' => 'envios', 'name' => (string) __('Envíos')],
            ['key' => 'cambios', 'name' => (string) __('Cambios y devoluciones')],
            ['key' => 'pagos', 'name' => (string) __('Pagos')],
            ['key' => 'pedidos', 'name' => (string) __('Pedidos')],
            ['key' => 'citas', 'name' => (string) __('Citas')],
            ['key' => 'horarios', 'name' => (string) __('Horarios y dónde estamos')],
        ];
    }

    /** El tema que parece, o null. El título pesa más que lo de adentro, que sin una palabra en el título necesita dos: «seca en 2 horas» no es un horario. */
    public static function guess(string $title, string $body = ''): ?string
    {
        $title = array_flip(self::tokens($title));
        $body = array_flip(array_slice(self::tokens($body), 0, 80));
        $best = null;
        $top = 0;
        foreach (self::WORDS as $key => $words) {
            $known = array_flip(explode(' ', KnowledgeText::normalize($words)));
            $score = 4 * count(array_intersect_key($known, $title)) + count(array_intersect_key($known, $body));
            if ($score > $top && $score > 1) {
                [$best, $top] = [$key, $score];
            }
        }

        return $best;
    }

    /** @return list<string> */
    private static function tokens(string $text): array
    {
        return array_values(array_filter(explode(' ', KnowledgeText::normalize((string) preg_replace('/contra\s+entrega/iu', 'contraentrega', $text)))));
    }
}
