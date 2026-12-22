<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdChats;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Measurement\Audiences\AudienceEligibility;
use App\Domain\Measurement\Conversions\ConversionInput;
use App\Domain\Measurement\Conversions\Platforms\MetaMessagingTarget;
use App\Domain\Measurement\Enums\DestinationMode;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Models\AdChatArrival;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\RedisKey;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de qué se le cuenta a Meta de los chats que llegan de un anuncio de clic a WhatsApp (0.75.0, modulos.md
 * M06): `LeadSubmitted` al crearse el lead del chat, `QualifiedLead` al calificarse y `Purchase` con el valor y la moneda
 * al pagarse la venta que se cerró en el chat. Sale por `MetaMessagingTarget` con el `ctwa_clid` del anuncio.
 *
 * Una venta, un solo aviso (Meta no quita los repetidos de mensajería):
 * - lo que se compra en el sitio lo cuenta la web (píxel y servidor), como pide Meta, también si la persona llegó del chat;
 * - un pedido hecho en el chat o a mano en la tienda (`CHAT_ORDERS`), un cobro del chat y un lead ganado van por aquí y
 *   entonces no van por el servidor de la web a Meta (a Google, TikTok y LinkedIn no les cambia nada);
 * - si el sitio tiene el píxel y ese pedido se paga en línea, la página de gracias ya avisa: se queda en la web.
 *
 * El interruptor es `settings.measurement.whatsapp_ads`; mientras nadie lo toque sigue a los destinos de Meta: encendido
 * si alguno activo manda ese evento.
 */
final class ChatConversions
{
    public const SETTING = 'measurement.whatsapp_ads';

    /** Hasta cuántos días después de llegar del anuncio una venta se le cuenta a Meta (ella decide si se la atribuye). */
    public const PURCHASE_DAYS = 28;

    /** Lo mismo para el lead y el lead calificado. */
    public const LEAD_DAYS = 7;

    /** Meta rechaza un evento de hace más de 7 días; se deja uno para los reintentos. */
    private const MAX_AGE_DAYS = 6;

    /** `created_via` de un pedido que no se armó en el sitio: el enlace de pago del chat y el que crea el equipo a mano. */
    public const CHAT_ORDERS = ['imagina-growth', 'admin'];

    /** De dónde salen los leads del chat; los de un formulario ya van por la web. */
    private const CHAT_LEADS = ['whatsapp', 'manual'];

    /** Evento de Imagina Growth → el de Meta y el evento que dice, en un destino de Meta, si el dueño lo comparte. */
    private const EVENTS = [
        'lead.created' => ['LeadSubmitted', 'form.submitted'],
        'lead.qualified' => ['QualifiedLead', 'lead.qualified'],
        'lead.won' => ['Purchase', 'lead.won'],
        'order.paid' => ['Purchase', 'order.paid'],
    ];

    public function __construct(private readonly MetaMessagingTarget $messaging) {}

    /** Lo que eligió el dueño, o null si nunca tocó el interruptor. */
    public static function chosen(Workspace $workspace): ?bool
    {
        $chosen = $workspace->setting(self::SETTING);

        return is_bool($chosen) ? $chosen : null;
    }

    /** ¿Se avisa este evento? Sin evento, si hay algo encendido. */
    public function enabled(Workspace $workspace, ?string $event = null): bool
    {
        return self::chosen($workspace) ?? $this->metaDestinations($workspace)
            ->contains(fn (AdDestination $d) => $event === null || $d->sends(self::EVENTS[$event][1]));
    }

    /**
     * El último anuncio por el que esa persona escribió, con su clic y el número que lo recibió.
     *
     * @return array{ctwa_clid: string|null, account: ChannelAccount|null}|null
     */
    public function arrival(Workspace $workspace, string $contactId, int $days, ?int $at = null): ?array
    {
        // Un minuto de margen: la hora del mensaje la pone Meta y no siempre va igual que la nuestra.
        $until = now()->setTimestamp($at ?? time())->addMinute();
        $arrival = AdChatArrival::query()->where('workspace_id', $workspace->id)->where('contact_id', $contactId)
            ->where('channel', 'whatsapp')->where('has_click_id', true)
            ->whereBetween('arrived_at', [$until->copy()->subDays($days), $until])
            ->orderByDesc('arrived_at')->first();
        if ($arrival === null) {
            return null;
        }
        $message = Message::query()->where('workspace_id', $workspace->id)->find($arrival->message_id);
        $clid = $message !== null ? (((array) $message->payload)['ctwa_clid'] ?? null) : null;
        $accountId = $message?->channel_account_id;
        if ($accountId === null && $arrival->conversation_id !== null) {
            $accountId = Conversation::query()->where('workspace_id', $workspace->id)->whereKey($arrival->conversation_id)->value('channel_account_id');
        }

        return [
            'ctwa_clid' => is_string($clid) && $clid !== '' ? $clid : null,
            'account' => is_string($accountId) ? ChannelAccount::query()->where('workspace_id', $workspace->id)->whereKey($accountId)->first() : null,
        ];
    }

    /**
     * Un pedido pagado. Devuelve si la venta se cuenta por el chat: entonces el servidor de la web no se la manda a Meta.
     */
    public function order(Workspace $workspace, EventIngested $event, ConversionInput $input): bool
    {
        $contact = self::isChatOrder($event) && $event->contactId !== null ? Contact::query()->find($event->contactId) : null;
        if ($contact === null || $this->pixelReports($workspace, $event)) {
            return false;
        }

        return $this->sale($workspace, $contact, 'order.paid', $event->eventId, $input->occurredAt, $input->value, $input->currency,
            $input->orderId, 'order:'.$event->siteId.':'.$input->orderId);
    }

