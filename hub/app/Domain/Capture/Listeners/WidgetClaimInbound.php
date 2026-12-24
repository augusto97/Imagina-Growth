<?php

declare(strict_types=1);

namespace App\Domain\Capture\Listeners;

use App\Domain\Capture\Models\WidgetWaClaim;
use App\Domain\Capture\Support\WhatsAppOptIn;
use App\Domain\Capture\Support\WidgetClaimCode;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Onsite\Actions\SubmitWidget;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Recíbelo por WhatsApp» (0.30.0, revisión de módulos W3; modulos.md M12): cuando llega un mensaje con «(ref: W…)» de
 * un toque registrado (`widget_wa_claims`), el hub le entrega el cupón (o gira la ruleta) en el chat:
 *
 * - El mismo cupón, premio y registro del formulario (`SubmitWidget::viaWhatsApp`, uno por persona; quien ya lo tenía
 *   lo recibe otra vez), con la captura `via = whatsapp` para los resultados del widget, el navegador unido al contacto,
 *   el origen del contacto si no tenía y, en un negocio de servicios, el lead de origen `whatsapp` con la fuente del
 *   widget.
 * - UN mensaje de servicio dentro de la ventana que la persona acaba de abrir: el cupón y, si no tiene consentimiento
 *   de marketing por WhatsApp, la pregunta con los botones «Sí, quiero» y «No, gracias» y el texto legal vigente
 *   (`WhatsAppOptIn`; numeradas en un WhatsApp no oficial). Sin consentimiento recibe igual su cupón, pero no marketing:
 *   el mensaje prellenado nunca es consentimiento (cumplimiento.md §3.1).
 * - El «Sí, quiero» (`igr_optin:y:c{id}`, solo de la misma persona) registra el consentimiento con su prueba.
 *
 * El agente de IA no contesta ese mensaje ni los botones (`SalesAgent::onInbound`). Corre en la cola `default`, fuera
 * del webhook; un reintento no duplica nada (las respuestas llevan la clave del entrante). Si el toque aún no llegó
 * (el navegador avisa sin esperar) se reintenta dos veces; si el sitio no pudo crear el cupón, se reintenta y al final
 * se le dice que escriba otra vez.
 */
