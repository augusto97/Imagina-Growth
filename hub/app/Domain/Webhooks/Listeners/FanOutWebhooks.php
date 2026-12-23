<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Listeners;

use App\Domain\Bookings\Balance\AppointmentMoney;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Support\EventProps;
use App\Domain\Webhooks\Actions\PublishWebhookEvent;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Ingest\Events\EventIngested;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;
use Ramsey\Uuid\Uuid;

/**
 * De la ingesta (eventos del sitio y del hub) a los webhooks suscritos. Consulta un índice en
 * caché: si nadie quiere el evento no toca la base. Además genera `contact.created` cuando el
 * evento trae un contacto creado en los últimos 2 minutos (una sola vez por contacto).
 */
final class FanOutWebhooks
{
    public function __construct(private readonly PublishWebhookEvent $publish) {}

    public function handle(EventIngested $event): void
    {
        // Los cobros por enlace los manda `PublishHubChanges` con el chat, el lead y la cita (0.80.0): aquí saldrían dos veces.
        $ids = str_starts_with($event->event, 'payment_link.') ? [] : SubscriptionIndex::matching($event->workspaceId, $event->event);
        $wantsContact = $event->contactId !== null ? SubscriptionIndex::matching($event->workspaceId, 'contact.created') : [];
        if ($ids === [] && $wantsContact === []) {
            return;
        }
        $properties = is_array($event->envelope['properties'] ?? null) ? $event->envelope['properties'] : [];
        // Las citas que se pagan dicen también cuánto valen, cuánto ha pagado y cuánto falta (0.82.0).
        if ($ids !== [] && str_starts_with($event->event, 'appointment.') && is_string($properties['appointment_id'] ?? null)) {
            $properties += AppointmentMoney::webhook($event->workspaceId, PrefixedId::decode('ap', $properties['appointment_id']));
        }
        $occurredAt = is_string($event->envelope['occurred_at'] ?? null) ? $event->envelope['occurred_at'] : now()->toIso8601String();

        $this->publish->to($ids, $event->event, $event->eventId, $occurredAt, $event->siteId, $event->contactId, $properties);

        if ($wantsContact !== [] && $event->contactId !== null) {
            $this->contactCreated($event, $wantsContact);
        }
    }

    /**
     * Solo las columnas que hacen falta (no el contacto completo con sus datos cifrados), y la marca de la caché se
     * revisa antes: un contacto ya avisado o que ya se vio que no es nuevo no vuelve a tocar la base en 24 h (0.42.0).
     *
     * @param  list<string>  $subscriptionIds
     */
    private function contactCreated(EventIngested $event, array $subscriptionIds): void
    {
        $seen = 'webhooks:contact_created:'.$event->contactId;
        if (Cache::has($seen)) {
            return;
        }
        /** @var Contact|null $contact */
        $contact = Contact::withoutWorkspaceScope()->where('workspace_id', $event->workspaceId)
            ->select(['id', 'workspace_id', 'created_at', 'first_source'])->find($event->contactId);
        $createdAt = $contact?->getAttribute('created_at');
        if ($contact === null || $createdAt === null) {
            return;
        }
        if ($createdAt->lt(now()->subMinutes(2))) {
            Cache::put($seen, 0, 86400); // ya no es nuevo: no se vuelve a mirar

            return;
        }
        if (! Cache::add($seen, 1, 86400)) {
            return;
        }
        $eventId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:contact.created:'.$contact->id)->toString();
        $data = [
            'contact_id' => PrefixedId::encode('ct', $contact->id),
            'first_event' => $event->event,
            'first_source' => EventProps::sanitize((array) ($contact->getAttribute('first_source') ?? [])),
        ];
        $this->publish->to($subscriptionIds, 'contact.created', $eventId, $createdAt->toIso8601String(), $event->siteId, $contact->id, $data);
    }
}
