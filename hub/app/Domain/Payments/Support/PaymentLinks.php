<?php

declare(strict_types=1);

namespace App\Domain\Payments\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Actions\RecordLeadPayment;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Privacy\Actions\ExportContactData;
use Illuminate\Support\Facades\Gate;

/**
 * Los enlaces de cobro como los ve el equipo (0.51.0): en el perfil del chat, en el lead y en la respuesta al crearlos o
 * anularlos. ¿Hay una pasarela conectada? (`ready`), para mostrar «Cobrar» o el camino a Conexiones.
 */
final class PaymentLinks
{
    public const PANEL_LIMIT = 5;

    /**
     * @param  bool  $manages  quien mira administra los servicios: deshace también un pago anotado hace más de un día
     * @return array<string, mixed>
     */
    public static function present(PaymentLink $link, bool $manages = false): array
    {
        return [
            'id' => $link->publicId(),
            'kind' => $link->kind,
            'concept' => $link->concept,
            'amount' => (string) $link->amount,
            'currency' => $link->currency,
            'provider' => $link->provider,
            'provider_label' => PaymentTexts::provider($link->provider),
            // Uno que ya venció se dice vencido aunque el hub todavía lo esté revisando (0.84.0).
            'status' => $link->overdue() ? 'expired' : $link->status,
            'url' => $link->isPending() && ! $link->overdue() ? $link->url : null,
            'expires_at' => $link->expires_at?->toIso8601String(),
            'paid_at' => $link->paid_at?->toIso8601String(),
            'paid_amount' => $link->paid_amount !== null ? (string) $link->paid_amount : null,
            // Lo que se devolvió a medias (0.84.0): `paid_amount` es lo que queda.
            'refunded_amount' => $link->refunded_amount,
            'payment_method' => $link->payment_method !== null ? PaymentTexts::method($link->payment_method) : null,
            'created_at' => $link->created_at?->toIso8601String(),
            // Guarda la hora de una cita mientras se paga (0.79.0): al anularlo, esa hora queda libre y se avisa antes (0.84.0).
            'holds_slot' => $link->status === 'pending' && $link->booking_id !== null,
            // Se anotó en un lead (0.85.0): la nota del equipo y si todavía se puede deshacer.
            'note' => $link->provider === PaymentLink::MANUAL ? $link->note : null,
            'can_undo' => RecordLeadPayment::canUndo($link, $manages),
        ];
    }

    /**
     * Los últimos enlaces de la persona (y de sus contactos unidos), del más nuevo al más viejo.
     *
     * @return list<array<string, mixed>>
     */
    public static function forContact(Contact $contact, int $limit = self::PANEL_LIMIT): array
    {
        $links = PaymentLink::query()->whereIn('contact_id', ExportContactData::contactIds($contact))
            ->orderByDesc('created_at')->limit($limit)->get()->all();

        $manages = Gate::allows('ws.manageServices');

        return array_map(fn (PaymentLink $l) => self::present($l, $manages), array_values($links));
    }

    /** @return array{ready: bool, provider: string|null, currency: string|null, links: list<array<string, mixed>>} */
    public static function panel(Contact $contact): array
    {
        $account = PaymentAccount::preferred();

        return [
            'ready' => $account !== null,
            'provider' => $account !== null ? PaymentTexts::provider($account->provider) : null,
            'currency' => $account?->currency,
            'links' => self::forContact($contact),
        ];
    }
}
