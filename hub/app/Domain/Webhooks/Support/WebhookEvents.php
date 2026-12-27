<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Support;

/**
 * Eventos a los que se puede suscribir un webhook (docs/api-publica.md §9), agrupados para el
 * selector del panel. Son los eventos del contrato (eventos.md §4) que llegan a la ingesta o
 * que genera el hub, más los que solo existen aquí (`SYNTHETIC`): `contact.created` (contacto nuevo, lo detecta el
 * hub), los del chat y los cobros por enlace (0.80.0, `PublishHubChanges`) y `webhook.ping` (prueba).
 */
final class WebhookEvents
{
    public const GROUPS = [
        'chats' => ['chat.message_received', 'chat.opened', 'chat.assigned', 'chat.handoff', 'chat.closed'],
        'payments' => ['payment_link.paid', 'payment_link.expired', 'payment_link.refunded'],
        'orders' => ['order.created', 'order.paid', 'order.payment_pending', 'order.completed', 'order.cancelled', 'order.refunded', 'order.failed', 'order.status_changed'],
        'carts' => ['checkout.started', 'checkout.contact_captured', 'cart.abandoned'],
        'contacts' => ['contact.created', 'customer.registered', 'customer.updated', 'form.submitted', 'widget.submitted', 'consent.granted', 'consent.revoked'],
        'leads' => ['lead.created', 'lead.stage_changed', 'lead.won', 'lead.lost'],
        // El cotizador de la web y las cotizaciones con renglones (0.92.0).
        'quotes' => ['quote.requested', 'quote.sent', 'quote.viewed', 'quote.accepted', 'quote.declined'],
        'appointments' => ['appointment.booked', 'appointment.confirmed', 'appointment.rescheduled', 'appointment.cancelled', 'appointment.completed', 'appointment.no_show'],
        // Paquetes de sesiones (0.83.0).
        'packages' => ['package.purchased', 'package.used', 'package.expiring', 'package.finished', 'package.expired'],
        'messages' => ['message.sent', 'message.delivered', 'message.read', 'message.clicked', 'message.replied', 'message.failed', 'message.bounced', 'message.complained', 'message.opened', 'message.unsubscribed', 'whatsapp.inbound', 'social.inbound', 'email.inbound'],
        // Peticiones, quejas y reclamos (0.91.0).
        'cases' => ['case.opened', 'case.updated', 'case.resolved'],
        'reviews' => ['review.submitted', 'review.updated', 'review.collected', 'nps.answered', 'survey.answered'],
        'loyalty' => ['points.earned', 'points.redeemed', 'points.expired', 'tier.changed', 'referral.converted', 'wallet.credited', 'wallet.debited'],
        'subscriptions' => ['subscription.created', 'subscription.renewed', 'subscription.renewal_failed', 'subscription.cancel_requested', 'subscription.paused',
            'subscription.reactivated', 'subscription.cancelled', 'subscription.expired'],
        'shipments' => ['shipment.updated', 'shipment.status_changed'],
        'custom' => ['custom.*'],
    ];

    public const SYNTHETIC = ['contact.created', 'chat.message_received', 'chat.opened', 'chat.assigned', 'chat.handoff', 'chat.closed',
        'payment_link.paid', 'payment_link.expired', 'payment_link.refunded', 'webhook.ping'];

    /** @return list<string> */
    public static function all(): array
    {
        return array_values(array_merge(...array_values(self::GROUPS)));
    }

    /** ¿Es un patrón válido para una suscripción? Exacto del catálogo, `grupo.*` o `*`. */
    public static function isValidPattern(string $pattern): bool
    {
        if ($pattern === '*' || in_array($pattern, self::all(), true)) {
            return true;
        }
        if (str_ends_with($pattern, '.*')) {
            $prefix = substr($pattern, 0, -1);
            foreach (self::all() as $event) {
                if (str_starts_with($event, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
