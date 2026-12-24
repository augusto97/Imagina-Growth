<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Support\CartRestoreLink;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * El carrito que arma el agente (0.16.0, `create_checkout_link`): los precios en vivo de la tienda y el enlace que lo reconstruye allá.
 * Desde la 0.90.0 está aparte porque también lo arma `Runners\Own\CouponRunner`, cuando el descuento lo confirma el cliente o lo
 * autoriza el equipo.
 *
 * @phpstan-type Line array{product_id: string, variation_id: string|null, name: string, qty: int, unit_price: string, line_total: string}
 */
final class AgentCart
{
    private const LOOKUP_TIMEOUT = 8;

    public function __construct(private readonly SendSiteCommand $command) {}

    /**
     * Cada producto con su precio de ahora y el subtotal, o por qué no se puede armar (lo que recibe la IA).
     *
     * @param  non-empty-list<array{product_id: string, variation_id: string|null, qty: int}>  $wanted
     * @return array{ok: true, lines: list<Line>, subtotal: string}|array{ok: false, needs_option?: string, name?: string, options?: list<array<string, mixed>>, unavailable?: string, message: string}
     */
    public function price(Site $site, array $wanted): array
    {
        $data = $this->command->handle($site, 'product.lookup', ['ids' => array_values(array_unique(array_column($wanted, 'product_id'))), 'limit' => 20], timeout: self::LOOKUP_TIMEOUT);
        $live = [];
        foreach ((array) ($data['products'] ?? []) as $p) {
            $live[(string) ((array) $p)['id']] = (array) $p;
        }
        $lines = [];
        $subtotal = '0';
        foreach ($wanted as $w) {
            $p = $live[$w['product_id']] ?? null;
            $variation = null;
            foreach ((array) ($p['variations'] ?? []) as $v) {
                if ((string) (((array) $v)['id'] ?? '') === (string) $w['variation_id']) {
                    $variation = (array) $v;
                }
            }
            // Un producto con opciones no entra al carrito de la tienda sin la suya (el enlace llevaba al inicio,
            // 0.24.2): con una sola disponible va esa; con varias, que la persona elija.
            if ($p !== null && $variation === null && (array) ($p['variations'] ?? []) !== []) {
                $available = array_values(array_filter(array_map(fn ($v) => (array) $v, (array) $p['variations']), fn (array $v) => ($v['stock_status'] ?? 'instock') !== 'outofstock'));
                if (count($available) !== 1) {
                    return ['ok' => false, 'needs_option' => $w['product_id'], 'name' => (string) ($p['name'] ?? ''),
                        'options' => array_map(fn (array $v) => ['variation_id' => (string) ($v['id'] ?? ''), 'attributes' => $v['attributes'] ?? [], 'price' => $v['price'] ?? null], array_slice($available, 0, 10)),
                        'message' => $available === []
                            ? 'Ese producto no tiene opciones disponibles para comprar ahora.'
                            : 'Ese producto tiene opciones. Pregúntale a la persona cuál quiere (sin elegir por ella) y vuelve a armar el enlace con el variation_id de esa opción.'];
                }
                $variation = $available[0];
                $w['variation_id'] = (string) ($variation['id'] ?? '');
            }
            $source = $variation ?? $p;
            if ($p === null || ($source['stock_status'] ?? 'instock') === 'outofstock' || ! is_numeric($source['price'] ?? null)) {
                return ['ok' => false, 'unavailable' => $w['product_id'], 'message' => 'Ese producto no está disponible para comprar ahora.'];
            }
            $line = Decimal::mul((string) $source['price'], (string) $w['qty']);
            $subtotal = Decimal::add($subtotal, $line);
            $lines[] = ['product_id' => $w['product_id'], 'variation_id' => $w['variation_id'], 'name' => (string) ($p['name'] ?? ''), 'qty' => $w['qty'], 'unit_price' => (string) $source['price'], 'line_total' => $line];
        }

        return ['ok' => true, 'lines' => $lines, 'subtotal' => $subtotal];
    }

    /**
     * El enlace con ese cupón que la persona ya tenía por lo mismo y al mismo precio, sin haber comprado: «¿me lo mandas otra vez?» no se
     * vuelve a confirmar ni a autorizar.
     *
     * @param  list<Line>  $lines
     * @return array{0: Cart, 1: string}|null
     */
    public function had(Site $site, ?Contact $contact, array $lines, string $coupon): ?array
    {
        if ($contact === null) {
            return null;
        }
        $same = fn (array $l): string => $l['product_id'].'|'.($l['variation_id'] ?? '').'|'.$l['qty'].'|'.($l['price'] ?? $l['unit_price'] ?? '');
        $wanted = array_map($same, $lines);
        $cart = Cart::query()->where('site_id', $site->id)->where('contact_id', $contact->id)->where('status', 'agent')->where('created_at', '>', now()->subDay())
            ->orderByDesc('created_at')->limit(5)->get()->first(fn (Cart $c): bool => ($c->coupons ?? []) === [$coupon] && array_map($same, (array) $c->items) === $wanted);
        $url = $cart !== null ? CartRestoreLink::forItems($site, $cart->items ?? [], $coupon, cartRef: $cart->publicId()) : null;

        return $cart !== null && $url !== null ? [$cart, $url] : null;
    }

    /**
     * Guarda el carrito y devuelve su enlace.
     *
     * @param  list<Line>  $lines
     * @return array{0: Cart, 1: string}
     */
    public function create(Workspace $workspace, Site $site, ?Contact $contact, array $lines, string $subtotal, ?string $coupon): array
    {
        $cart = Cart::query()->create([
            'workspace_id' => $workspace->id, 'site_id' => $site->id, 'token' => 'agent_'.Str::lower((string) Str::ulid()),
            'contact_id' => $contact?->id, 'items' => array_map(fn ($l) => ['product_id' => $l['product_id'], 'variation_id' => $l['variation_id'], 'qty' => $l['qty'], 'name' => $l['name'], 'price' => $l['unit_price']], $lines),
            'items_count' => array_sum(array_column($lines, 'qty')), 'subtotal' => $subtotal, 'subtotal_ws' => $subtotal,
            'currency' => $site->currency ?: $workspace->currency, 'coupons' => $coupon !== null ? [$coupon] : [],
            'status' => 'agent', 'last_activity_at' => now(),
        ]);

        return [$cart, CartRestoreLink::forItems($site, $cart->items ?? [], $coupon, cartRef: $cart->publicId()) ?? throw new RuntimeException('No se pudo crear el enlace del carrito.')];
    }
}
