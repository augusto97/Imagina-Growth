<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Commerce\Models\Order;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Los eventos de los casos (0.91.0, eventos.md v25), sin datos personales, para las automatizaciones, los grupos, los webhooks y la historia
 * de la persona. Salen cuando ya se guardó el cambio, y un problema al emitirlos no deshace nada.
 */
final class CaseEvents
{
    public static function opened(Workspace $ws, SupportCase $case): void
    {
        // Como en todo el contrato, `order_id` es el del pedido en su tienda: con ese, el evento sale por el sitio de ese pedido.
        $order = $case->order_id !== null ? Order::query()->find($case->order_id) : null;
        self::emit($ws, $case, 'case.opened', self::props($case, $order?->external_id), $case->id, $order !== null ? Site::query()->find($order->site_id) : null);
    }

    /**
     * Lo que se dice de un caso abierto. También lo lleva una automatización «Cuando algo no pasa» (0.93.0).
     *
     * @return array<string, mixed>
     */
    public static function props(SupportCase $case, ?string $order): array
    {
        return self::base($case) + [
            'via' => $case->created_via,
            'order_id' => $order,
            'appointment_id' => $case->appointment_id !== null ? PrefixedId::encode(Appointment::ID_PREFIX, $case->appointment_id) : null,
            'due_at' => $case->due_at->toIso8601ZuluString(),
        ];
    }

    /** Lo que cambia para el cliente. Una nota, un responsable o lo que se le escribe no son un cambio del caso. */
    public static function updated(Workspace $ws, SupportCase $case, SupportCaseEvent $event): void
    {
        self::emit($ws, $case, 'case.updated', self::base($case) + [
            'change' => $event->kind, 'status' => $case->status, 'due_at' => $case->due_at->toIso8601ZuluString(), 'rating' => $event->kind === 'rated' ? $case->rating : null,
        ], $event->id);
    }

    /** Una vez por respuesta: si se reabre y se vuelve a contestar, sale otra vez. */
    public static function resolved(Workspace $ws, SupportCase $case, SupportCaseEvent $event): void
    {
        self::emit($ws, $case, 'case.resolved', self::base($case) + ['on_time' => $case->onTime() === true, 'business_days' => CaseDeadline::took($ws, $case) ?? 0, 'reopened' => $case->reopened], $event->id);
    }

    /** @return array{case_id: string, number: int, kind: string} */
    private static function base(SupportCase $case): array
    {
        return ['case_id' => $case->publicId(), 'number' => $case->number, 'kind' => $case->kind];
    }

    /** @param  array<string, mixed>  $props */
    private static function emit(Workspace $ws, SupportCase $case, string $event, array $props, string $once, ?Site $site = null): void
    {
        $contact = $case->contact_id;
        $site ??= BookingSettings::site($ws);
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:'.$event.':'.$once)->toString();
        DB::afterCommit(fn () => rescue(fn () => app(HubEvents::class)->emit($ws, $event, $props, $contact, $site, eventId: $id)));
    }
}
