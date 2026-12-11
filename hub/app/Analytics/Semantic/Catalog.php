<?php

declare(strict_types=1);

namespace App\Analytics\Semantic;

/**
 * Capa semántica (hub/CLAUDE.md §10): una sola definición por métrica, la
 * misma en tableros, exportaciones, «Pregúntale a tus datos» (Fase 4) y API.
 * El texto `definition` es el «¿Cómo se calcula?» de inteligencia.md §1.
 */
final class Catalog
{
    /**
     * @var array<string, array{label: string, unit: string, source: string, definition: string}>
     */
    public const METRICS = [
        'revenue' => ['label' => 'Ventas', 'unit' => 'money', 'source' => 'orders',
            'definition' => 'Suma del total de los pedidos válidos (estado pagado del sitio; excluye fallidos, cancelados, pendientes y en espera hasta que se pagan) por fecha del pedido, en la moneda del negocio. La contraentrega cuenta cuando se cobra. Es la misma definición que el reporte de WooCommerce por estado pagado.'],
        'orders' => ['label' => 'Pedidos', 'unit' => 'count', 'source' => 'orders',
            'definition' => 'Pedidos válidos: en estado pagado del sitio (por defecto «procesando» y «completado»).'],
        'aov' => ['label' => 'Ticket promedio', 'unit' => 'money', 'source' => 'orders',
            'definition' => 'Ventas ÷ pedidos válidos.'],
        'new_customers' => ['label' => 'Clientes nuevos', 'unit' => 'count', 'source' => 'orders',
            'definition' => 'Clientes cuyo primer pedido válido cae en el periodo.'],
        'returning_customers' => ['label' => 'Clientes recurrentes', 'unit' => 'count', 'source' => 'orders',
            'definition' => 'Clientes con un pedido válido en el periodo que ya habían comprado antes.'],
        'cod_pending_orders' => ['label' => 'Contraentregas por confirmar', 'unit' => 'count', 'source' => 'orders',
            'definition' => 'Pedidos contraentrega creados en el periodo que todavía no se cobran (no cuentan como venta).'],
        'cod_pending_revenue' => ['label' => 'Venta por confirmar', 'unit' => 'money', 'source' => 'orders',
            'definition' => 'Total de los pedidos contraentrega pendientes de cobro.'],
        'refunded' => ['label' => 'Reembolsos', 'unit' => 'money', 'source' => 'orders',
            'definition' => 'Monto reembolsado de los pedidos del periodo.'],
        'discount' => ['label' => 'Descuentos', 'unit' => 'money', 'source' => 'orders',
            'definition' => 'Descuentos aplicados a los pedidos válidos.'],
        'net_revenue' => ['label' => 'Ventas netas', 'unit' => 'money', 'source' => 'orders',
            'definition' => 'Ventas − reembolsos − envío − impuestos.'],
        'sessions' => ['label' => 'Sesiones', 'unit' => 'count', 'source' => 'traffic',
            'definition' => 'Visitas al sitio: una sesión termina tras 30 minutos sin actividad o cuando cambia la campaña.'],
        'users' => ['label' => 'Visitantes', 'unit' => 'count', 'source' => 'traffic',
            'definition' => 'Navegadores únicos (cookie de primera parte) con al menos una sesión.'],
        'product_views' => ['label' => 'Sesiones con vista de producto', 'unit' => 'count', 'source' => 'traffic',
            'definition' => 'Sesiones en las que se vio al menos un producto.'],
        'add_to_carts' => ['label' => 'Sesiones con carrito', 'unit' => 'count', 'source' => 'traffic',
            'definition' => 'Sesiones en las que se agregó al menos un producto al carrito.'],
        'checkouts' => ['label' => 'Sesiones con checkout', 'unit' => 'count', 'source' => 'traffic',
            'definition' => 'Sesiones que llegaron a la página de pago.'],
        'purchase_sessions' => ['label' => 'Sesiones con compra', 'unit' => 'count', 'source' => 'traffic',
            'definition' => 'Sesiones que terminaron en un pedido.'],
        'conversion_rate' => ['label' => 'Conversión', 'unit' => 'percent', 'source' => 'traffic',
            'definition' => 'Sesiones con compra ÷ sesiones.'],
        'revenue_per_visitor' => ['label' => 'Ingreso por visitante', 'unit' => 'money', 'source' => 'mixed',
            'definition' => 'Ventas ÷ visitantes únicos.'],
        // Chats, leads y citas (0.29.0, R8): las mismas cifras del Inicio, Resultados y los informes. Solo se parten por fecha.
        'chats' => ['label' => 'Chats', 'unit' => 'count', 'source' => 'chats',
            'definition' => 'Conversaciones en las que el cliente escribió al menos un mensaje en el periodo (WhatsApp, chat de la web, Messenger e Instagram; sin el historial importado de la app de WhatsApp). Solo se parte por fecha.'],
        'chat_sales' => ['label' => 'Ventas desde los chats', 'unit' => 'money', 'source' => 'chats',
            'definition' => 'Lo vendido desde conversaciones: pedidos pagados que cerró la IA o el equipo en el chat y clientes ganados que llegaron por un chat, por fecha de pago, con la ventana de atribución del negocio. Es la cifra de «Ventas desde conversaciones» del Inicio. Solo se parte por fecha.'],
        'chat_orders' => ['label' => 'Ventas cerradas en chats', 'unit' => 'count', 'source' => 'chats',
            'definition' => 'Cuántas ventas forman «Ventas desde los chats». Solo se parte por fecha.'],
        'ai_chat_sales' => ['label' => 'Vendido por la IA', 'unit' => 'money', 'source' => 'chats',
            'definition' => 'La parte de «Ventas desde los chats» que cerró el agente con IA (un carrito suyo o un mensaje suyo con clic). Solo se parte por fecha.'],
        'team_chat_sales' => ['label' => 'Vendido por el equipo en el chat', 'unit' => 'money', 'source' => 'chats',
            'definition' => 'La parte de «Ventas desde los chats» que cerró una persona del equipo desde la bandeja. Solo se parte por fecha.'],
        'leads_new' => ['label' => 'Leads nuevos', 'unit' => 'count', 'source' => 'leads',
            'definition' => 'Oportunidades creadas en el periodo (formularios, chats, páginas de captura, anuncios, cotizador, agenda o a mano). Solo se parte por fecha.'],
        'leads_won' => ['label' => 'Leads ganados', 'unit' => 'count', 'source' => 'leads',
            'definition' => 'Oportunidades marcadas como ganadas en el periodo, por la fecha en que se ganaron. Solo se parte por fecha.'],
        'leads_won_value' => ['label' => 'Valor de los ganados', 'unit' => 'money', 'source' => 'leads',
            'definition' => 'Suma del valor de las oportunidades ganadas en el periodo (las que no tienen valor cuentan 0). Solo se parte por fecha.'],
        'appointments_booked' => ['label' => 'Citas agendadas', 'unit' => 'count', 'source' => 'appointments',
            'definition' => 'Citas que se agendaron en el periodo (por la fecha en que se pidieron, aunque después se movieran o cancelaran). Solo se parte por fecha.'],
        'appointments_completed' => ['label' => 'Citas cumplidas', 'unit' => 'count', 'source' => 'appointments',
            'definition' => 'Citas del periodo (por su hora de inicio) marcadas como cumplidas. Solo se parte por fecha.'],
        'appointments_no_show' => ['label' => 'Citas sin asistencia', 'unit' => 'count', 'source' => 'appointments',
            'definition' => 'Citas del periodo (por su hora de inicio) a las que la persona no llegó. Solo se parte por fecha.'],
    ];

