<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderAction;
use App\Domain\Inbox\Support\ProductPhotos;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Money\Decimal;

/**
 * **La** regla de los pedidos desde el chat (0.48.0, competencia-funciones-2026-12.md, modulos.md M11): qué se puede
 * pedir de un pedido (`cancel`, `address` y `prepay`, la contraentrega que pasa a pago anticipado), cuándo no
 * (`blocked`), cómo se le pregunta al cliente (`question`, con dos botones `oac:{id}:y|n`) y los ajustes del negocio
 * (`workspaces.settings.orders`: `prepay {enabled, discount_type, discount_value, hours}` y `cod_cancel`).
 *
 * Nada cambia en la tienda sin que el cliente toque «Sí» en el chat: el equipo o el agente piden, el cliente confirma y
 * solo entonces el sitio lo hace con su comando firmado (api-connector.md §6), que vuelve a revisar que el pedido no se
 * haya despachado. El hub solo ve el estado del pedido; la guía de envío la revisa el plugin.
 */
final class OrderActions
{
    public const KINDS = ['cancel', 'address', 'prepay'];

    /** Lo que sigue abierto (esperando al cliente o, en el pago anticipado, el pago). */
    public const OPEN = ['asked', 'link_sent'];

    /** Estados de WooCommerce en los que un pedido todavía se puede cambiar (el plugin además revisa la guía). */
    public const CHANGEABLE = ['pending', 'on-hold', 'processing'];

    /** Cuánto espera la respuesta del cliente. */
    public const ASK_HOURS = 24;

    /** Pago anticipado: tope del descuento en porcentaje y límites de la espera del pago. */
    public const PERCENT_MAX = 30;

    public const HOURS_MIN = 2;

    public const HOURS_MAX = 72;

    /** Los botones de la plantilla de la contraentrega (flujo 6, `wa_cod_confirm`). */
    public const COD_CONFIRM = 'cod_confirm';

    public const COD_CANCEL = 'cod_cancel';

    /** Qué tan atrás se busca el pedido contraentrega de un toque sin referencia. */
    public const COD_LOOKBACK_DAYS = 3;

    /** Prefijo de las claves de los mensajes automáticos de esta función (no cuentan como respuesta de una persona). */
    public const AUTO_KEY = 'auto:order:';

    /** @var array{prepay: array{enabled: bool, discount_type: string, discount_value: string, hours: int}, cod_cancel: bool} */
    public const DEFAULTS = [
        'prepay' => ['enabled' => false, 'discount_type' => 'percent', 'discount_value' => '5', 'hours' => 24],
        'cod_cancel' => true,
    ];

