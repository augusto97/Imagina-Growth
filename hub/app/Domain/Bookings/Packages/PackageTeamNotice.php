<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los avisos al equipo de un paquete que necesita que alguien decida (0.83.0, docs/diseno/paquetes-sesiones.md §6.2): devolvieron el pago
 * y quedan citas, pagaron el mismo dos veces o el dueño del paquete ya no está. Uno por causa.
 */
final class PackageTeamNotice
{
    /** Devolvieron el pago en la pasarela y la persona tiene citas por venir de ese paquete: no se cancelan solas. */
    public static function refundedWithAppointments(Workspace $ws, PackagePurchase $p, int $scheduled): void
    {
        self::send($ws, $p, 'refunded', (string) __('Devolvieron el paquete de :name', ['name' => self::name($p)]),
            trans_choice('{1} «:package»: ya no le quedan sesiones, pero tiene :count cita agendada con ese paquete. No la cancelamos: decide si la mantienes.|[2,*] «:package»: ya no le quedan sesiones, pero tiene :count citas agendadas con ese paquete. No las cancelamos: decide si las mantienes.',
                $scheduled, ['package' => $p->name, 'count' => $scheduled]));
    }

    /** Pagó un enlace viejo cuando ya había comprado el mismo con otro: tiene los dos hasta que el equipo hable con ella. */
    public static function boughtTwice(Workspace $ws, PackagePurchase $p): void
    {
        self::send($ws, $p, 'twice', (string) __(':name pagó dos veces «:package»', ['name' => self::name($p), 'package' => $p->name]),
            (string) __('Pagó un enlace de antes y ya tenía otro igual. Tiene los dos paquetes: pregúntale si los quiere o devuélvele uno.'));
    }

    /**
     * Pagó por un paquete alguien cuyos datos se borraron, antes de que entrara el pago o con sesiones por usar: no hay a quién dárselo.
     * Sin su nombre: ya no está.
     *
     * @param  string  $owed  lo que hay que devolverle: todo, o lo que no usó (`PackagePrices::refund`, calculado antes de borrar)
     */
    public static function orphan(Workspace $ws, PaymentLink $link, string $owed): void
    {
        $vars = ['amount' => OrderActions::money($owed, $link->currency), 'method' => PaymentTexts::method((string) $link->payment_method),
            'provider' => PaymentTexts::provider($link->provider), 'payment' => (string) $link->provider_payment_id];
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'package.review', group: 'appointments', title: (string) __('Hay un pago por devolver de alguien que borraron'),
            body: $link->provider === PaymentLink::MANUAL
                ? (string) __('Tenía un paquete de sesiones sin terminar y sus datos se borraron. Devuélvele :amount: pagó en el negocio (:method).', $vars)
                : (string) __('Tenía un paquete de sesiones sin terminar y sus datos se borraron. Devuélvele :amount en :provider: pago :payment.', $vars),
            path: 'agenda', dedupe: 'pyl:'.$link->id.':orphan', userIds: self::ids([$link->created_by]),
        ));
    }

    private static function send(Workspace $ws, PackagePurchase $p, string $why, string $title, string $body): void
    {
        DeliverTeamNotice::for($ws, new TeamNotice(
            kind: 'package.review', group: 'appointments', title: $title, body: $body, path: 'agenda?paquete='.$p->publicId(), dedupe: 'package:'.$p->id.':'.$why,
            subjectType: 'contact', subjectId: $p->contact_id, userIds: self::ids([$p->created_by]), contactId: $p->contact_id,
        ));
    }

    private static function name(PackagePurchase $p): string
    {
        return Contact::query()->find($p->contact_id)?->displayName() ?: (string) __('Un cliente');
    }

    /**
     * @param  array<int, string|null>  $ids
     * @return list<string>
     */
    private static function ids(array $ids): array
    {
        return array_values(array_filter($ids, fn ($id) => is_string($id) && $id !== ''));
    }
}
