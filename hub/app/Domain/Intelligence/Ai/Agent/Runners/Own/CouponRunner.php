<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Runners\Own;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\AgentCart;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Sites\Models\Site;
use RuntimeException;

/**
 * Dar un cupón (0.90.0): el carrito que la IA armó con el descuento del negocio, cuando lo confirma el cliente o lo autoriza el equipo.
 * Se guarda qué productos lleva, no el enlace: al hacerlo se vuelve a mirar la tienda, así nadie recibe un carrito con algo agotado, y
 * si un precio cambió va con el de ahora. Nada de aquí se cambia a mano: para otra compra, se pide otra vez.
 *
 * @phpstan-import-type Line from AgentCart
 */
final class CouponRunner extends OwnRunner
{
    public function __construct(private readonly AgentCart $cart) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::COUPON);
    }

    /**
     * @param  list<Line>  $lines
     * @return array<string, mixed>
     */
    public static function data(Site $site, array $lines, string $subtotal, string $coupon, string $discount, string $currency): array
    {
        return ['site' => $site->id, 'items' => array_map(fn (array $l): array => ['product_id' => $l['product_id'], 'variation_id' => $l['variation_id'], 'qty' => $l['qty'], 'name' => $l['name']], $lines),
            'coupon' => $coupon, 'discount' => $discount, 'subtotal' => $subtotal, 'currency' => $currency];
    }

    public function system(AgentAction $action): string
    {
        return (string) __('tu tienda');
    }

    public function summary(ActionCall $call): string
    {
        return (string) __('Te mando el enlace para comprar :items con este descuento: :discount. ¿Confirmas?', ['items' => self::items($call), 'discount' => self::str($call, 'discount')]);
    }

    public function fields(ActionCall $call): array
    {
        return [
            self::field('items', (string) __('Productos'), self::items($call)),
            self::field('discount', (string) __('Descuento'), self::str($call, 'discount')),
            self::field('coupon', (string) __('Cupón'), self::str($call, 'coupon')),
            self::field('subtotal', (string) __('Total sin el descuento'), OrderActions::money(self::str($call, 'subtotal'), self::str($call, 'currency'))),
        ];
    }

    public function cannot(ActionCall $call): ?string
    {
        $rules = self::rules($call);
        $coupon = self::str($call, 'coupon');
        $now = trim((string) ($rules['coupon_code'] ?? ''));
        if ($now !== $coupon) {
            return (string) __('El cupón que da la IA ya no es :was, ahora es :now. Dile que no y, si el cliente lo sigue queriendo, la IA lo pide con el de ahora.', ['was' => $coupon, 'now' => $now]);
        }
        // Los que creó la plataforma se saben; de los que creó el negocio en su tienda, lo dice la tienda al comprar.
        $issued = CouponIssued::query()->where('workspace_id', self::workspace()->id)->where('code', $coupon)->latest('created_at')->first();
        if ($issued?->redeemed_at !== null) {
            return (string) __('El cupón :code ya se usó. Cámbialo en Agente → Cómo atiende → Habilidades.', ['code' => $coupon]);
        }
        if ($issued?->expires_at?->isPast() === true) {
            return (string) __('El cupón :code ya venció. Cámbialo en Agente → Cómo atiende → Habilidades.', ['code' => $coupon]);
        }

        return $this->site($call) === null ? (string) __('Tu tienda no está conectada: revísala en Conexiones antes de mandar el enlace.') : null;
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $ms = fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        $site = $this->site($call);
        $wanted = array_values(array_map(fn (mixed $i): array => ['product_id' => (string) (((array) $i)['product_id'] ?? ''), 'variation_id' => (((array) $i)['variation_id'] ?? null) !== null ? (string) ((array) $i)['variation_id'] : null,
            'qty' => max(1, (int) (((array) $i)['qty'] ?? 1))], (array) ($call->values['items'] ?? [])));
        if (($why = $this->cannot($call)) !== null || $site === null || $wanted === []) {
            return ActionOutcome::failed('refused', $ms(), why: $why);
        }
        try {
            $priced = $this->cart->price($site, $wanted);
        } catch (RuntimeException $e) {
            report($e);

            return ActionOutcome::failed('busy', $ms(), why: (string) __('Tu tienda no contestó. Inténtalo otra vez en un momento.'));
        }
        if (! $priced['ok']) {
            $id = $priced['unavailable'] ?? $priced['needs_option'] ?? '';
            $name = (string) (collect((array) ($call->values['items'] ?? []))->firstWhere('product_id', $id)['name'] ?? $id);

            return ActionOutcome::failed('refused', $ms(), why: isset($priced['needs_option'])
                ? (string) __('«:name» ahora tiene opciones para elegir: la IA tiene que preguntarle al cliente cuál quiere.', ['name' => $name])
                : (string) __('«:name» ya no está disponible en tu tienda.', ['name' => $name]));
        }
        $rules = self::rules($call);
        $currency = $site->currency ?: self::str($call, 'currency');
        $total = OrderActions::money($priced['subtotal'], $currency);
        if ((float) $priced['subtotal'] < (float) ($rules['min_subtotal'] ?? 0)) {
            return ActionOutcome::failed('refused', $ms(), why: (string) __('Con los precios de ahora la compra suma :total y el descuento es desde :min.', ['total' => $total, 'min' => OrderActions::money((string) $rules['min_subtotal'], $currency)]));
        }
        [$cart, $url] = $this->cart->create(self::workspace(), $site, $call->contact, $priced['lines'], $priced['subtotal'], self::str($call, 'coupon'));

        return new ActionOutcome(true, null, $ms(), [(string) __('Descuento') => self::str($call, 'discount'), (string) __('Total sin el descuento') => $total],
            left: ['say' => (string) __('Aquí tienes tu compra con el descuento (:discount): :items. Suma :total y el descuento se aplica al abrir el enlace.', ['discount' => self::str($call, 'discount'), 'items' => self::items($call), 'total' => $total]),
                'link' => $url, 'cart' => $cart->id]);
    }

    /** «2 × Pintura Azul Galón, 1 × Rodillo». */
    private static function items(ActionCall $call): string
    {
        return implode(', ', array_map(fn (mixed $i): string => max(1, (int) (((array) $i)['qty'] ?? 1)).' × '.(string) (((array) $i)['name'] ?? ''), (array) ($call->values['items'] ?? [])));
    }

    /** @return array<string, mixed> el descuento de hoy, el del agente que atiende ese chat */
    private static function rules(ActionCall $call): array
    {
        return (array) (OwnThings::settingsOf(self::workspace()->id, $call->conversation)->discount_rules ?? []);
    }

    private function site(ActionCall $call): ?Site
    {
        $site = Site::query()->where('workspace_id', self::workspace()->id)->whereKey(self::str($call, 'site'))->first();

        return $site?->isActive() === true ? $site : null;
    }
}
