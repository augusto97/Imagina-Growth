<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Sheets;

use App\Domain\Sheets\Support\SheetText;

/**
 * Lo que se propone al elegir las columnas de una hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4), por su título. Es solo una
 * propuesta: la persona ve la hoja y decide.
 *
 * **Lo que el agente puede decir empieza por lo que es seguro de decir.** Un título que no se conoce queda sin marcar: marcar uno de más le
 * contaría a un cliente lo que no debía saber, y eso no se deshace; uno de menos se nota en la prueba.
 */
final class SheetGuess
{
    private const NAMES = 'productos?|articulos?|items?|nombre|servicios?|platos?|menu|descripcion|modelos?|materiales|repuestos?|cursos?|programas?|habitacion|inmuebles?|propiedad|vehiculos?|tratamientos?|procedimientos?|medicamentos?|titulo|plan|planes|paquetes?|libros?';

    private const CODES = 'referencias?|ref|sku|cod|codigos?|codigo de barras|ean|isbn|placa';

    private const PRIVATE = 'costos?|proveedor(?:es)?|compras?|margen|utilidad|ganancia|rentabilidad|intern[oa]s?|mayoristas?|distribuidor(?:es)?|notas?|comentarios?|observacion(?:es)?|claves?|contrasenas?|usuarios?'
        .'|comision(?:es)?|cedulas?|nit|rfc|bancos?|deudas?|saldos?|clientes?|telefonos?|celular(?:es)?|whatsapp|correos?|email|minimos?|responsables?|empleados?|vendedor(?:es)?|asesor(?:es)?|sueldos?|salarios?|punto de pedido|bodega';

    private const PUBLIC = 'precios?|valor|vlr|pvp|tarifas?|iva|existencias?|stock|inventario|cantidad|cant|disponibles?|disponibilidad|unidad(?:es)?|und|medidas?|dimensiones|tamanos?|tallas?|color(?:es)?|peso|presentacion|marcas?|categorias?'
        .'|linea|tipo|material|horarios?|dias?|duracion|sedes?|ciudad|direccion|garantia|descuentos?|ofertas?|promocion(?:es)?|incluye|caracteristicas?|detalles?|enlace|link|url|entrega|envio|capacidad|sabor(?:es)?|ingredientes|edad|nivel|modalidad|requisitos';

    /** Fechas que dice la persona: no son la del momento en que se anota. */
    private const ASKED_DATE = 'entrega|reserva|cita|evento|nacimiento|llegada|salida|visita|vencimiento|viaje|recogida|preferida|deseada|necesita|inicio|fin';

    /** Lo que llena el negocio después, o una cifra que el agente no debe inventar. */
    private const OURS = 'estado|responsable|asesor|atendido|atiende|vendedor|encargado|pagado|pago|abono|saldo|costo|total|subtotal|precio|valor|vlr|factura|guia|seguimiento|revisado|entregado|despachado|cerrado|resuelto|solucion|intern[oa]s?|comision';

    /** @return 'name'|'code'|'say'|'private'|null por cuál se busca, cuál se puede decir y cuál conviene dejar por fuera; null, no se sabe */
    public static function lookup(string $title): ?string
    {
        $t = SheetText::title($title);

        return match (true) {
            self::has($t, self::PRIVATE) => 'private',
            self::has($t, self::CODES) => 'code',
            self::has($t, self::NAMES) && ! self::has($t, 'precios?|valor|cantidad') => 'name',
            self::has($t, self::PUBLIC) => 'say',
            default => null,
        };
    }

    /**
     * Por cuál se nombra una fila, entre las columnas por las que se busca: la del nombre y, si no se reconoce, la primera que no sea una
     * referencia. «¿Es V-101?» no le dice nada a un cliente. El panel sigue la misma regla (`namedBy`).
     *
     * @param  list<string>  $titles
     */
    public static function naming(array $titles): int
    {
        $guesses = array_map(self::lookup(...), $titles);
        $name = array_search('name', $guesses, true);
        if ($name !== false) {
            return $name;
        }
        foreach ($guesses as $i => $guess) {
            if ($guess !== 'code') {
                return $i;
            }
        }

        return 0;
    }

    /**
     * Qué va en esa columna al anotar: lo pone la app (`date`, `name`, `phone`, `email`, `chat`, `code`), lo pregunta el agente (`field`) o
     * nada (null).
     *
     * @return array{source: string|null, type: string, required: bool}
     */
    public static function append(string $title): array
    {
        $t = SheetText::title($title);
        $asks = fn (string $type, bool $required = true): array => ['source' => 'field', 'type' => $type, 'required' => $required];
        $puts = fn (?string $source): array => ['source' => $source, 'type' => 'string', 'required' => false];

        return match (true) {
            $t === '' => $puts(null),
            self::has($t, 'fecha|dia') => self::has($t, self::ASKED_DATE) ? $asks('date') : $puts('date'),
            self::has($t, 'chat|conversacion') => $puts('chat'),
            self::has($t, 'codigo de registro|radicado|consecutivo|(?:numero|no|n) (?:de )?(?:pedido|orden|solicitud|caso|reclamo|registro)') || $t === 'id' => $puts('code'),
            self::has($t, 'telefonos?|celular|cel|tel|whatsapp|movil') => $puts('phone'),
            self::has($t, 'correo|email|e mail|mail') => $puts('email'),
            self::has($t, self::OURS) => $puts(null),
            self::has($t, 'cantidad|cant|unidades|und|personas|cupos|puestos|noches') => $asks('integer'),
            self::has($t, 'cliente|contacto|interesado|solicitante|comprador|persona|nombre completo') || $t === 'nombre' || $t === 'nombres' => $puts('name'),
            self::has($t, 'notas?|observacion(?:es)?|comentarios?|detalles?') => $asks('string', false),
            default => $asks('string'),
        };
    }

    private static function has(string $title, string $words): bool
    {
        return preg_match('/\b(?:'.$words.')\b/', $title) === 1;
    }
}