    public static function isChatOrder(EventIngested $event): bool
    {
        return $event->event === 'order.paid' && in_array($event->envelope['properties']['order']['created_via'] ?? null, self::CHAT_ORDERS, true);
    }

    /**
     * Una venta cerrada en el chat. Devuelve false si no va por aquí: apagado, sin valor, sin anuncio en el plazo, un número
     * que no es oficial o sin el permiso de Meta, o sin el consentimiento de anuncios. `$once` identifica la venta.
     */
    public function sale(Workspace $workspace, Contact $contact, string $event, string $eventId, int $at, ?string $value, ?string $currency, ?string $orderId, string $once): bool
    {
        if ($value === null || (float) $value <= 0 || $currency === null || ! $this->enabled($workspace, $event)) {
            return false;
        }
        $arrival = $this->arrival($workspace, $contact->id, self::PURCHASE_DAYS, $at);
        if ($arrival === null || $arrival['account'] === null || MetaMessagingTarget::missingScope($arrival['account']) || ! self::allowed($workspace, $contact)) {
            return false;
        }

        return $this->report($workspace, $contact, $arrival, $event, $eventId, $at, $value, $currency, $orderId, $once) !== null;
    }

    /** El lead que nace en el chat de un anuncio. */
    public function leadCreated(Workspace $workspace, EventIngested $event): void
    {
        $lead = $event->envelope['properties'] ?? [];
        if ($event->contactId === null || ! in_array($lead['origin'] ?? null, self::CHAT_LEADS, true) || ! $this->enabled($workspace, 'lead.created')) {
            return;
        }
        $contact = Contact::query()->find($event->contactId);
        $arrival = $contact !== null ? $this->arrival($workspace, $contact->id, self::LEAD_DAYS) : null;
        if ($contact === null || $arrival === null || ! self::allowed($workspace, $contact)) {
            return;
        }
        $this->report($workspace, $contact, $arrival, 'lead.created', $event->eventId, time(), null, null, null, 'lead:'.($lead['lead_id'] ?? $event->eventId));
    }

    /**
     * Encola el aviso, una sola vez por `$once`. Devuelve true si salió ahora, false si ya había salido y null si no se
     * puede: el número no es de la API oficial, falta el clic o pasó hace más de lo que Meta recibe.
     *
     * @param  array{ctwa_clid: string|null, account: ChannelAccount|null}  $arrival
     */
    public function report(Workspace $workspace, Contact $contact, array $arrival, string $event, string $eventId, int $at, ?string $value, ?string $currency, ?string $orderId, string $once): ?bool
    {
        ['ctwa_clid' => $clid, 'account' => $account] = $arrival;
        $at = min($at, time());
        if ($clid === null || $account === null || ! MetaMessagingTarget::eligible($account) || $at < now()->subDays(self::MAX_AGE_DAYS)->getTimestamp()) {
            return null;
        }
        $name = self::EVENTS[$event][0];
        if (! Cache::add(RedisKey::for($workspace->id, 'conv:'.MetaMessagingTarget::KEY.":{$name}:{$once}"), 1, now()->addDays(60))) {
            return false;
        }
        $payload = $this->messaging->envelope($account, new ConversionInput(
            workspaceId: $workspace->id,
            siteId: '',
            event: $event,
            eventId: $eventId,
            occurredAt: $at,
            sourceUrl: null,
            referrer: null,
            ip: null,
            userAgent: null,
            contactId: $contact->id,
            anonymousId: null,
            sessionId: null,
            defaultCountry: (string) ($workspace->setting('default_phone_country') ?? $workspace->country),
            email: $contact->email,
            phone: $contact->phone,
            value: $value,
            currency: $currency,
            orderId: $orderId,
            ctwaClid: $clid,
            consentGranted: true,
        ), $name);
        // Sin destino: no es el conjunto de datos del sitio, es el del número (su estado lo da ChatConversionsStatus).
        DeliverConversion::dispatch($workspace->id, '', MetaMessagingTarget::KEY, $payload, [
            'source_event_id' => $eventId,
            'source_event' => $event,
            'conversion' => $name,
            'contact_id' => $contact->id,
            'match_keys' => $this->messaging->matchKeys($payload),
            'first_attempt_at' => time(),
            'attempt' => 1,
        ])->onQueue(Platform::Meta->queue())->afterCommit();

        return true;
    }

    /** El mismo consentimiento de las audiencias (cumplimiento.md §3.3). */
    private static function allowed(Workspace $workspace, Contact $contact): bool
    {
        return AudienceEligibility::apply(DB::table('contacts as c')->where('c.workspace_id', $workspace->id)->where('c.id', $contact->id), $workspace)->exists();
    }

    /**
     * ¿La página de gracias del sitio pudo avisar ya esta venta? Solo con el píxel puesto y un pago en línea: con
     * transferencia o contraentrega el pedido todavía no está pagado cuando la persona ve esa página.
     */
    private function pixelReports(Workspace $workspace, EventIngested $event): bool
    {
        $method = $event->envelope['properties']['order']['payment_method'] ?? null;
        if (! is_array($method) || ($method['id'] ?? '') === '' || ($method['is_offline'] ?? false) === true) {
            return false;
        }

        // Una cuenta publicitaria sin píxel (0.77.0) no avisa nada desde la web.
        return $this->metaDestinations($workspace)->contains(fn (AdDestination $d) => $d->mode !== DestinationMode::ServerOnly && $d->credential('dataset_id') !== null);
    }

    /** @return Collection<int, AdDestination> */
    private function metaDestinations(Workspace $workspace): Collection
    {
        return AdDestination::query()->where('workspace_id', $workspace->id)->where('platform', Platform::Meta)->where('status', 'active')->get();
    }
}
