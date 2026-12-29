<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Bookings\Balance\AppointmentMoney;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderItem;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Segments\Models\Segment;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Cómo se ve cada recurso en la API pública (docs/api-publica.md §7). IDs con prefijo,
 * fechas ISO 8601 y montos como texto decimal. Sin el alcance `contacts:pii`, correos,
 * teléfonos y nombres van enmascarados.
 */
final class Presenters
{
    /** @return array<string, mixed> */
    public static function contact(Contact $c, bool $pii): array
    {
        $show = fn (?string $v): ?string => $v === null || $v === '' ? $v : ($pii ? $v : Pii::maskString($v));

        return [
            'id' => $c->publicId(),
            'email' => $show($c->email),
            'phone' => $show($c->phone),
            'first_name' => $show($c->first_name),
            'last_name' => $show($c->last_name),
            'city' => $c->getAttribute('city'),
            'region_code' => $c->getAttribute('region_code'),
            'country' => $c->getAttribute('country'),
            'locale' => $c->getAttribute('locale'),
            'lifecycle_stage' => $c->getAttribute('lifecycle_stage'),
            'tags' => array_values((array) ($c->getAttribute('tags') ?? [])),
            'renewal_at' => $c->getAttribute('renewal_at')?->toDateString(),
            'orders_count' => (int) $c->getAttribute('orders_count'),
            'revenue_total' => self::money($c->getAttribute('revenue_total_ws')),
            'last_order_at' => self::date($c->getAttribute('last_order_at')),
            'rfm_segment' => $c->getAttribute('rfm_segment'),
            'churn_band' => $c->getAttribute('churn_band'),
            'lead_score' => $c->getAttribute('lead_score') !== null ? (int) $c->getAttribute('lead_score') : null,
            'points_balance' => (int) $c->getAttribute('points_balance'),
            'first_seen_at' => self::date($c->first_seen_at),
            'last_seen_at' => self::date($c->last_seen_at),
            'created_at' => self::date($c->getAttribute('created_at')),
            'updated_at' => self::date($c->getAttribute('updated_at')),
        ];
    }

