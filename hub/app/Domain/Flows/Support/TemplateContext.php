<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Bookings\Actions\AppointmentNotifier;
use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageFigures;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\StoreSubscription;
use App\Domain\Commerce\Shipping\ShipmentStatus;
use App\Domain\Commerce\Support\CartRestoreLink;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Quotes\Models\Quote;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Quotes\Support\QuotePage;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Support\QuoteVars;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Liquid\TemplateFilters;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Variables de plantilla (RenderContext::VARIABLES) que salen del run: el
 * `carrito` del disparador (con el enlace para restaurarlo y el cupón si ya se
 * generó), el `pedido`, el `producto` visto y el `cupon`. Para servicios: la
 * `cita` del disparador con su hora actual (servicio, fecha, hora, lugar y el
 * enlace para reprogramar), el `paquete` de sesiones (0.83.0), el `lead` (servicio, valor y etapa), la `cotizacion`
 * (servicio, valor y, si tiene, su enlace), el `cobro` con su enlace mientras se pueda pagar, la `suscripcion` de la tienda (0.93.0), el `caso` con su novedad y su enlace (0.91.0) y el `evento` de un formulario de inscripción (los campos
 * `event_name`, `event_date`, `event_url` y `recording_url`). `contacto`,
 * `tienda` y `enlaces` los pone el renderizador o el despachador. En la reposición (disparador por fecha de
 * `REORDER_ATTRIBUTES`) el `carrito` es el último pedido pagado de la persona, con el enlace que lo vuelve a armar
 * en la tienda, y el `producto` el artículo principal de ese pedido (0.45.0). En el cobro de una suscripción que
 * falló (`subscription.renewal_failed`, flujo 36) el `pedido` es el de la renovación, con su `url_pago` (0.48.0).
 */
final class TemplateContext
{
    /** Fechas de un disparador que piden repetir el último pedido («Repite tu pedido en un clic»). */
    public const REORDER_ATTRIBUTES = ['expected_next_order_at'];

    /** Estados de un pedido que no se repiten. */
    private const NOT_REORDERABLE = ['cancelled', 'failed', 'refunded', 'trash'];