    /** @return array{prepay: array{enabled: bool, discount_type: string, discount_value: string, hours: int}, cod_cancel: bool} */
    public static function settings(Workspace $workspace): array
    {
        $settings = (array) ($workspace->settings ?? []);

        return self::normalize(is_array($settings['orders'] ?? null) ? $settings['orders'] : []);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{prepay: array{enabled: bool, discount_type: string, discount_value: string, hours: int}, cod_cancel: bool}
     */
    public static function normalize(array $value): array
    {
        $prepay = is_array($value['prepay'] ?? null) ? $value['prepay'] : [];
        $type = in_array($prepay['discount_type'] ?? null, ['percent', 'fixed', 'none'], true) ? (string) $prepay['discount_type'] : self::DEFAULTS['prepay']['discount_type'];
        $raw = $prepay['discount_value'] ?? self::DEFAULTS['prepay']['discount_value'];
        $amount = is_numeric($raw) ? max(0.0, (float) $raw) : (float) self::DEFAULTS['prepay']['discount_value'];
        if ($type === 'percent') {
            $amount = min((float) self::PERCENT_MAX, $amount);
        }
        if ($type !== 'none' && $amount <= 0) {
            $type = 'none';
        }
        $hours = is_numeric($prepay['hours'] ?? null) ? (int) $prepay['hours'] : self::DEFAULTS['prepay']['hours'];

        return [
            'prepay' => [
                'enabled' => (bool) ($prepay['enabled'] ?? false),
                'discount_type' => $type,
                'discount_value' => $type === 'none' ? '0' : rtrim(rtrim(Decimal::of((string) $amount), '0'), '.'),
                'hours' => max(self::HOURS_MIN, min(self::HOURS_MAX, $hours)),
            ],
            'cod_cancel' => (bool) ($value['cod_cancel'] ?? self::DEFAULTS['cod_cancel']),
        ];
    }

    /**
     * Por qué no se puede pedir eso de ese pedido, o null si se puede: `status` (ya no se puede cambiar: despachado,
     * completado o cancelado), `not_cod` (el pago anticipado es solo para la contraentrega), `site_off`, `plugin_old` o
     * `paid` (cancelar un pedido pagado por una pasarela: hay que devolver el dinero desde WooCommerce). Primero lo del
     * pedido (0.84.0): actualizar el plugin no hace cancelable uno que ya se entregó.
     */
    public static function blocked(Order $order, ?Site $site, string $kind): ?string
    {
        if (! in_array($order->status, self::CHANGEABLE, true)) {
            return 'status';
        }
        if ($kind === 'prepay' && ! $order->is_cod) {
            return 'not_cod';
        }
        if ($site === null || ! $site->isActive() || ! $site->can(SiteCapabilities::ORDERS)) {
            return 'site_off';
        }
        if (PluginRelease::behind($site, PluginRelease::ORDER_ACTIONS)) {
            return 'plugin_old';
        }

        return match ($kind) {
            'cancel' => $order->is_paid && ! $order->is_cod ? 'paid' : null,
            'prepay' => $order->is_paid || $order->paid_at !== null ? 'paid' : null,
            default => null,
        };
    }

    /** El motivo en palabras, para la bandeja y para el agente. */
    public static function blockedMessage(string $reason, ?Site $site = null): string
    {
        return match ($reason) {
            'site_off' => __('El sitio de este pedido no está conectado: hazlo en WooCommerce.'),
            'plugin_old' => __('Actualiza el plugin de :site a la :version para hacerlo desde el chat.', ['site' => $site !== null ? ($site->name ?: $site->host) : '', 'version' => PluginRelease::ORDER_ACTIONS]),
            'status' => __('Ese pedido ya no se puede cambiar: está despachado, completado o cancelado.'),
            'paid' => __('Ese pedido ya está pagado: cancélalo y devuelve el dinero desde WooCommerce.'),
            'not_cod' => __('El pago anticipado es solo para pedidos contraentrega.'),
            'open' => __('Ya le preguntamos al cliente por ese pedido: espera su respuesta.'),
            'window' => __('El cliente no ha escrito en las últimas 24 horas: no se le puede preguntar por WhatsApp ahora.'),
            'no_chat' => __('Esta persona no tiene un chat abierto por donde preguntarle.'),
            default => __('No se pudo preguntar al cliente.'),
        };
    }

    /**
     * El descuento del pago anticipado para ese total, redondeado como se cobra en esa moneda (pesos sin decimales). Cero
     * sin descuento.
     *
     * @param  array{discount_type: string, discount_value: string}  $prepay
     */
    public static function discount(array $prepay, string $total, string $currency): string
    {
        $decimals = self::decimals($currency);
        $value = Decimal::of($prepay['discount_value']);
        $amount = match ($prepay['discount_type']) {
            'percent' => Decimal::div(Decimal::mul($total, $value, 4), 100, 4),
            'fixed' => $value,
            default => '0',
        };
        $rounded = number_format((float) $amount, $decimals, '.', '');
        // Nunca el total completo: el descuento deja algo por pagar.
        if ((float) $rounded >= (float) $total) {
            return '0';
        }

        return Decimal::of($rounded);
    }

    /** @return int<0, 2> */
    public static function decimals(string $currency): int
    {
        return in_array(strtoupper($currency), ['COP', 'CLP', 'PYG'], true) ? 0 : 2;
    }

    public static function money(string $amount, string $currency): string
    {
        return ProductPhotos::money($amount, strtoupper($currency));
    }

    /**
     * La dirección que llega del equipo o del agente, limpia: `address_1` y `city` obligatorios. Null si falta algo.
     *
     * @param  array<string, mixed>  $value
     * @return array{address_1: string, address_2?: string, city: string, state?: string, postcode?: string}|null
     */
    public static function address(array $value): ?array
    {
        $clean = fn (mixed $v, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : '')), 0, $max);
        $out = array_filter([
            'address_1' => $clean($value['address_1'] ?? null, 200),
            'address_2' => $clean($value['address_2'] ?? null, 200),
            'city' => $clean($value['city'] ?? null, 100),
            'state' => $clean($value['state'] ?? null, 100),
            'postcode' => $clean($value['postcode'] ?? null, 20),
        ], fn (string $v) => $v !== '');
        if (! isset($out['address_1'], $out['city']) || mb_strlen($out['address_1']) < 4) {
            return null;
        }