    /** @return array<string, mixed> */
    public static function order(Order $o, bool $withItems = false): array
    {
        $data = [
            'id' => $o->publicId(),
            'number' => $o->getAttribute('number'),
            'external_id' => $o->external_id,
            'site_id' => PrefixedId::encode('st', $o->site_id),
            'contact_id' => $o->contact_id !== null ? PrefixedId::encode('ct', $o->contact_id) : null,
            'status' => $o->status,
            'is_paid' => (bool) $o->is_paid,
            'is_cod' => (bool) $o->is_cod,
            'paid_at' => self::date($o->getAttribute('paid_at')),
            'currency' => $o->getAttribute('currency'),
            'subtotal' => self::money($o->getAttribute('subtotal')),
            'discount' => self::money($o->getAttribute('discount')),
            'shipping' => self::money($o->getAttribute('shipping')),
            'tax' => self::money($o->getAttribute('tax')),
            'total' => self::money($o->total),
            'refunded' => self::money($o->refunded),
            'total_ws' => self::money($o->total_ws),
            'payment_method' => $o->getAttribute('payment_method_title'),
            'is_offline_payment' => (bool) $o->getAttribute('is_offline_payment'),
            'shipping_city' => $o->getAttribute('shipping_city'),
            'shipping_region_code' => $o->getAttribute('shipping_region_code'),
            'shipping_country' => $o->getAttribute('shipping_country'),
            'coupon_codes' => array_values((array) ($o->coupon_codes ?? [])),
            'items_count' => (int) $o->getAttribute('items_count'),
            'is_first_order' => (bool) $o->getAttribute('is_first_order'),
            'channel_first' => $o->getAttribute('channel_first'),
            'channel_last' => $o->getAttribute('channel_last'),
            'created_at' => self::date($o->getAttribute('created_at')),
            'updated_at' => self::date($o->getAttribute('updated_at')),
            'synced_at' => self::date($o->projected_at),
        ];
        if ($withItems) {
            $data['items'] = $o->items->map(fn (OrderItem $i) => [
                'sku' => $i->getAttribute('sku'),
                'name' => $i->getAttribute('name'),
                'product_id' => $i->getAttribute('external_product_id'),
                'variation_id' => $i->getAttribute('external_variation_id'),
                'qty' => (int) $i->getAttribute('qty'),
                'unit_price' => self::money($i->getAttribute('unit_price')),
                'line_total' => self::money($i->getAttribute('line_total')),
            ])->values()->all();
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public static function segment(Segment $s): array
    {
        return [
            'id' => $s->publicId(),
            'name' => $s->name,
            'description' => $s->getAttribute('description'),
            'kind' => $s->getAttribute('kind'),
            'is_system' => (bool) $s->getAttribute('is_system'),
            'member_count' => (int) $s->getAttribute('member_count'),
            'revenue' => self::money($s->getAttribute('revenue_ws')),
            'channel_counts' => $s->getAttribute('channel_counts'),
            'last_computed_at' => self::date($s->getAttribute('last_computed_at')),
            'created_at' => self::date($s->getAttribute('created_at')),
        ];
    }

    /**
     * Varios leads con lo que ha pagado cada uno, en una sola consulta.
     *
     * @param  list<Lead>  $leads
     * @return list<array<string, mixed>>
     */
    public static function leads(string $workspaceId, array $leads): array
    {
        $paid = LeadMoney::paid($workspaceId, array_map(fn (Lead $l): string => $l->id, $leads));

        $reasons = LostReasons::for($workspaceId);

        return array_map(fn (Lead $l): array => self::lead($l, $reasons, $paid[$l->id] ?? null), $leads);
    }

    /** @return array<string, mixed> */
    public static function lead(Lead $l, LostReasons $reasons, ?string $paid = null): array
    {
        return [
            'id' => $l->publicId(),
            'contact_id' => PrefixedId::encode('ct', $l->contact_id),
            'pipeline_id' => $l->pipeline_id !== null ? PrefixedId::encode('lpl', $l->pipeline_id) : null,
            'stage' => $l->stage,
            'service' => $l->service,
            'value' => self::money($l->value_ws),
            // Lo que ha pagado (0.85.0): si lo ganó un pago, en las ventas cuenta esto y no el valor.
            'paid' => self::money($paid),
            'won_by_payment' => (bool) $l->won_by_payment,
            'score' => (int) $l->score,
            'temperature' => $l->temperature,
            'origin' => $l->origin,
            'origin_ref' => $l->origin_ref,
            'source' => $l->source,
            'next_step' => $l->next_step,
            'next_step_at' => self::date($l->next_step_at),
            'won_at' => self::date($l->won_at),
            'lost_at' => self::date($l->lost_at),
            // El motivo como se lee, con lo que se escribió. Desde la 0.92.0 también su clave en la lista del negocio, su nombre y lo escrito, aparte.
            'lost_reason' => $reasons->text($l->lost_reason_key, $l->lost_reason),
            'lost_reason_key' => $l->lost_reason_key,
            'lost_reason_label' => $reasons->label($l->lost_reason_key),
            'lost_reason_detail' => $l->lost_reason,
            'external_crm_id' => $l->external_crm_id,
            'last_activity_at' => self::date($l->last_activity_at),
            'created_at' => self::date($l->created_at),
            'updated_at' => self::date($l->updated_at),
        ];
    }

    /**
     * @param  array<string, array{name: string}>  $outcomes  los resultados del negocio por su clave (`CloseOutcomes::map`)
     * @return array<string, mixed>
     */
    public static function conversation(Conversation $c, ?ChannelAccount $account, array $outcomes): array
    {
        // Para otro sistema la ventana son 24 horas: los 7 días de Messenger e Instagram son solo de una persona del equipo.
        $open = $account !== null && ConversationWindow::state($account->channel, $c->window_expires_at, $c->last_inbound_at, unofficial: $account->isUnofficial()) === ConversationWindow::OPEN;

        return [
            'id' => $c->publicId(),
            'contact_id' => PrefixedId::encode('ct', $c->contact_id),
            'channel' => $account?->channel->value,
            'status' => $c->status,
            'assigned_to' => $c->assignee_id !== null ? PrefixedId::encode('usr', $c->assignee_id) : null,
            'labels' => array_values((array) ($c->labels ?? [])),
            'ai_mode' => $c->ai_mode,
            // 0.87.0: tampoco si el chat lo tiene otra herramienta conectada al número.
            'can_reply' => $open && $account->isConnected() && ! OtherAssistant::holds($c),
            'window_expires_at' => self::date($c->window_expires_at),
            'unread_count' => $c->unread_count,
            'waiting_since' => self::date(WaitingChats::clock($c)),
            'last_message_at' => self::date($c->last_message_at),
            'last_inbound_at' => self::date($c->last_inbound_at),
            'last_outbound_at' => self::date($c->last_outbound_at),
            // Cómo terminó la última vez que se cerró (0.88.0); sigue aquí si se vuelve a abrir, hasta el próximo cierre.
            'outcome' => $c->outcome,
            'outcome_name' => $c->outcome !== null ? ($outcomes[$c->outcome]['name'] ?? $c->outcome) : null,
            'closed_at' => self::date($c->outcome_at),
            'created_at' => self::date($c->getAttribute('created_at')),
        ];
    }

    /**
     * @param  string|null  $author  quién escribió un saliente (el actor de `conversation_events`)
     * @param  Collection<int, MessageAttachment>|null  $files
     * @return array<string, mixed>
     */
    public static function message(Message $m, ?string $author, ?Collection $files, bool $pii): array
    {
        $payload = (array) $m->payload;
        $erased = ErasedFile::of($payload) !== null; // el equipo borró el archivo (0.88.0): sale lo que escribió junto a él, si quedó
        $revoked = ! $erased && ! empty($payload['revoked']);
        $show = fn (?string $v): ?string => $v === null || $v === '' ? null : ($pii ? $v : Pii::scrub($v));

        return [
            'id' => $m->publicId(),
            'direction' => $m->direction,
            'from' => match (true) {
                $m->direction === 'in' => 'contact',
                in_array($author, ['ai', 'api'], true) => $author,
                $m->source_type === OtherAssistant::SOURCE => 'other_assistant', // otra herramienta conectada al número (0.87.0)
                $author === null ? in_array($m->source_type, BusinessAppMessages::SOURCES, true) : ! in_array($author, ['system', 'flow', 'auto'], true) => 'team',
                default => 'automation',
            },
            'type' => $revoked ? 'revoked' : ($erased ? 'erased' : (string) ($payload['type'] ?? (is_array($payload['wa'] ?? null) ? 'template' : 'text'))),
            'text' => $revoked ? null : $show($erased ? SharedContent::words($payload) : SharedContent::withoutSentFiles($payload)),
            'template' => is_array($payload['wa'] ?? null) ? (string) ($payload['wa']['name'] ?? '') : null,
            'status' => $m->shownStatus(),
            'failed_reason' => $m->failed_reason !== null ? Pii::scrub($m->failed_reason) : null,
            'attachments' => $revoked || $files === null ? [] : $files->map(fn (MessageAttachment $a) => ['kind' => $a->kind, 'mime' => $a->mime, 'name' => $show($a->name), 'caption' => $show($a->caption)])->values()->all(),
            'created_at' => self::date($m->sent_at ?? $m->created_at),
            'delivered_at' => self::date($m->delivered_at),
            'read_at' => self::date($m->read_at),
        ];
    }

    /**
     * @param  Collection<string, BookingStaff>  $staff  por su id interno
     * @return array<string, mixed>
     */
    public static function service(BookingService $s, Collection $staff): array
    {
        return [
            'id' => $s->publicId(),
            'name' => $s->name,
            'description' => $s->description,
            'duration_min' => (int) $s->duration_min,
            'price' => self::money($s->price),
            'plus_tax' => $s->plus_tax,
            'location' => $s->location,
            'pay_before' => $s->payment_mode === 'before',
            'staff' => $staff->filter(fn (BookingStaff $p) => ($s->staff_ids ?? []) === [] || in_array($p->id, (array) $s->staff_ids, true))
                ->map(fn (BookingStaff $p) => ['id' => $p->publicId(), 'name' => $p->name])->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function appointment(Appointment $a, bool $pii): array
    {
        return [
            'id' => $a->publicId(),
            'service_id' => PrefixedId::encode('bs', $a->service_id),
            'staff_id' => $a->staff_id !== null ? PrefixedId::encode('sf', $a->staff_id) : null,
            'contact_id' => PrefixedId::encode('ct', $a->contact_id),
            'lead_id' => $a->lead_id !== null ? PrefixedId::encode('ld', $a->lead_id) : null,
            'status' => $a->status,
            'channel' => $a->channel,
            'starts_at' => self::date($a->starts_at),
            'ends_at' => self::date($a->ends_at),
            'payment_status' => $a->payment_status,
            // Lo que vale, lo que ha pagado y lo que falta (0.82.0).
            ...AppointmentMoney::of($a),
            // El paquete de sesiones que usó (0.83.0): `payment_status` es `package` y la cita no lleva dinero.
            'package_purchase_id' => $a->package_purchase_id !== null ? PrefixedId::encode(PackagePurchase::ID_PREFIX, $a->package_purchase_id) : null,
            'notes' => $a->notes === null || $pii ? $a->notes : Pii::scrub($a->notes),
            'created_at' => self::date($a->getAttribute('created_at')),
            'updated_at' => self::date($a->getAttribute('updated_at')),
        ];
    }

    /** @return array<string, mixed> */
    public static function paymentLink(PaymentLink $l, bool $pii): array
    {
        return [
            'id' => $l->publicId(),
            'contact_id' => $l->contact_id !== null ? PrefixedId::encode('ct', $l->contact_id) : null,
            'conversation_id' => $l->conversation_id !== null ? PrefixedId::encode('cnv', $l->conversation_id) : null,
            'lead_id' => $l->lead_id !== null ? PrefixedId::encode('ld', $l->lead_id) : null,
            'kind' => $l->kind,
            'concept' => $pii ? $l->concept : Pii::scrub($l->concept),
            'amount' => self::money($l->amount),
            'currency' => $l->currency,
            'provider' => $l->provider,
            'status' => $l->status,
            'url' => $l->isPending() ? $l->url : null,
            'expires_at' => self::date($l->expires_at),
            'paid_at' => self::date($l->paid_at),
            'paid_amount' => self::money($l->paid_amount),
            'refunded_amount' => self::money($l->refunded_amount),
            'payment_method' => $l->payment_method,
            'created_at' => self::date($l->created_at),
        ];
    }

    /**
     * Un caso (0.94.0), con lo que ese cliente también puede ver: lo que el equipo anota para sí no sale de la app.
     *
     * @param  string|null  $page  `CaseLink::base`. Con ese enlace se ve el caso sin una cuenta: null si el token no puede ver datos personales
     * @return array<string, mixed>
     */
    public static function supportCase(SupportCase $c, bool $pii, ?string $page): array
    {
        $text = fn (?string $value): ?string => $value === null || $pii ? $value : Pii::scrub($value);

        return [
            'id' => $c->publicId(),
            'number' => $c->number,
            'kind' => $c->kind,
            'status' => $c->status,
            'waiting_on' => $c->waiting_on,
            'subject' => $text($c->subject),
            'what' => $text($c->what),
            'contact_id' => $c->contact_id !== null ? PrefixedId::encode('ct', $c->contact_id) : null,
            'conversation_id' => $c->conversation_id !== null ? PrefixedId::encode('cnv', $c->conversation_id) : null,
            'order_id' => $c->order_id !== null ? PrefixedId::encode(Order::ID_PREFIX, $c->order_id) : null,
            'appointment_id' => $c->appointment_id !== null ? PrefixedId::encode(Appointment::ID_PREFIX, $c->appointment_id) : null,
            'reference' => $text($c->reference),
            'via' => $c->created_via,
            'assigned_to' => $c->owner_id !== null ? PrefixedId::encode('usr', $c->owner_id) : null,
            'received_at' => self::date($c->received_at),
            'due_at' => self::date($c->due_at),
            'answer' => $text($c->answer),
            'resolved_at' => self::date($c->resolved_at),
            'on_time' => $c->onTime(),
            'business_days' => $c->took,
            'cancel_reason' => $text($c->cancel_reason),
            'reopened' => $c->reopened,
            'rating' => $c->rating,
            // Si la persona pidió borrar sus datos, su página ya no existe.
            'url' => $page !== null && $c->contact_id !== null ? $page.CaseLink::token($c) : null,
            'created_at' => self::date($c->created_at),
            'updated_at' => self::date($c->updated_at),
        ];
    }

    /** @return array<string, mixed> algo que pasó en un caso, de lo que ese cliente ve en su página */
    public static function caseEvent(SupportCaseEvent $e, bool $pii): array
    {
        return ['id' => $e->publicId(), 'kind' => $e->kind, 'by' => $e->actor, 'text' => $e->body === null || $pii ? $e->body : Pii::scrub($e->body), 'at' => self::date($e->created_at)];
    }

    /**
     * @param  bool  $needsApproval  en ese negocio toda campaña necesita aprobación antes de salir (0.94.0, `ApprovalRule`)
     * @return array<string, mixed>
     */
    public static function campaign(Campaign $c, bool $needsApproval): array
    {
        return [
            'id' => $c->publicId(),
            'name' => $c->name,
            'channel' => $c->channel,
            'status' => $c->status,
            'audience' => $c->getAttribute('audience'),
            'needs_approval' => $needsApproval,
            'created_at' => self::date($c->getAttribute('created_at')),
        ];
    }

    public static function date(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->toIso8601String() : (is_string($value) && $value !== '' ? $value : null);
    }

    public static function money(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) && preg_match('/^-?\d+\.\d{2}$/', $value) === 1 ? $value : number_format((float) $value, 2, '.', '');
    }
}