    /** @return array<string, mixed> */
    public static function build(RunState $state): array
    {
        $context = (array) ($state->run->context ?? []);
        $props = (array) ($context['props'] ?? []);
        $vars = [];
        $coupon = is_array($context['cupon'] ?? null) ? $context['cupon'] : null;
        if ($coupon !== null) {
            $vars['cupon'] = $coupon;
        }

        if (isset($props['cart_id']) || isset($props['cart_token'])) {
            $vars['carrito'] = self::cart($props, $coupon['codigo'] ?? null, $state->run->siteId());
        } elseif ($state->contact !== null && in_array($props['attribute'] ?? null, self::REORDER_ATTRIBUTES, true)) {
            $vars += self::reorder($state->workspace->id, $state->contact->id, $coupon['codigo'] ?? null);
        }
        $order = is_array($props['order'] ?? null) ? $props['order'] : null;
        if ($order !== null || isset($props['order_id']) || isset($props['renewal_order_id'])) {
            $vars['pedido'] = array_filter([
                'numero' => (string) ($order['number'] ?? $order['order_id'] ?? (isset($props['shipment_id']) ? ($props['number'] ?? null) : null) ?? $props['order_id'] ?? $props['renewal_order_id'] ?? ''),
                'total' => (string) ($order['totals']['total'] ?? $props['total'] ?? ''),
                'moneda' => (string) ($order['currency'] ?? $props['currency'] ?? ''),
                'estado' => (string) ($order['status'] ?? ''),
                'metodo_pago' => (string) ($order['payment_method']['title'] ?? $order['payment_method']['id'] ?? $props['payment_method'] ?? ''),
                'url_pago' => (string) ($props['pay_url'] ?? $order['pay_url'] ?? ''),
                // Los datos de la cuenta, tal como la tienda los muestra al comprar (0.75.0).
                'datos_pago' => (string) ($props['pay_instructions'] ?? ''),
            ], fn ($v) => $v !== '');
        }
        if (is_string($props['shipment_id'] ?? null) && is_string($props['status'] ?? null)) {
            $vars['envio'] = self::shipment($props);
        }
        if (isset($props['product_id'])) {
            $vars['producto'] = self::product($state->workspace, (string) $props['product_id'], $props, $state->run->siteId());
        }
        if (is_string($props['appointment_id'] ?? null)) {
            $cita = self::appointment($state, $props['appointment_id']);
            if ($cita !== null) {
                $vars['cita'] = $cita;
            }
        }
        if (str_starts_with((string) ($context['trigger'] ?? ''), 'package.') && is_string($props['purchase_id'] ?? null)) {
            $vars['paquete'] = self::package($state, $props['purchase_id']);
        }
        if (is_string($props['lead_id'] ?? null)) {
            $lead = self::lead($props['lead_id']);
            if ($lead !== null) {
                $vars['lead'] = $lead;
            }
        }
        if (isset($props['quote_id']) || str_starts_with((string) ($context['trigger'] ?? ''), 'quote.')) {
            // Una mandada por el chat (0.92.0), con lo que dice hoy. `quote_id` viene también en la que lleva días sin respuesta (0.93.0).
            $sent = is_string($props['quote_id'] ?? null) ? SalesQuote::findByPublicId($props['quote_id']) : null;
            $vars['cotizacion'] = $sent !== null ? QuoteVars::of($state->workspace, $sent) + ['rango' => TemplateFilters::money((float) $sent->total, $sent->currency, str_replace('-', '_', $state->workspace->locale ?: 'es_CO'))]
                : array_filter([
                    'servicio' => (string) ($props['service'] ?? $props['calculator_name'] ?? ($vars['lead']['servicio'] ?? '')),
                    'valor' => (string) ($props['value'] ?? $props['estimate_max'] ?? ($vars['lead']['valor'] ?? '')),
                    'moneda' => (string) ($props['currency'] ?? ''),
                ], fn ($v) => $v !== '') + self::quote($state, $props['quote_id'] ?? null);
        }
        if (is_string($props['payment_link_id'] ?? null) && ($link = PaymentLink::findByPublicId($props['payment_link_id'])) !== null) {
            // Un cobro por enlace (0.80.0): qué se cobró, tal como lo escribió el equipo, y el valor.
            $vars['cobro'] = ['concepto' => $link->concept, 'valor' => (string) ($props['amount'] ?? $link->amount), 'moneda' => $link->currency];
            if (PaymentLink::live(PaymentLink::query()->whereKey($link->id))->whereNotNull('url')->exists()) {
                $vars['cobro']['enlace'] = (string) $link->url;
            }
        }
        if (is_string($props['subscription_id'] ?? null)) {
            $vars['suscripcion'] = self::subscription($state, $props);
        }
        if (is_string($props['case_id'] ?? null) && ($case = SupportCase::findByPublicId($props['case_id'])) !== null) {
            // Un caso (0.91.0), con su fecha de hoy: si se le dio más tiempo, la nueva.
            $vars['caso'] = CaseTexts::vars($state->workspace, $case, (string) ($props['change'] ?? explode('.', (string) ($context['trigger'] ?? ''))[1] ?? ''));
        }
        if (is_array($props['fields'] ?? null) && isset($props['fields']['event_date'])) {
            $vars['evento'] = self::event($state, $props);
        }
        if ($state->isTest() && ($samples = (array) ($context['_test']['data'] ?? [])) !== []) {
            $store = (string) (TemplateVariables::store($state->workspace)['url'] ?? '');
            $vars += array_intersect_key(SampleData::forWorkspace($state->workspace, $store), array_flip($samples));
        }

        return $vars;
    }

