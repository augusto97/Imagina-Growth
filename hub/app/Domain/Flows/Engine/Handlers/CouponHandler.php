<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Campaigns\Support\CampaignCoupon;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Coupons\BuyingHabits;
use App\Domain\Commerce\Coupons\NeedRule;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Onsite\Support\WidgetSchema;
use Illuminate\Support\Str;

/**
 * Genera un cupón único en el sitio (CouponIssuer) y lo deja en
 * `context.cupon` para las plantillas: {codigo, descuento, vence}. En una prueba
 * usa un código de ejemplo; el grupo de control no recibe cupón. Si el recorrido empezó con un formulario del sitio que
 * ya le dio un cupón a la persona, usa ese mismo (0.78.0): nunca dos por la misma promoción.
 *
 * Si la tienda no lo crea, el paso espera y lo intenta otra vez (0.78.0, `RETRY_MINUTES`); después sigue por «failed» (o por
 * la salida normal) como antes, y los resultados del paso lo dicen.
 *
 * **Solo para quien lo necesita** (0.94.0, `only_if_needed`, apagado hasta que alguien lo prende): a quien compra sin descuento según la
 * regla del paso (`NeedRule`) no se le crea cupón. Sigue por «Si compra sin descuento» (o por la salida normal) y el mensaje que sigue le llega
 * sin lo que habla del cupón (`SendHandler`). Lo que un formulario del sitio ya le prometió se cumple siempre.
 */
final class CouponHandler implements NodeHandler
{
    /** El motivo de quien no llevó cupón porque compra sin descuento. */
    public const FULL_PRICE = 'buys_full_price';

    /** Minutos de espera antes de cada nuevo intento. */
    public const RETRY_MINUTES = [5, 15, 60];

    /** La tienda crea el cupón del formulario mientras el flujo ya arrancó: se le esperan unos minutos antes de crear otro. */
    private const WIDGET_WAIT_MINUTES = 3;

    /** Mientras la tienda no responde, cada cuánto se mira si ya creó el del formulario (`FinishCoupon` lo intenta tres días). */
    private const PENDING_MINUTES = 10;

