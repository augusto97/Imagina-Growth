<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Actions;

use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Domain\Webhooks\Support\WebhookPayload;

/** Arma el cuerpo de un evento para cada webhook que lo quiere y deja lista su entrega. */
final class PublishWebhookEvent
{
    public function __construct(private readonly QueueWebhookDelivery $queue) {}

    /** @param  array<string, mixed>  $properties */
    public function handle(string $workspaceId, string $event, string $eventId, string $occurredAt, ?string $siteId, ?string $contactId, array $properties): void
    {
        $this->to(SubscriptionIndex::matching($workspaceId, $event), $event, $eventId, $occurredAt, $siteId, $contactId, $properties);
    }

    /**
     * @param  list<string>  $subscriptionIds
     * @param  array<string, mixed>  $properties
     */
    public function to(array $subscriptionIds, string $event, string $eventId, string $occurredAt, ?string $siteId, ?string $contactId, array $properties): void
    {
        if ($subscriptionIds === []) {
            return;
        }
        foreach (WebhookSubscription::withoutWorkspaceScope()->whereIn('id', $subscriptionIds)->where('status', '!=', WebhookSubscription::PAUSED)->get() as $sub) {
            $payload = WebhookPayload::build($sub, $event, $eventId, $occurredAt, $siteId, $contactId, $properties);
            $this->queue->handle($sub, $event, $eventId, $payload, contactId: $contactId);
        }
    }
}
