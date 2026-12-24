<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use Illuminate\Support\Str;

/**
 * De dónde sale lo que empieza una automatización (0.89.0): con eso se sabe qué revisar cuando deja de llegar y cuánto se espera antes de
 * decirlo. Los nombres y las pistas de cada uno están en `lang/es/flow_health.php`.
 */
final class TriggerKind
{
    public const ORDERS = 'orders';

    public const CART = 'cart';

    public const FORMS = 'forms';

    public const VISITS = 'visits';

    public const AGENDA = 'agenda';

    public const LEADS = 'leads';

    public const CASES = 'cases';

    public const CHATS = 'chats';

    public const LOYALTY = 'loyalty';

    public const OPINIONS = 'opinions';

    public const PEOPLE = 'people';

    public const OTHER = 'other';

    /** Por el comienzo del nombre del evento (el más largo gana). */
    private const FAMILIES = [
        'order.' => self::ORDERS, 'shipment.' => self::ORDERS, 'subscription.' => self::ORDERS,
        'cart.' => self::CART, 'checkout.' => self::CART, 'coupon.' => self::CART,
        'form.' => self::FORMS, 'widget.' => self::FORMS, 'survey.' => self::FORMS,
        'page.' => self::VISITS, 'product.' => self::VISITS, 'category.' => self::VISITS, 'search.' => self::VISITS, 'cta.' => self::VISITS,
        'banner.' => self::VISITS, 'recommendation.' => self::VISITS, 'product_watch.' => self::VISITS, 'identify' => self::VISITS,
        'appointment.' => self::AGENDA, 'package.' => self::AGENDA,
        'lead.' => self::LEADS, 'quote.' => self::LEADS, 'payment_link.' => self::LEADS,
        'case.' => self::CASES,
        'whatsapp.' => self::CHATS, 'social.' => self::CHATS, 'email.' => self::CHATS, 'message.' => self::CHATS,
        'points.' => self::LOYALTY, 'tier.' => self::LOYALTY, 'wallet.' => self::LOYALTY, 'referral.' => self::LOYALTY,
        'review.' => self::OPINIONS, 'nps.' => self::OPINIONS, 'review.submitted' => self::ORDERS,
        'customer.' => self::ORDERS, 'segment.' => self::PEOPLE, 'consent.' => self::PEOPLE,
    ];

    /** Los manda la tienda o el sitio (el plugin o el navegador): sin él no llega ninguno. */
    private const FROM_SITE = [self::ORDERS, self::CART, self::FORMS, self::VISITS];

    /** De esos, los que mide el navegador de quien visita. */
    private const FROM_BROWSER = ['widget.', 'page.', 'product.', 'category.', 'search.', 'cta.', 'banner.', 'recommendation.'];

    /**
     * Pasan cuando alguien del negocio hace algo: marcar una cita, despachar, mover un lead. Un negocio que cierra unos días no los tiene y
     * no está fallando nada, así que se espera una semana de trabajo entera.
     */
    private const BY_TEAM = [
        'order.completed', 'order.status_changed', 'order.cancelled', 'order.refunded', 'shipment.status_changed',
        'appointment.confirmed', 'appointment.rescheduled', 'appointment.cancelled', 'appointment.completed', 'appointment.no_show', 'package.used',
        'package.finished', 'lead.stage_changed', 'lead.won', 'lead.lost', 'quote.sent', 'case.updated', 'case.resolved', 'payment_link.paid', 'payment_link.expired', 'review.requested',
        'message.sent', 'message.delivered', 'message.read', 'message.opened', 'message.clicked', 'message.replied', 'message.failed', 'message.bounced', 'message.unsubscribed',
    ];

    public static function of(string $event): string
    {
        $found = self::OTHER;
        $length = 0;
        foreach (self::FAMILIES as $start => $family) {
            if (strlen($start) > $length && str_starts_with($event, $start)) {
                [$found, $length] = [$family, strlen($start)];
            }
        }

        return $found;
    }

    public static function fromSite(string $event): bool
    {
        return in_array(self::of($event), self::FROM_SITE, true);
    }

    public static function fromBrowser(string $event): bool
    {
        return Str::startsWith($event, self::FROM_BROWSER);
    }

    public static function byTeam(string $event): bool
    {
        return in_array($event, self::BY_TEAM, true);
    }

    /** Las que paran por lo mismo se avisan juntas: pedidos y carritos son la misma tienda. */
    public static function shared(string $event): string
    {
        $family = self::of($event);

        return 'events:'.(in_array($family, [self::ORDERS, self::CART], true) ? 'store' : $family);
    }
}
