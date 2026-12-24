<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\FollowUp;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Capture\Support\WhatsAppOptIn;
use App\Domain\Cases\Support\CaseMark;
use App\Domain\Commerce\Models\Order;
use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ScheduledInboxMessage;
use App\Domain\Intelligence\Ai\Agent\Support\OpenPromises;
use App\Domain\Intelligence\Predictions\Support\BestHour;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * El siguiente seguimiento de un chat (0.73.0, modulos.md M11): cuál mensaje toca (`step` de `total`) y cuándo (`at`), o
 * por qué no hay (`stopped`). Es **la** regla de a quién se le hace seguimiento: la usan el comando que los manda, el
 * trabajo que lo escribe (que la vuelve a revisar), el chat de la bandeja y el cierre por inactividad.
 *
 * El ciclo empieza con lo último que escribió el cliente (tocar «Sí, quiero» en la pregunta de permiso no cuenta como
 * respuesta) y se detiene solo cuando responde, compra, agenda, el lead se cierra, se da de baja o dice que no quiere
 * mensajes, el chat se cierra, una persona lo detiene o programa un mensaje, o ya salieron todos. Mientras tenga un reclamo abierto, espera (0.91.0).
 */
final class FollowUpPlan
{
    /** El seguimiento que salió y el que se detuvo (`conversation_events.kind`). */
    public const SENT = 'follow_up';

    public const OFF = 'follow_up_off';

    /** Volver a activarlo después de «No hacer seguimiento». */
    public const ON = 'follow_up_on';

    /** Se detuvo en este chat, pero una persona puede retomarlo. */
    public const RESUMABLE = ['cancelled', 'finished', 'unverified', 'unsent'];

    private function __construct(
        public readonly int $step,
        public readonly int $total,
        public readonly int $wait,
        public readonly ?CarbonImmutable $at,
        public readonly ?string $stopped,
        /** Lo último lo escribió una persona del equipo (en el panel o desde su celular). */
        public readonly bool $byTeam,
        /** Desde cuándo cuenta: lo último que escribió el cliente. */
        public readonly ?CarbonImmutable $since,
        public readonly ?Contact $contact,
        /** @var list<string> los mensajes que ya salieron por otro canal en este ciclo (no están en el chat) */
        public readonly array $elsewhere = [],
    ) {}

    /** ¿Toca escribirle ahora? */
    public function due(?CarbonInterface $now = null): bool
    {
        return $this->stopped === null && $this->at !== null && $this->at->lessThanOrEqualTo(CarbonImmutable::instance($now ?? now()));
    }

    public function isLast(): bool
    {
        return $this->step >= $this->total;
    }