    public function handle(RunState $state, array $node): Outcome
    {
        if ($state->isHoldout()) {
            return Outcome::next(record: 'skipped_holdout');
        }
        $c = $node['config'];
        $kind = (string) ($c['kind'] ?? 'percent');
        $amount = number_format((float) ($c['amount'] ?? 0), 2, '.', '');
        $days = max(1, min(90, (int) ($c['expires_in_days'] ?? 7)));
        // Como lo dicen las campañas: «10%», «envío gratis» o «$20.000» (0.75.0, antes «20000.00»).
        $discount = CampaignCoupon::discount($kind, $amount, (string) ($state->workspace->currency ?: 'COP'));
        $expires = $state->now->addDays($days)->setTimezone($state->workspace->timezone ?: 'America/Bogota')->toDateString();

        if ($state->isTest()) {
            $state->remember('cupon', ['codigo' => 'PRUEBA-'.strtoupper(Str::random(6)), 'descuento' => $discount, 'vence' => $expires]);

            return Outcome::next(details: ['test' => true]);
        }
        // Un segundo paso «Cupón» del mismo recorrido sí es otro cupón: lo puso el negocio a propósito.
        $widget = isset(($state->run->context ?? [])['cupon']) ? null : WidgetCoupons::widgetOf((array) (($state->run->context ?? [])['props'] ?? []));
        $capture = null;
        if ($widget !== null && $state->contact !== null) {
            $capture = WidgetCoupons::capture($widget, $state->contact);
            $given = WidgetCoupons::usable($capture);
            if (WidgetCoupons::notForBuyer($widget, $state->contact, $given)) {
                // El regalo era solo para la primera compra: ni cupón ni los mensajes que lo anuncian.
                return $state->graph->next($node['id'], 'failed') !== null
                    ? Outcome::next('failed', 'skipped', ['reason' => 'already_customer'])
                    : Outcome::exit('filter');
            }
            if ($given !== null) {
                return $this->reuse($state, $given);
            }
            if (WidgetCoupons::pending($capture) !== null) {
                // La tienda no alcanzó a crearlo y se está terminando en la cola (0.84.0): es el mismo cupón, no otro.
                return Outcome::deferred($state->now->addMinutes(self::PENDING_MINUTES), 'widget_coupon');
            }
            if ($this->mayStillArrive($state, $widget, $capture)) {
                return Outcome::deferred($state->now->addMinute(), 'widget_coupon');
            }
        }
        if (($c['only_if_needed'] ?? false) === true && $state->contact !== null && ($widget === null || ! $this->promises($widget)) && $this->buysAtFullPrice($state, $c)) {
            $state->remember('cupon', null);
            $state->remember('sin_cupon', $kind);

            return Outcome::next('not_needed', 'skipped', ['reason' => self::FULL_PRICE], fallback: true);
        }
        try {
            $coupon = app(CouponIssuer::class)->issue(new CouponSpec(
                kind: $kind,
                amount: $amount,
                sourceType: 'flow',
                sourceId: $state->flow->id,
                contactId: $state->run->contact_id,
                expiresInDays: $days,
                prefix: (string) ($c['prefix'] ?? 'IGR'),
                minimumAmount: isset($c['minimum_amount']) && $c['minimum_amount'] !== '' ? number_format((float) $c['minimum_amount'], 2, '.', '') : null,
                description: __('Automatización «:name»', ['name' => mb_substr($state->flow->name, 0, 120)]),
            ));
        } catch (CouponIssueException $e) {
            $tries = (int) ($state->stepDetails()['tries'] ?? 0);
            if (isset(self::RETRY_MINUTES[$tries])) {
                return Outcome::deferred($state->now->addMinutes(self::RETRY_MINUTES[$tries]), 'coupon_failed', ['tries' => $tries + 1]);
            }

            return Outcome::next('failed', 'failed', ['reason' => 'coupon_failed', 'error' => mb_substr($e->getMessage(), 0, 300)], fallback: true);
        }
        $state->remember('cupon', ['codigo' => $coupon->code, 'descuento' => $discount, 'vence' => $expires]);
        if ($capture !== null && $capture->coupon_id === null && $capture->prize === null) {
            // Si la persona vuelve al formulario verá este mismo código, no uno nuevo.
            WidgetCapture::query()->whereKey($capture->id)->whereNull('coupon_id')->update(['coupon_id' => $coupon->id]);
        }

        return Outcome::next(details: ['coupon_id' => $coupon->publicId(), 'code' => $coupon->code]);
    }

    private function reuse(RunState $state, CouponIssued $coupon): Outcome
    {
        $state->remember('cupon', [
            'codigo' => $coupon->code,
            'descuento' => CampaignCoupon::discount($coupon->kind, $coupon->amount, (string) ($state->workspace->currency ?: 'COP')),
            'vence' => $coupon->expires_at?->copy()->setTimezone($state->workspace->timezone ?: 'America/Bogota')->toDateString(),
        ]);

        return Outcome::next(details: ['coupon_id' => $coupon->publicId(), 'code' => $coupon->code, 'reused' => true]);
    }

    /** El formulario da cupón, todavía no quedó uno que sirva en la captura y la persona lo envió hace un momento. */
    private function mayStillArrive(RunState $state, OnsiteWidget $widget, ?WidgetCapture $capture): bool
    {
        return ($capture?->coupon_id !== null || $capture?->prize === null)
            && $this->promises($widget)
            && $state->run->started_at->greaterThan($state->now->subMinutes(self::WIDGET_WAIT_MINUTES));
    }

    /** ¿El formulario del sitio por el que empezó el recorrido le ofreció un cupón? */
    private function promises(OnsiteWidget $widget): bool
    {
        return WidgetSchema::givesCoupon($widget) || $widget->kind === 'referral_welcome';
    }

    /** @param  array<string, mixed>  $config */
    private function buysAtFullPrice(RunState $state, array $config): bool
    {
        $rule = NeedRule::from(is_array($config['need'] ?? null) ? $config['need'] : null, $state->workspace->id);

        return $rule->buysAtFullPrice(BuyingHabits::one($state->workspace->id, (string) $state->run->contact_id, $state->now));
    }
}