    /** Las fuentes que solo se parten por fecha y no llevan los filtros de los tableros (0.29.0, R8). */
    public const BY_DATE_ONLY = ['chats', 'leads', 'appointments'];

    /** @var array<string, array{label: string, orders: string|null, traffic: string|null}> expresión por fuente */
    public const DIMENSIONS = [
        'date' => ['label' => 'Fecha', 'orders' => 'date', 'traffic' => 'date'],
        'channel' => ['label' => 'Canal', 'orders' => "COALESCE(channel_last, 'unknown')", 'traffic' => 'channel'],
        'device' => ['label' => 'Dispositivo', 'orders' => null, 'traffic' => 'device_type'],
        'city' => ['label' => 'Ciudad', 'orders' => "COALESCE(shipping_city, '')", 'traffic' => 'city'],
        'region' => ['label' => 'Departamento o estado', 'orders' => "COALESCE(shipping_region_code, '')", 'traffic' => 'region'],
        'payment_method' => ['label' => 'Método de pago', 'orders' => "COALESCE(payment_method_title, payment_method_id, '')", 'traffic' => null],
        'site' => ['label' => 'Sitio', 'orders' => 'site_id', 'traffic' => 'site_id'],
    ];

    /** @return array<string, array{label: string, unit: string, source: string, definition: string}> */
    public static function metrics(): array
    {
        return self::METRICS;
    }

    public static function has(string $metric): bool
    {
        return isset(self::METRICS[$metric]);
    }

    public static function source(string $metric): string
    {
        return self::METRICS[$metric]['source'] ?? 'orders';
    }

    /** ¿La métrica es de chats, leads o citas (solo por fecha, sin filtros de los tableros)? */
    public static function byDateOnly(string $metric): bool
    {
        return in_array(self::source($metric), self::BY_DATE_ONLY, true);
    }
}