        /** @var array{address_1: string, address_2?: string, city: string, state?: string, postcode?: string} $out */
        return $out;
    }

    /** @param array<string, mixed> $address */
    public static function addressLine(array $address): string
    {
        return implode(', ', array_values(array_filter([
            $address['address_1'] ?? null, $address['address_2'] ?? null, $address['city'] ?? null, $address['state'] ?? null,
        ], fn ($v) => is_string($v) && $v !== '')));
    }

    /** El ID del botón de la pregunta. */
    public static function buttonId(OrderAction $action, bool $yes): string
    {
        return 'oac:'.$action->publicId().':'.($yes ? 'y' : 'n');
    }

    /** @return array{id: string, yes: bool}|null */
    public static function parse(?string $button): ?array
    {
        if ($button === null || preg_match('/^oac:(oac_[0-9A-Za-z]+):([yn])$/', $button, $m) !== 1) {
            return null;
        }
        $id = PrefixedId::decode(OrderAction::ID_PREFIX, $m[1]);

        return $id !== null ? ['id' => $id, 'yes' => $m[2] === 'y'] : null;
    }

    /**
     * La pregunta al cliente con sus dos botones (servicio: la persona escribió en las últimas 24 horas). Sin botones en
     * el proveedor, el despachador numera las opciones y la respuesta escrita vuelve como el mismo ID.
     *
     * @return array{text: string, interactive: array<string, mixed>}
     */
    public static function question(OrderAction $action, string $number): array
    {
        $payload = (array) ($action->payload ?? []);
        [$body, $yes, $no] = match ($action->kind) {
            'cancel' => [
                __('¿Confirmas que cancelemos tu pedido #:number? Si cambias de opinión después, tendrías que hacerlo de nuevo.', ['number' => $number]),
                __('Sí, cancelar'), __('No, mantenerlo'),
            ],
            'address' => [
                __('¿Confirmas la nueva dirección de envío de tu pedido #:number? :address', ['number' => $number, 'address' => self::addressLine((array) ($payload['address'] ?? []))]),
                __('Sí, cambiarla'), __('No'),
            ],
            default => [
                (float) ($action->discount ?? 0) > 0
                    ? __('Tu pedido #:number llega contraentrega. Si lo pagas ahora te descontamos :discount y queda listo para despachar.', ['number' => $number, 'discount' => self::money((string) $action->discount, (string) $action->currency)])
                    : __('Tu pedido #:number llega contraentrega. Si prefieres, puedes pagarlo ahora en línea y queda listo para despachar.', ['number' => $number]),
                __('Pagar ahora'), __('Contraentrega'),
            ],
        };
        $interactive = WhatsAppInteractive::buttons((string) $body, [
            ['id' => self::buttonId($action, true), 'title' => (string) $yes],
            ['id' => self::buttonId($action, false), 'title' => (string) $no],
        ]);

        return ['text' => WhatsAppInteractive::asText($interactive), 'interactive' => $interactive];
    }
}