final class WidgetClaimInbound implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'default';

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly SubmitWidget $submit,
        private readonly MessageDispatcher $dispatcher,
        private readonly WhatsAppOptIn $optIn,
        private readonly LeadIntake $leads,
        private readonly WorkspaceFeatures $features,
    ) {}

    /** Solo un botón de permiso o un «(ref: W…)» por WhatsApp le sirven (0.42.0): con cualquier otro mensaje no se encola. */
    public function shouldQueue(InboundMessageReceived $event): bool
    {
        return ! $event->optedOutByKeyword && $event->mayBe(ref: true, whatsapp: true);
    }

    public function handle(InboundMessageReceived $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $message = Message::query()->find($event->messageId);
            if ($message === null || $message->direction !== 'in' || $message->channel !== Channel::WhatsApp) {
                return;
            }
            $payload = (array) $message->payload;
            $button = $payload['button_payload'] ?? null;
            if (is_string($button) && preg_match('/^'.preg_quote(WhatsAppOptIn::PREFIX, '/').'([yn]):c(\d{1,18})$/', $button, $m) === 1) {
                $this->answer($workspace, $event, $message, $button, $m[1] === 'y', (int) $m[2]);

                return;
            }
            $code = WidgetClaimCode::in(is_string($payload['text'] ?? null) ? $payload['text'] : null);
            // Con otro asistente en el chat (0.87.0) el cupón no le llegaría: el toque queda para cuando vuelva a escribir aquí.
            if ($code === null || OtherAssistant::waiting($message)) {
                return;
            }
            $claim = WidgetWaClaim::query()->where('code', $code)->first();
            if ($claim === null) {
                // El navegador avisa del toque sin esperar: puede llegar después del mensaje.
                if ($this->attempts() < $this->tries) {
                    $this->release(15);
                }

                return;
            }
            $this->deliver($workspace, $event, $message, $claim);
        });
    }

    private function deliver(Workspace $workspace, InboundMessageReceived $event, Message $message, WidgetWaClaim $claim): void
    {
        $contact = Contact::query()->find($event->contactId);
        if ($contact === null) {
            return;
        }
        $widget = OnsiteWidget::query()->find($claim->widget_id);
        $site = Site::query()->find($claim->site_id);
        if ($widget === null || $site === null || ! $widget->isLive()) {
            $this->reply($workspace, $event, $message, ['text' => __('¡Hola! Esta promoción ya terminó. Si quieres, cuéntanos en qué te ayudamos.')]);
            $this->mark($claim, $contact, $message, ['status' => 'expired']);

            return;
        }
        $at = CarbonImmutable::instance($message->created_at ?? now());
        $wasKnown = $contact->created_at !== null && $contact->created_at->lessThan($claim->created_at);
        try {
            $result = $this->submit->viaWhatsApp($site, $widget, $contact, $claim->variant, $claim->anonymous_id, $claim->referral_code, $wasKnown);
        } catch (Throwable $e) {
            report($e);
            $result = ['status' => 'failed', 'coupon' => null, 'text' => ''];
        }
        if ($result['status'] === 'failed') {
            if ($this->attempts() < $this->tries) {
                $this->release(60);

                return;
            }
            $this->reply($workspace, $event, $message, ['text' => __('¡Hola! No pudimos generar tu cupón en este momento. Escríbenos otra vez el mismo mensaje en unos minutos y te lo enviamos.')]);
            $this->mark($claim, $contact, $message, ['status' => 'failed']);

            return;
        }
        $this->link($workspace, $contact, $claim);
        if ($contact->getAttribute('first_source') === null) {
            $contact->forceFill(['first_source' => array_filter(['channel' => 'whatsapp', 'via' => 'widget', 'widget' => $widget->publicId(),
                'page' => $this->path($claim->page_url), 'at' => $at->toIso8601String()])])->save();
        }
        if ($result['status'] === 'delivered') {
            $this->lead($workspace, $site, $widget, $contact, $claim, $message);
        }

        // El cupón y, sin consentimiento, la pregunta de novedades en el mismo mensaje (en dos si no caben en el cuerpo de
        // un mensaje con botones: el texto legal nunca se recorta).
        $asks = ! WhatsAppOptIn::settled($contact->id);
        if (! $asks) {
            $sent = $this->reply($workspace, $event, $message, ['text' => $result['text']]);
        } else {
            $account = ChannelAccount::query()->find($message->channel_account_id);
            $question = $this->optIn->question($workspace, $account, 'c'.$claim->id);
            if (mb_strlen($result['text']."\n\n".$question['interactive']['body']['text']) <= WhatsAppInteractive::BUTTONS_BODY) {
                $sent = $this->reply($workspace, $event, $message, $this->optIn->question($workspace, $account, 'c'.$claim->id, $result['text']));
            } else {
                $this->reply($workspace, $event, $message, ['text' => $result['text']]);
                $sent = $this->reply($workspace, $event, $message, $question, 'wclaim-ask:');
            }
        }
        $this->mark($claim, $contact, $message, array_filter([
            // Lo primero que pasó: un segundo mensaje con el mismo código no lo cambia.
            'status' => $claim->status === 'delivered' ? 'delivered' : $result['status'],
            'coupon_id' => $result['coupon']?->id,
            'consent_asked_at' => $asks && $sent ? now() : null,
        ]));
    }

    /** El toque a «Sí, quiero» o «No, gracias» de la pregunta que acompañó el cupón. */
    private function answer(Workspace $workspace, InboundMessageReceived $event, Message $message, string $payload, bool $yes, int $claimId): void
    {
        $claim = WidgetWaClaim::query()->find($claimId);
        // Solo vale el toque de la misma persona a la que se le preguntó (o del contacto en el que se fusionó).
        $merged = $claim?->contact_id !== null ? Contact::query()->find($claim->contact_id)?->getAttribute('merged_into_id') : null;
        if ($claim === null || $claim->consent_asked_at === null || ! in_array($event->contactId, array_filter([$claim->contact_id, is_string($merged) ? $merged : null]), true)) {
            return;
        }
        if (! $yes) {
            $this->reply($workspace, $event, $message, ['text' => WhatsAppOptIn::declinedText()], 'wclaim-optin-answer:');

            return;
        }
        $widget = OnsiteWidget::query()->find($claim->widget_id);
        $at = $this->optIn->grant($workspace, $event->contactId, $message, $payload, ['prompt' => 'widget_whatsapp', 'widget_id' => $widget?->publicId()]);
        $claim->forceFill(['consent_granted_at' => $at])->save();
        $this->reply($workspace, $event, $message, ['text' => WhatsAppOptIn::acceptedText()], 'wclaim-optin-answer:');
    }

    /** El navegador que tocó el botón queda unido a la persona (si no era de otra), para la atribución de lo que compre. */
    private function link(Workspace $workspace, Contact $contact, WidgetWaClaim $claim): void
    {
        $anon = (string) $claim->anonymous_id;
        if ($anon === '' || ContactIdentity::query()->where('type', 'anonymous_id')->where('value', $anon)->exists()) {
            return;
        }
        ContactIdentity::query()->insertOrIgnore([
            'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
            'type' => 'anonymous_id', 'value' => $anon, 'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    /** En un negocio de servicios, o en una tienda que vende conversando (0.95.0), el lead (como el formulario del widget), con la fuente del widget y la página. */
    private function lead(Workspace $workspace, Site $site, OnsiteWidget $widget, Contact $contact, WidgetWaClaim $claim, Message $message): void
    {
        $features = $this->features->for($workspace);
        if (WorkspaceFeatures::salesType($features['business_type'], $features['capabilities']['orders']) !== 'services') {
            return;
        }
        $query = [];
        parse_str((string) parse_url((string) $claim->page_url, PHP_URL_QUERY), $query);
        $utm = fn (string $k): ?string => is_string($query['utm_'.$k] ?? null) && $query['utm_'.$k] !== '' ? mb_substr($query['utm_'.$k], 0, 120) : null;
        try {
            $this->leads->capture(new LeadIntakeInput(
                workspaceId: $workspace->id, contactId: $contact->id, origin: 'whatsapp', originRef: 'wc:'.$claim->id,
                source: array_filter(['channel' => 'whatsapp', 'utm_source' => $utm('source'), 'utm_medium' => $utm('medium'), 'utm_campaign' => $utm('campaign'),
                    'page' => $this->path($claim->page_url), 'widget' => $widget->publicId(), 'via' => 'widget']),
                siteId: $site->id,
                message: trim((string) preg_replace('/\(?\bref:\s*[A-Za-z0-9]{4,12}\)?/i', '', (string) (((array) $message->payload)['text'] ?? ''))) ?: null,
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function path(?string $url): ?string
    {
        $path = $url !== null ? parse_url($url, PHP_URL_PATH) : null;

        return is_string($path) && $path !== '' ? mb_substr($path, 0, 300) : null;
    }

    /** @param  array<string, mixed>  $changes */
    private function mark(WidgetWaClaim $claim, Contact $contact, Message $message, array $changes): void
    {
        $claim->forceFill($changes + [
            'contact_id' => $claim->contact_id ?? $contact->id,
            'message_id' => $claim->message_id ?? $message->id,
            'claimed_at' => $claim->claimed_at ?? now(),
        ])->save();
    }

    /** @param  array{text: string, interactive?: array<string, mixed>}  $reply */
    private function reply(Workspace $workspace, InboundMessageReceived $event, Message $inbound, array $reply, string $prefix = 'wclaim:'): bool
    {
        $conversation = $event->conversationId !== null ? Conversation::query()->find($event->conversationId) : null;
        $result = $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $event->contactId, channel: Channel::WhatsApp, kind: MessageKind::Service, sourceType: 'inbox',
            sourceId: $conversation?->id, context: array_filter(['text' => $reply['text'], 'interactive' => $reply['interactive'] ?? null]),
            idempotencyKey: $prefix.$inbound->id, channelAccountId: $conversation->channel_account_id ?? $inbound->channel_account_id,
        ));
        if ($conversation !== null && $result->sent() && $result->messageId !== null) {
            Message::query()->whereKey($result->messageId)->update(['conversation_id' => $conversation->id]);
            $conversation->forceFill(['last_outbound_at' => now()])->save();
        }

        return $result->sent();
    }
}