    /** @param  array{enabled: bool, steps: list<int>, team: bool, best_hour: bool, ask_permission: bool, other_channels: bool, paid_templates: bool}  $rules */
    public static function for(Workspace $workspace, Conversation $c, array $rules, ?CarbonInterface $now = null): self
    {
        $now = CarbonImmutable::instance($now ?? now());
        $total = count($rules['steps']);
        $none = fn (string $why, ?CarbonImmutable $since = null, ?Contact $contact = null, int $step = 0): self => new self($step, $total, 0, null, $why, false, $since, $contact);

        // En un correo (0.96.0) no se insiste solo.
        if (! $rules['enabled'] || $c->isMail()) {
            return $none('disabled');
        }
        if ($c->status !== 'open') {
            return $none('closed');
        }
        if (OtherAssistant::holds($c, $now)) {
            return $none('other_assistant'); // lo atiende otra herramienta conectada al número (0.87.0)
        }
        if ($c->ai_hold === 'review' || $c->ai_review_turn_id !== null) {
            return $none('review');
        }
        // El cliente espera algo que se le prometió (0.87.0): la respuesta del equipo o la novedad de su pedido.
        if (OpenPromises::in($c->id)) {
            return $none('promise');
        }
        // Corre una acción que inició el equipo (0.79.0): ella pregunta y termina sola si no responde.
        if ($c->ai_hold === 'task') {
            return $none('task');
        }
        // Una persona apagó la IA en este chat a propósito: tampoco hace seguimiento.
        if ($c->ai_hold === 'person' && $c->ai_mode !== 'auto') {
            return $none('person_off');
        }
        $lastOut = $c->last_outbound_at;
        if ($lastOut === null || $c->contact_id === null) {
            return $none('not_ours');
        }
        if ($c->last_inbound_at !== null && $c->last_inbound_at->greaterThan($lastOut)) {
            return $none('waiting_us');
        }
        $contact = Contact::query()->find($c->contact_id);
        if ($contact === null || ! ContactRelationship::contactAiReplies($contact)) {
            return $none('not_customer');
        }

        // Quién escribió lo último: la IA, el equipo, o nadie de los dos (una automatización, la respuesta automática…).
        $last = ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->orderByDesc('created_at')->orderByDesc('id')->first();
        $author = $last?->actor;
        $byTeam = is_string($author) && ($author === BusinessAppMessages::ACTOR || PrefixedId::isUlid($author));
        if (($author !== 'ai' && ! $byTeam) || ($byTeam && ! $rules['team']) || ($c->ai_mode !== 'auto' && ! $rules['team'])) {
            return $none('not_ours');
        }
        // Lo último que le escribimos no llegó: insistir por ahí no sirve, y el equipo ya ve el error en el chat.
        $lastId = PrefixedId::decode(Message::ID_PREFIX, (string) (($last->data ?? [])['message'] ?? ''));
        if ($lastId !== null && Message::query()->whereKey($lastId)->whereIn('status', ['failed', 'bounced'])->exists()) {
            return $none('failed');
        }

        $since = self::cycleStart($c);
        if (self::repliedElsewhere($c, $since)) {
            return $none('replied', $since, $contact);
        }
        $done = [];
        $off = null;
        foreach (ConversationEvent::query()->where('conversation_id', $c->id)->whereIn('kind', [self::SENT, self::OFF, self::ON])
            ->where('created_at', '>', $since)->orderBy('id')->get() as $event) {
            if ($event->kind === self::SENT) {
                $done[] = $event;
            } else {
                $off = $event->kind === self::OFF ? $event : null;
            }
        }
        if ($off !== null) {
            return $none((string) (($off->data ?? [])['reason'] ?? 'cancelled'), $since, $contact, count($done) + 1);
        }
        $step = count($done) + 1;
        if ($step > $total) {
            return $none('done', $since, $contact, $total);
        }
        if (($why = self::outcome($c, $contact, $since)) !== null) {
            return $none($why, $since, $contact, $step);
        }
        // Está reclamando (0.91.0): retomar la venta, también dentro de las 24 horas, sería no haberlo escuchado. Sigue si se resuelve a tiempo.
        if (CaseMark::quiet($workspace, $contact)) {
            return $none(PolicyDecision::OPEN_CASE, $since, $contact, $step);
        }

        $wait = $rules['steps'][$step - 1];
        $account = ChannelAccount::query()->find($c->channel_account_id);
        $tz = self::timezone($workspace, $contact);
        $channel = $account !== null ? $account->channel : Channel::WhatsApp;
        $at = FollowUpSchedule::at($wait, CarbonImmutable::instance($lastOut), $tz,
            $account !== null && ! $account->isUnofficial() && ! $channel->hasNoWindow() && $c->window_expires_at !== null ? CarbonImmutable::instance($c->window_expires_at) : null,
            $rules['best_hour'] ? BestHour::forContact($workspace->id, self::preferredHour($contact), $channel->value) : null);
        if (FollowUpSchedule::expires($wait, $at)->lessThan($now)) {
            return $none('late', $since, $contact, $step);
        }

        return new self($step, $total, $wait, $at, null, $byTeam, $since, $contact, self::elsewhereTexts($done));
    }

    /** La hora de la persona, o la del negocio si no se conoce la suya. */
    public static function timezone(Workspace $workspace, ?Contact $contact): string
    {
        $zone = $contact?->getAttribute('timezone');
        $country = strtoupper((string) ($contact?->getAttribute('country') ?: $workspace->country ?: 'CO'));

        return LegalWindow::timezoneFor($country, is_string($zone) && $zone !== '' ? $zone : $workspace->timezone);
    }

    private static function preferredHour(Contact $contact): ?int
    {
        $hour = $contact->getAttribute('preferred_hour');

        return is_numeric($hour) ? (int) $hour : null;
    }