    /** @return array<string, string> el rango y el enlace de una cotización del cotizador (0.78.0) */
    private static function quote(RunState $state, mixed $id): array
    {
        $quote = is_string($id) ? Quote::findByPublicId($id) : null;
        $calculator = $quote !== null ? QuoteCalculator::query()->find($quote->calculator_id) : null;

        return $quote !== null && $calculator !== null ? array_intersect_key(QuotePage::vars($state->workspace, $calculator, $quote), ['rango' => 1, 'enlace' => 1]) : [];
    }

    /**
     * Una suscripción de la tienda (0.93.0): cuándo se cobra otra vez y cuánto, como está hoy.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, string>
     */
    private static function subscription(RunState $state, array $props): array
    {
        $site = $state->run->siteId();
        $row = StoreSubscription::query()->where('external_id', $props['subscription_id'])->when($site !== null, fn ($q) => $q->where('site_id', $site))->first();
        $next = $row !== null ? $row->next_payment_at : (is_string($props['next_payment_at'] ?? null) ? CarbonImmutable::parse($props['next_payment_at']) : null);

        return array_filter([
            'fecha' => $next !== null && $next->isFuture() ? PackageTexts::date($state->workspace, $next) : '',
            'valor' => (string) ($row->total ?? $props['total'] ?? ''),
            'moneda' => (string) ($row->currency ?? $props['currency'] ?? ''),
        ], fn ($v) => $v !== '');
    }

    /**
     * El envío de `shipment.status_changed` (flujo 37, 0.49.0): el estado en palabras, la transportadora, la guía, la
     * página del envío (`url`) y la de la transportadora (`url_transportadora`) y la novedad, si la hay.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, string>
     */
    private static function shipment(array $props): array
    {
        $text = fn (string $key): string => is_scalar($props[$key] ?? null) ? (string) $props[$key] : '';
        $https = fn (string $key): string => preg_match('#^https?://#i', $text($key)) === 1 ? $text($key) : '';

        return array_filter([
            'estado' => ShipmentStatus::words($text('status')),
            'transportadora' => $text('carrier'),
            'guia' => $text('tracking_number'),
            'url' => $https('tracking_page'),
            'url_transportadora' => $https('tracking_url'),
            'novedad' => $text('status') === 'exception' ? $text('detail') : '',
        ], fn ($v) => $v !== '');
    }

    /** @return array<string, string>|null la cita con su hora de ahora (si se reprogramó, la nueva) */
    private static function appointment(RunState $state, string $publicId): ?array
    {
        $appointment = Appointment::findByPublicId($publicId);
        $service = $appointment !== null ? BookingService::query()->find($appointment->service_id) : null;

        return $appointment !== null && $service !== null ? AppointmentNotifier::vars($state->workspace, $appointment, $service) : null;
    }

    /** @return array<string, string> el paquete de sesiones del disparador (0.83.0) con lo que le queda hoy, no lo que decía el evento */
    private static function package(RunState $state, string $publicId): array
    {
        $purchase = PackagePurchase::findByPublicId($publicId);
        $f = $purchase !== null ? PackageFigures::of($purchase) : null;

        return $purchase === null || $f === null ? [] : array_filter([
            'nombre' => $purchase->name, 'sesiones' => (string) $f['total'], 'quedan' => (string) $f['available'],
            'vence' => $purchase->expires_at !== null ? PackageTexts::date($state->workspace, $purchase->expires_at) : '',
        ], fn ($v) => $v !== '');
    }

