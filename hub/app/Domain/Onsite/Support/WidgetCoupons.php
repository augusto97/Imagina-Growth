<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Support;

use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Privacy\Actions\ExportContactData;

/**
 * El cupón que un widget ya le dio a una persona (0.78.0): lo muestran otra vez el formulario y el chat, lo manda
 * `SendWidgetCoupon` y lo reutiliza el paso «Cupón» del flujo que arrancó con esa captura, para que una persona tenga un
 * solo cupón por promoción. Debe correr dentro del contexto del espacio de trabajo.
 */
final class WidgetCoupons
{
    /**
     * El widget que arrancó un flujo: el origen `widget:wg_…` de `consent.granted` o el `widget_id` de `widget.submitted`.
     *
     * @param  array<string, mixed>  $props
     */
    public static function widgetOf(array $props): ?OnsiteWidget
    {
        $source = is_string($props['source'] ?? null) && str_starts_with($props['source'], 'widget:') ? substr($props['source'], 7) : ($props['widget_id'] ?? null);

        return is_string($source) && $source !== '' ? OnsiteWidget::findByPublicId($source) : null;
    }

    public static function capture(OnsiteWidget $widget, Contact $contact): ?WidgetCapture
    {
        return WidgetCapture::query()->where('widget_id', $widget->id)
            ->whereIn('contact_id', ExportContactData::contactIds($contact))->orderBy('id')->first();
    }

    /** El cupón de la captura si todavía sirve: creado en la tienda, sin usar y sin vencer. */
    public static function usable(?WidgetCapture $capture): ?CouponIssued
    {
        $coupon = $capture?->coupon_id !== null ? CouponIssued::query()->find($capture->coupon_id) : null;

        return $coupon !== null && $coupon->status === 'active' && ($coupon->expires_at === null || $coupon->expires_at->isFuture()) ? $coupon : null;
    }

    /**
     * El cupón que la tienda todavía no alcanzó a crear (0.84.0, `FinishCoupon`): ya es de la persona, aunque aún no sirva.
     */
    public static function pending(?WidgetCapture $capture): ?CouponIssued
    {
        return self::withStatus($capture, 'pending');
    }

    /** El que nunca se pudo crear: no cuenta como dado, así que se le crea otro si lo vuelve a pedir. */
    public static function lost(?WidgetCapture $capture): bool
    {
        return self::withStatus($capture, 'failed') !== null;
    }

    private static function withStatus(?WidgetCapture $capture, string $status): ?CouponIssued
    {
        $coupon = $capture?->coupon_id !== null ? CouponIssued::query()->find($capture->coupon_id) : null;

        return $coupon?->status === $status ? $coupon : null;
    }

    /**
     * ¿El regalo (o ese cupón) es solo para la primera compra y esta persona ya tiene un pedido pagado? No se le dice a
     * quien llena un formulario sin estar reconocido como esa persona (`SubmitWidget`).
     */
    public static function notForBuyer(OnsiteWidget $widget, Contact $contact, ?CouponIssued $coupon = null): bool
    {
        return (($widget->coupon_config['first_purchase_only'] ?? false) || ($coupon?->rules['first_purchase_only'] ?? false)) && self::hasBought($contact);
    }

    public static function hasBought(Contact $contact): bool
    {
        return Order::query()->whereIn('contact_id', ExportContactData::contactIds($contact))->where('is_paid', true)->exists();
    }
}
