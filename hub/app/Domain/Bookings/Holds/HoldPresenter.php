<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentTexts;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Collection;

/** Las horas apartadas para el panel (0.79.0): `BookingHold` de features/agenda/types.ts. */
final class HoldPresenter
{
    /**
     * @param  Collection<int, BookingHold>  $holds
     * @return list<array<string, mixed>>
     */
    public static function many(Collection $holds): array
    {
        $services = BookingService::query()->whereIn('id', $holds->pluck('service_id')->unique())->get()->keyBy('id');
        $contacts = Contact::query()->whereIn('id', $holds->pluck('contact_id')->unique())->get()->keyBy('id');
        $links = PaymentLink::query()->whereIn('id', $holds->pluck('payment_link_id')->filter()->unique())->get()->keyBy('id');
        $out = [];
        foreach ($holds as $hold) {
            $service = $services->get($hold->service_id);
            $contact = $contacts->get($hold->contact_id);
            $link = $hold->payment_link_id !== null ? $links->get($hold->payment_link_id) : null;
            $out[] = [
                'id' => $hold->publicId(), 'status' => $hold->status, 'channel' => $hold->channel,
                'starts_at' => $hold->starts_at->toIso8601ZuluString(), 'ends_at' => $hold->ends_at->toIso8601ZuluString(),
                'service' => $service !== null ? ['id' => $service->publicId(), 'name' => $service->name, 'location' => $service->location, 'color' => $service->color] : null,
                'staff_id' => $hold->staff_id !== null ? PrefixedId::encode(BookingStaff::ID_PREFIX, $hold->staff_id) : null,
                'contact' => $contact !== null ? ['id' => $contact->publicId(), 'name' => trim($contact->first_name.' '.$contact->last_name) ?: null,
                    'email' => ContactAccess::email($contact->email), 'phone' => ContactAccess::phone($contact->phone)] : null,
                // Con anticipo (0.82.0), `price` es lo que cobra el enlace y `total` lo que vale; null: cobra todo.
                'price' => $hold->price, 'total' => $hold->total, 'currency' => $hold->currency, 'pay_until' => $hold->pay_until->toIso8601ZuluString(),
                'processing' => $hold->status === 'held' && $link?->processing_at !== null,
                'payment_url' => $hold->isLive() && $link?->status === 'pending' ? $link->url : null,
                'conversation_id' => $hold->conversation_id !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $hold->conversation_id) : null,
                'payment' => $hold->status === 'unplaced' ? self::payment('paid', $link, $hold->price, $hold->currency) : null,
            ];
        }

        return $out;
    }

    /**
     * El pago de una cita o de una hora: cuánto, cuánto se le devolvió a medias (0.84.0), con qué y el número para buscarlo en la
     * pasarela al devolverlo.
     *
     * @return array<string, string|null>
     */
    public static function payment(string $status, ?PaymentLink $link, ?string $price, ?string $currency): array
    {
        return [
            'status' => $status, 'amount' => $link !== null ? ($link->paid_amount ?? $price) : $price, 'refunded' => $link?->refunded_amount, 'currency' => $link !== null ? $link->currency : $currency,
            'provider' => $link !== null ? PaymentTexts::provider($link->provider) : null,
            'method' => $link?->payment_method !== null ? PaymentTexts::method($link->payment_method) : null,
            'paid_at' => $link?->paid_at?->toIso8601ZuluString(), 'payment_id' => $link?->provider !== PaymentLink::MANUAL ? $link?->provider_payment_id : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function one(BookingHold $hold): array
    {
        return self::many(new Collection([$hold]))[0];
    }
}
