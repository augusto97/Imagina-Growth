<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Ramsey\Uuid\Uuid;

/**
 * «Cobro pagado» y «Cobro vencido» (0.80.0, eventos.md §4.6): `payment_link.paid` y `payment_link.expired` para las
 * automatizaciones, los grupos y la historia de la persona. Una vez por enlace (el ID sale del enlace) y sin el concepto,
 * que lo escribe el equipo y puede traer un nombre. Los webhooks los manda `PublishHubChanges`, con su propio formato.
 */
final class PaymentLinkEvents
{
    public static function paid(Workspace $workspace, PaymentLink $link): void
    {
        self::emit($workspace, $link, 'payment_link.paid', (string) $link->paid_amount, ['payment_method' => $link->payment_method]);
    }

    /**
     * Sin persona no hay a quién escribirle; el de una cita ya lo avisa la agenda al soltar la hora; y si la persona tiene
     * otro enlace por lo mismo, pendiente o pagado, recordarle el viejo la confunde. Tampoco a quien ya pagó una parte
     * (0.81.0): lo resuelve el equipo. El del saldo de una cita (0.82.0) sale solo si esa cita todavía debe algo.
     */
    public static function expired(Workspace $workspace, PaymentLink $link): void
    {
        if ($link->balance_for !== null && ! Appointment::query()->whereKey($link->balance_for)->where('balance_due', '>', 0)->exists()) {
            return;
        }
        if ($link->contact_id === null || $link->booking_id !== null || $link->received_amount !== null || PaymentLink::query()->where('contact_id', $link->contact_id)->whereKeyNot($link->id)
            ->where('concept', $link->concept)->whereIn('status', ['pending', 'paid'])->where('created_at', '>=', $link->created_at)->exists()) {
            return;
        }
        self::emit($workspace, $link, 'payment_link.expired', (string) $link->amount, []);
    }

    /**
     * Lo que se dice de un enlace, sin el concepto. También lo lleva una automatización «Cuando algo no pasa» (0.93.0).
     *
     * @return array<string, mixed>
     */
    public static function props(PaymentLink $link, ?string $amount = null): array
    {
        return [
            'payment_link_id' => $link->publicId(), 'kind' => $link->kind, 'amount' => $amount ?? (string) $link->amount, 'currency' => $link->currency,
            'provider' => $link->provider, 'source' => $link->created_via,
        ];
    }

    /** @param  array<string, mixed>  $more */
    private static function emit(Workspace $workspace, PaymentLink $link, string $event, string $amount, array $more): void
    {
        app(HubEvents::class)->emit($workspace, $event, self::props($link, $amount) + $more, $link->contact_id,
            eventId: Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:'.$event.':'.$link->id)->toString());
    }
}