    /** Lo último que escribió el cliente (el toque de la pregunta de permiso no es una respuesta) o cuándo se abrió el chat. */
    private static function cycleStart(Conversation $c): CarbonImmutable
    {
        foreach (Message::query()->where('conversation_id', $c->id)->where('direction', 'in')->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get(['id', 'payload', 'created_at']) as $m) {
            if (! WhatsAppOptIn::isButton(((array) $m->payload)['button_payload'] ?? null) && $m->created_at !== null) {
                return CarbonImmutable::instance($m->created_at);
            }
        }

        return CarbonImmutable::instance($c->last_inbound_at ?? $c->opened_at ?? $c->created_at ?? now()->subYear());
    }

    /** ¿Escribió después por otro chat (otro número u otro canal)? */
    private static function repliedElsewhere(Conversation $c, CarbonImmutable $since): bool
    {
        return Message::query()->where('contact_id', $c->contact_id)->where('direction', 'in')->where('created_at', '>', $since)
            ->where(fn ($q) => $q->whereNull('conversation_id')->orWhere('conversation_id', '<>', $c->id))->exists();
    }

    /** Lo que ya pasó con la persona desde que escribió y hace innecesario (o indebido) insistir. */
    private static function outcome(Conversation $c, Contact $contact, CarbonImmutable $since): ?string
    {
        if (Order::query()->where('contact_id', $contact->id)->where('created_at', '>=', $since)->whereNotIn('status', ['cancelled', 'failed', 'trash'])->exists()) {
            return 'bought';
        }
        if (Appointment::query()->where('contact_id', $contact->id)->where('created_at', '>=', $since)->where('status', '<>', 'cancelled')->exists()) {
            return 'booked';
        }
        // Apartó una hora y tiene el enlace para pagarla (0.79.0): el aviso de que se le vence sale aparte.
        if (BookingHold::query()->where('contact_id', $contact->id)->where('status', 'held')->where('held_until', '>', now())->exists()) {
            return 'held';
        }
        if (Lead::query()->where('contact_id', $contact->id)->where(fn ($q) => $q->where('won_at', '>=', $since)->orWhere('lost_at', '>=', $since))->exists()) {
            return 'lead_closed';
        }
        $channel = ChannelAccount::query()->find($c->channel_account_id)?->channel;
        if ($channel !== null && ContactConsent::query()->where('contact_id', $contact->id)->where('channel', $channel->value)->where('purpose', 'marketing')->where('status', 'revoked')->exists()) {
            return 'unsubscribed';
        }
        $answer = ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', TeamOptIn::ANSWERED)->where('created_at', '>', $since)->orderByDesc('id')->first();
        if ($answer !== null && (($answer->data ?? [])['answer'] ?? null) === 'no') {
            return 'declined';
        }
        if (ScheduledInboxMessage::query()->where('conversation_id', $c->id)->whereIn('status', ['scheduled', 'sending'])->exists()) {
            return 'scheduled';
        }
        // Una automatización que ya le está haciendo seguimiento (lead de servicios, cotización o reactivación con IA).
        if (FlowRun::query()->where('contact_id', $contact->id)->whereIn('status', FlowRun::LIVE)
            ->whereIn('flow_id', Flow::query()->whereIn('template_key', ['service_lead', 'quote_followup', 'ai_reactivate'])->select('id'))->exists()) {
            return 'flow';
        }

        return null;
    }

    /**
     * @param  list<ConversationEvent>  $done
     * @return list<string>
     */
    private static function elsewhereTexts(array $done): array
    {
        $ids = [];
        foreach ($done as $event) {
            $id = PrefixedId::decode(Message::ID_PREFIX, (string) (($event->data ?? [])['message'] ?? ''));
            if ($id !== null && ! empty($event->data['elsewhere'])) {
                $ids[] = $id;
            }
        }
        $texts = [];
        foreach ($ids === [] ? [] : Message::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'payload']) as $m) {
            $payload = (array) $m->payload;
            $text = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
            if ($text !== '') {
                $texts[] = mb_substr($text, 0, 600);
            }
        }

        return $texts;
    }
}