    /** @return array<string, string>|null */
    private static function lead(string $publicId): ?array
    {
        $lead = Lead::findByPublicId($publicId);
        if ($lead === null) {
            return null;
        }

        return array_filter([
            'servicio' => (string) ($lead->service ?? ''),
            'valor' => (string) ($lead->value_ws ?? ''),
            'etapa' => (string) (Pipelines::for($lead)->stage($lead->stage)['label'] ?? ''),
        ], fn ($v) => $v !== '');
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, string>
     */
    private static function event(RunState $state, array $props): array
    {
        $fields = (array) $props['fields'];
        $tz = (string) ($state->workspace->timezone ?: 'America/Bogota');
        $date = '';
        $time = '';
        try {
            $at = PublicBooking::es(CarbonImmutable::parse((string) $fields['event_date'], $tz)->setTimezone($tz));
            $date = $at->isoFormat('dddd D [de] MMMM');
            $time = $at->format('g:i a');
        } catch (Throwable) {
            // Sin fecha válida, la plantilla usa su respaldo.
        }

        return array_filter([
            'nombre' => mb_substr((string) ($fields['event_name'] ?? $props['form_name'] ?? ''), 0, 160),
            'fecha' => $date,
            'hora' => $time,
            'enlace' => self::url($fields['event_url'] ?? null),
            'grabacion' => self::url($fields['recording_url'] ?? null),
        ], fn ($v) => $v !== '');
    }

    private static function url(mixed $value): string
    {
        return is_string($value) && preg_match('#^https://[^\s<>"]+$#i', trim($value)) === 1 ? trim($value) : '';
    }

    /**
     * El carrito del evento. `cart.abandoned` trae todo; los del navegador (`checkout.started`, `cart.updated`…) solo su referencia, y
     * el enlace y los productos salen del carrito guardado de esa tienda (0.84.0): sin ellos, el WhatsApp del checkout abandonado
     * salía sin enlace y Meta no lo aceptaba.
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private static function cart(array $props, ?string $couponCode, ?string $siteId): array
    {
        $url = (string) ($props['restore_url'] ?? '');
        $cart = is_string($props['cart_id'] ?? null) ? Cart::findByPublicId($props['cart_id']) : null;
        if ($cart === null && $url === '' && is_string($props['cart_token'] ?? null)) {
            $cart = Cart::query()->where('token', $props['cart_token'])->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))->orderByDesc('last_activity_at')->first();
        }
        $items = self::cartItems((array) ($props['items'] ?? [])) ?: self::cartItems((array) ($cart->items ?? []));
        if ($cart !== null && ($couponCode !== null || $url === '')) {
            $url = CartRestoreLink::for($cart, $couponCode) ?? $url;
        }
        $count = $props['items_count'] ?? $cart->items_count ?? count($items);

        return array_filter([
            'items' => $items,
            'subtotal' => (string) ($props['subtotal'] ?? $cart->subtotal ?? ''),
            'moneda' => (string) ($props['currency'] ?? $cart->currency ?? ''),
            'cantidad' => $count,
            // El nombre con el que lo ofrece «Variable» (`VariableCatalog`): quedaba vacío (0.84.0).
            'cantidad_items' => $count,
            'url_restaurar' => $url,
        ], fn ($v) => $v !== '' && $v !== []);
    }

    /**
     * @param  array<mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private static function cartItems(array $rows): array
    {
        $items = [];
        foreach ($rows as $item) {
            if (is_array($item)) {
                $items[] = array_filter([
                    'nombre' => (string) ($item['name'] ?? ''),
                    'cantidad' => $item['qty'] ?? 1,
                    'precio' => (string) ($item['price'] ?? ''),
                    'imagen' => (string) ($item['image_url'] ?? ''),
                    'url' => (string) ($item['permalink'] ?? ''),
                ], fn ($v) => $v !== '');
            }
        }

        return $items;
    }

    /**
     * El último pedido pagado de la persona como `carrito` (con `url_restaurar`, que lo vuelve a armar en la tienda) y
     * su artículo principal como `producto`. Sin pedido, sin artículos o sin sitio no da nada y la plantilla usa su
     * respaldo (la tienda).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function reorder(string $workspaceId, string $contactId, ?string $couponCode = null): array
    {
        $order = DB::table('orders')->where('workspace_id', $workspaceId)->where('contact_id', $contactId)
            ->where('is_paid', true)->whereNotIn('status', self::NOT_REORDERABLE)
            ->orderByDesc('paid_at')->orderByDesc('created_at')
            ->first(['id', 'site_id', 'currency', 'subtotal', 'items_count']);
        if ($order === null) {
            return [];
        }
        $lines = DB::table('order_items')->where('workspace_id', $workspaceId)->where('order_id', $order->id)
            ->orderByDesc('line_total')->limit(50)
            ->get(['external_product_id', 'external_variation_id', 'name', 'qty', 'unit_price']);
        $site = Site::query()->where('workspace_id', $workspaceId)->where('id', (string) $order->site_id)->first();
        if ($lines->isEmpty() || $site === null) {
            return [];
        }
        $url = CartRestoreLink::forItems($site, $lines->map(fn ($l) => [
            'product_id' => (string) $l->external_product_id,
            'variation_id' => $l->external_variation_id,
            'qty' => max(1, (float) $l->qty),
        ])->all(), $couponCode);
        if ($url === null) {
            return [];
        }
        $catalog = DB::table('products')->where('workspace_id', $workspaceId)->where('site_id', $site->id)
            ->whereIn('external_id', $lines->pluck('external_product_id')->map(fn ($id) => (string) $id)->all())
            ->get(['external_id', 'permalink', 'image_url'])->keyBy('external_id');
        $items = $lines->map(fn ($l) => array_filter([
            'nombre' => (string) $l->name,
            'cantidad' => (float) $l->qty == (int) $l->qty ? (int) $l->qty : (float) $l->qty,
            'precio' => (string) $l->unit_price,
            'imagen' => (string) ($catalog[(string) $l->external_product_id]->image_url ?? ''),
            'url' => (string) ($catalog[(string) $l->external_product_id]->permalink ?? ''),
        ], fn ($v) => $v !== ''))->all();
        $main = $items[0];

        return [
            'carrito' => array_filter([
                'items' => $items,
                'subtotal' => (string) $order->subtotal,
                'moneda' => (string) $order->currency,
                'cantidad' => (int) $order->items_count ?: count($items),
                'cantidad_items' => (int) $order->items_count ?: count($items),
                'url_restaurar' => $url,
            ], fn ($v) => $v !== '' && $v !== []),
            'producto' => array_filter([
                'nombre' => (string) ($main['nombre'] ?? ''),
                'precio' => (string) ($main['precio'] ?? ''),
                'url' => $url,
                'imagen' => (string) ($main['imagen'] ?? ''),
            ], fn ($v) => $v !== ''),
        ];
    }

    /**
     * El producto del evento, de la tienda del evento: con dos conectadas, el mismo número es otro producto (0.84.0).
     *
     * @param  array<string, mixed>  $props
     * @return array<string, mixed>
     */
    private static function product(Workspace $workspace, string $externalId, array $props, ?string $siteId): array
    {
        $row = DB::table('products')->where('workspace_id', $workspace->id)->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))->where('external_id', $externalId)
            ->first(['name', 'price', 'currency', 'permalink', 'image_url', 'plus_tax']);
        $price = (string) ($row->price ?? $props['price'] ?? '');

        return array_filter([
            'nombre' => (string) ($row->name ?? $props['name'] ?? ''),
            // Ya escrito si lleva «+ IVA» (0.98.0): el filtro `moneda` lo deja igual.
            'precio' => $row !== null && $row->plus_tax ? TemplateFilters::plusTax($price, (string) ($row->currency ?: $workspace->currency ?: 'COP'), $workspace->locale ?: 'es_CO') : $price,
            'url' => (string) ($row->permalink ?? ''),
            'imagen' => (string) ($row->image_url ?? ''),
        ], fn ($v) => $v !== '');
    }
}
