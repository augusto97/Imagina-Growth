<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Sending;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Support\PlatformSending;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Consent\Support\DeferralLog;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Email\Mailbox\MailFiles;
use App\Domain\Messaging\Email\Mailbox\MailLetter;
use App\Domain\Messaging\Email\Mailbox\MailReply;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Forms\Support\TemplateForms;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Push\PushPayload;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\ContactLinkToken;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\LinkRewriter;
use App\Domain\Messaging\Support\MessageEvents;
use App\Domain\Messaging\Support\NumberedOptions;
use App\Domain\Messaging\Support\SecretText;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Messaging\Support\SmsText;
use App\Domain\Messaging\Support\SocialIdentity;
use App\Domain\Messaging\Support\WaTemplateText;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Messaging\Support\WhatsAppUserId;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Contracts\TemplateRenderer;
use App\Domain\Templates\Data\RenderContext;
use App\Domain\Templates\Data\RenderedMessage;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * El camino de todo envío (hub/CLAUDE.md §8): cuenta del canal → SendPolicy
 * (con reserva de frecuencia) → plantilla → enlaces rastreados → `messages` →
 * cola `messages:{canal}`. Un aplazamiento o una negación no crean mensaje; la
 * misma clave de idempotencia nunca envía dos veces.
 */
final class DefaultMessageDispatcher implements MessageDispatcher
{
    /** Lo que la IA contesta sola en un correo (0.96.0) lo dice, como piden las normas del correo: así otra máquina no lo contesta. */
    private const AUTOMATIC = ['Auto-Submitted' => 'auto-replied', 'X-Auto-Response-Suppress' => 'All'];

    /** El SMS no cabe en las partes que permite su plantilla, ni sin tildes. */
    public const SMS_TOO_LONG = 'sms_too_long';

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly SendPolicy $policy,
        private readonly DriverRegistry $drivers,
        private readonly MessageEvents $events,
    ) {}

    public function dispatch(OutboundMessage $message): DispatchResult
    {
        $workspace = $this->current->get();
        if ($workspace->id !== $message->workspaceId) {
            throw new InvalidArgumentException('El mensaje es de otro espacio de trabajo que el contexto actual.');
        }
        if ($message->idempotencyKey !== null) {
            $existing = Message::query()->where('idempotency_key', $message->idempotencyKey)->value('id');
            if (is_string($existing)) {
                return DispatchResult::duplicate($existing);
            }
        }
        // Cuenta suspendida por facturación (M21): solo se frena el marketing; el servicio y lo transaccional siguen.
        if ($message->kind->isCommercial() && ! app(Entitlements::class)->allows($workspace, 'marketing_sends')) {
            return DispatchResult::denied('billing_suspended');
        }
        $now = CarbonImmutable::now();
        if ($message->notBefore !== null && $message->notBefore->greaterThan($now)) {
            return DispatchResult::deferred($message->notBefore, 'not_before');
        }

        $contact = $message->contactId !== null ? Contact::query()->find($message->contactId) : null;
        if ($message->contactId !== null && $contact === null) {
            return DispatchResult::denied(PolicyDecision::NO_ADDRESS);
        }
        // Aviso del navegador (0.57.0) a una suscripción que no existe en este espacio de trabajo: no hay a quién.
        if ($message->channel === Channel::Push && ShopperPush::find($workspace->id, $message->to) === null) {
            return DispatchResult::denied(PolicyDecision::PUSH_NOT_SUBSCRIBED);
        }
        // Una plantilla de WhatsApp sin un número elegido sale por el del último chat con la persona, si allá está aprobada (0.77.0).
        $sender = $message->channel === Channel::WhatsApp && $message->templateId !== null ? new WhatsAppSender($workspace->id) : null;
        $account = match (true) {
            $message->channelAccountId !== null => ChannelAccount::query()->find($message->channelAccountId),
            $message->channel === Channel::Push => $this->pushAccount($workspace, $message->to),
            $sender !== null => $sender->pick($contact?->id, (string) $message->templateId, $message->kind->isCommercial(), $message->sourceType),
            default => ChannelAccount::defaultFor($message->channel),
        };
        // Responder un correo (0.96.0): la dirección que lo recibió no envía. Sale por el correo del negocio, en el hilo de esa persona.
        $reply = null;
        if ($account?->isMailbox() === true && $message->channel === Channel::Email && $contact !== null) {
            $chat = $this->policy->check(new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->sourceType, $account, $now, $message->isTest));
            if (! $chat->allowed()) {
                return DispatchResult::denied((string) $chat->reason);
            }
            $quoted = $message->context['reply_to'] ?? null;
            $letter = is_array($message->context['letter'] ?? null) ? $message->context['letter'] : [];
            $reply = MailReply::for($workspace, $account, $contact, $message->chatId(),
                is_array($quoted) && is_string($quoted['id'] ?? null) ? PrefixedId::decode(Message::ID_PREFIX, $quoted['id']) : null,
                ['text' => (string) ($message->context['text'] ?? ''), 'cc' => $letter['cc'] ?? null, 'signed_by' => is_string($letter['signed_by'] ?? null) ? $letter['signed_by'] : null]);
            $account = $reply?->sender;
        }
        // Correo transaccional o de utilidad sin un correo del negocio conectado: sale por el correo de la plataforma con
        // el nombre del negocio (lote 0.4.0, docs/avisos.md §3). Nunca marketing.
        if ($account === null && $message->channelAccountId === null && PlatformMail::covers($workspace, $message->channel, $message->kind)) {
            $account = PlatformMail::account($workspace);
        }
        if ($account === null || $account->channel !== $message->channel) {
            return DispatchResult::denied(PolicyDecision::CHANNEL_UNAVAILABLE);
        }
        // El correo por la cuenta de SES de la plataforma solo con un plan que lo incluya (S3).
        if ($account->provider === 'ses' && ! PlatformSending::emailAllowed($workspace)) {
            return DispatchResult::denied(PlatformSending::DENIED);
        }
        // Nunca por un número en cuya cuenta de Meta no existe esa plantilla: Meta rechaza cada envío (0.77.0).
        if ($sender !== null && $sender->elsewhere($account, (string) $message->templateId)) {
            return DispatchResult::denied(PolicyDecision::TEMPLATE_OTHER_NUMBER);
        }
        $to = $reply !== null ? $reply->to : $this->recipient($message, $contact, $workspace, $account);
        if ($to === null) {
            return DispatchResult::denied(PolicyDecision::NO_ADDRESS);
        }

        // El aviso del navegador (0.57.0) sale solo con título y texto.
        if ($message->channel === Channel::Push && self::pushContent($message->context['push'] ?? null) === null) {
            return DispatchResult::denied('template_error');
        }

        $request = new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->sourceType, $account, $now, $message->isTest, $message->to !== null, $message->humanAgent, $to, $message->flowId);
        // Lo comercial ya cumple más que un recordatorio de pago (0.93.0).
        $decision = $message->reminder && ! $message->kind->isCommercial() ? $this->policy->reminder($request, answering: true) : $this->policy->checkAndReserve($request);
        if ($decision->deferred()) {
            if (! $message->isTest) {
                DeferralLog::record($workspace, $decision->reason, $now);
            }

            return DispatchResult::deferred($decision->until ?? $now->addHour(), (string) $decision->reason);
        }
        if ($decision->denied()) {
            return DispatchResult::denied((string) $decision->reason);
        }

        // Con la hora del clic si esperó unos segundos por si lo deshacían (0.88.0): su lugar en el chat es antes de lo que llegó después.
        $id = strtoupper($message->writtenAt !== null ? Ulid::generate($message->writtenAt) : (string) Str::ulid());
        $publicId = Message::ID_PREFIX.'_'.$id;
        try {
            [$rendered, $composed] = $this->render($workspace, $message, $contact, $account, $publicId, $reply !== null);
        } catch (Throwable $e) {
            // La plantilla no se pudo renderizar: el cupo de frecuencia vuelve al contacto.
            $this->policy->release($request, $now);
            report($e);

            return DispatchResult::denied('template_error', $e instanceof TemplateRenderException ? $e->getMessage() : null);
        }
        try {
            $model = DB::transaction(function () use ($workspace, $message, $contact, $account, $reply, $rendered, $composed, $to, $id, $publicId, $now): Message {
                $links = new LinkRewriter($workspace->id, $id, $contact?->id);
                $marketing = $message->kind->isCommercial() && ! $message->isTest;
                $caps = $this->drivers->capabilitiesOf($account);
                $payload = [
                    'to' => $to,
                    'subject' => $reply !== null ? $reply->subject : $rendered->subject,
                    'preheader' => $rendered->preheader,
                    'html' => $links->html($marketing && $message->channel === Channel::Email ? $this->complianceFooter($workspace, $rendered->html, $contact, $publicId) : $rendered->html),
                    // Lo que se escribe en un chat ya viene partido a la medida del canal: un enlace que crece no lo pasa del tope (0.85.0).
                    'text' => $message->sourceType === 'inbox' && $message->templateId === null
                        ? $links->textWithin($rendered->text, isset($message->context['media']) && $caps->maxCaption > 0 ? $caps->maxCaption : $caps->maxText, $caps->textBytes) : $links->text($rendered->text),
                    'wa' => $rendered->waTemplateName !== null ? [
                        'name' => $rendered->waTemplateName,
                        'language' => $rendered->waLanguage ?? 'es',
                        'components' => $contact === null || $message->isTest ? $links->waComponents($rendered->waComponents)
                            : TemplateForms::attach($links->waComponents($rendered->waComponents), $account, $rendered->waTemplateName, $rendered->waLanguage ?? 'es', $contact->id, $id),
                    ] : null,
                    'headers' => $marketing && $message->channel === Channel::Email && $contact !== null ? [
                        'List-Unsubscribe' => '<'.ContactLinkToken::unsubscribeUrl($workspace->id, $contact->id, 'email', $publicId).'>',
                        'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                    ] : (($message->context['letter']['auto'] ?? false) === true ? self::AUTOMATIC : []),
                    'test' => $message->isTest,
                    'attempts' => 0,
                ] + ($message->reminder ? ['reminder' => true] : []) + ($message->writtenAt !== null ? ['clicked_at' => $message->writtenAt->toIso8601String()] : [])
                    + ($message->secret !== null ? ['secret' => true] : []) + ($reply !== null ? ['mail' => $reply->mail] + ($reply->cc !== [] ? ['cc' => $reply->cc] : []) + MailFiles::sending($workspace->id, $message->context['letter'] ?? null) : [])
                    // «Con el chat abierto, como mensaje del chat» (0.94.0): lo decide `OpenChatMessage` cuando ya va a salir.
                    + ($message->chatWhenOpen && $rendered->waTemplateName !== null && $caps->official && $contact !== null && ! $message->isTest ? ['chat_when_open' => true] : []);
                // El aviso del navegador (0.57.0): título, texto, el enlace rastreado como cualquier otro, la imagen del producto,
                // cuánto vale (`ttl`) y su tema. El driver arma lo que va cifrado (`PushPayload`).
                $push = $message->channel === Channel::Push ? self::pushContent($message->context['push'] ?? null) : null;
                if ($push !== null) {
                    $push['url'] = $push['url'] !== null ? trim((string) $links->text($push['url'])) : null;
                    $payload['push'] = $push;
                    $payload['text'] = $push['body'];
                }
                // Botones o lista (mensaje de servicio, dentro de la ventana): de verdad si el proveedor los muestra
                // (WhatsApp oficial); si no (no oficial, Messenger, Instagram), numerados en el texto, y la respuesta
                // escrita vuelve como si los hubiera tocado (NumberedOptions, InboundHandler).
                $interactive = $message->templateId === null && WhatsAppInteractive::valid($message->context['interactive'] ?? null) ? (array) $message->context['interactive'] : null;
                if ($interactive !== null) {
                    $type = (string) ($interactive['type'] ?? '');
                    // «¿Te podemos llamar?» (0.36.0) solo existe en la API oficial; por otro proveedor sale el texto.
                    $official = $message->channel === Channel::WhatsApp && $caps->official;
                    // Formulario y carrusel (0.52.0): solo donde el proveedor los tiene; si no, sale el texto del
                    // contexto (el resumen del formulario o los productos con su enlace).
                    if (in_array($type, [WhatsAppInteractive::FLOW, WhatsAppInteractive::CAROUSEL], true)) {
                        if ($message->channel === Channel::WhatsApp && ($type === WhatsAppInteractive::FLOW ? $caps->forms : $caps->carousel)) {
                            $payload['interactive'] = $type === WhatsAppInteractive::CAROUSEL ? self::trackedCards($interactive, $links) : $interactive;
                        }
                    } elseif ($type === WhatsAppInteractive::LINK) {
                        // Un botón que abre un enlace (0.92.0): solo en WhatsApp oficial. Los demás mandan el texto del contexto, que lo lleva escrito.
                        if ($official && $caps->buttons) {
                            $url = (string) $interactive['action']['parameters']['url'];
                            $interactive['action']['parameters']['url'] = trim($links->text($url) ?? $url);
                            $payload['interactive'] = $interactive;
                        }
                    } elseif ($message->channel === Channel::WhatsApp && $caps->buttons && ($type !== 'list' || $caps->lists) && ($type !== WhatsAppInteractive::CALL_PERMISSION || $official)) {
                        $payload['interactive'] = $interactive;
                    } elseif (($options = NumberedOptions::fromInteractive($interactive)) !== []) {
                        $payload['text'] = $links->text(NumberedOptions::text((string) ($interactive['body']['text'] ?? ''), $options));
                        $payload['options'] = $options;
                    }
                }
                // Plantilla de WhatsApp compuesta como texto (no oficial): sus respuestas rápidas numeradas y el
                // archivo del encabezado aparte si el proveedor lo manda; si no, se anota qué no salió.
                if ($composed !== null) {
                    if ($composed['options'] !== []) {
                        $payload['options'] = $composed['options'];
                    }
                    $media = $composed['media'];
                    if ($media !== null && $caps->sends($media['type']) && self::sendableMedia($media)) {
                        $payload['media'] = $media;
                    } elseif ($media !== null) {
                        $composed['dropped'][] = 'header_media';
                    }
                    if ($composed['dropped'] !== []) {
                        $payload['degraded'] = array_values(array_unique($composed['dropped']));
                    }
                }
                // Un archivo que manda el equipo desde la bandeja (0.9.0): va con el texto como pie si el proveedor lo
                // manda; si no, no sale (quien envía ya lo comprobó con las capacidades del canal).
                $file = $message->templateId === null && is_array($message->context['media'] ?? null) ? (array) $message->context['media'] : null;
                if ($file !== null && is_string($file['type'] ?? null) && is_string($file['url'] ?? null) && $caps->sends($file['type'])
                    && self::sendableMedia(['type' => $file['type'], 'url' => $file['url']])) {
                    $payload['media'] = ['type' => $file['type'], 'url' => $file['url']] + (is_string($file['filename'] ?? null) ? ['filename' => mb_substr($file['filename'], 0, 120)] : [])
                        // Una nota de voz grabada en la bandeja (0.37.0): WhatsApp oficial la muestra como nota de voz.
                        + ($file['type'] === 'audio' && ($file['voice'] ?? false) === true ? ['voice' => true] : []);
                }
                // La ubicación del local (0.32.0, C6): sale como ubicación solo si el proveedor la manda; si no, sale el texto
                // (con el enlace de mapas, `QuickReplyContent::locationText`).
                $place = $message->templateId === null ? SharedContent::location($message->context['location'] ?? null) : null;
                if ($place !== null && $caps->location) {
                    $payload['location'] = $place;
                }
                // «Responder a este mensaje» (0.27.0): `context.reply_to` = {id, provider_id}. Se guarda el mensaje citado (la
                // bandeja lo pinta arriba de la burbuja) y su ID del proveedor (`context_id`, el mismo campo que guardan
                // los entrantes); el job lo pasa como `OutgoingMessage::replyTo` y solo Meta Cloud e Imagina Whats lo usan.
                $quote = $message->templateId === null && ($reply === null || $reply->older) && is_array($message->context['reply_to'] ?? null) ? (array) $message->context['reply_to'] : null;
                if ($quote !== null && is_string($quote['id'] ?? null) && $quote['id'] !== '') {
                    $payload['reply_to'] = mb_substr($quote['id'], 0, 40);
                    if (is_string($quote['provider_id'] ?? null) && $quote['provider_id'] !== '') {
                        $payload['context_id'] = mb_substr($quote['provider_id'], 0, 191);
                    }
                }
                // Messenger e Instagram (0.69.9) fuera de las 24 h: SendPolicy ya comprobó que lo escribe una persona y que no
                // pasaron 7 días.
                if (ConversationWindow::allowsHumanAgent($message->channel) && $message->humanAgent && $contact !== null
                    && ConversationWindow::forContact($workspace->id, $contact->id, $account, $now) === ConversationWindow::HUMAN_AGENT) {
                    $payload['messaging_tag'] = ConversationWindow::HUMAN_AGENT_TAG;
                }
                // SMS: se mide el texto que de verdad sale (con los enlaces ya acortados). Si no cabe, sin tildes; si
                // tampoco, no sale (ni cortado ni partido en más mensajes de los permitidos).
                $parts = 1;
                if ($message->channel === Channel::Sms) {
                    $sending = SmsText::forSending((string) $payload['text'], $this->smsAllowsMultipart($workspace, $message));
                    if ($sending === null) {
                        throw new SmsTooLong;
                    }
                    $payload['text'] = $sending['text'];
                    $payload['sms_parts'] = $parts = $sending['segments'];
                    if ($sending['transliterated']) {
                        $payload['sms_transliterated'] = true;
                    }
                }
                $country = strtoupper((string) ($contact?->getAttribute('country') ?: $workspace->country ?: 'CO'));
                // Ventana gratis de un anuncio de clic a WhatsApp (0.45.0): Meta no cobra; tampoco cuenta para los 1.000
                // mensajes de servicio gratis del mes.
                if ($contact !== null && AdFreeWindow::appliesTo($account) && AdFreeWindow::covers(Conversation::query()
                    ->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->whereNotNull('ad_entry_at')->first(), $now)) {
                    $cost = 0.0;
                    $payload['free_entry'] = true;
                } else {
                    $cost = $this->drivers->for($account->provider)->estimateCost($account, $country, $message->kind);
                    // El precio de Twilio es por parte.
                    $cost = $cost !== null ? $cost * $parts : null;
                }

                $model = new Message;
                $model->forceFill([
                    'id' => $id,
                    'workspace_id' => $workspace->id,
                    'contact_id' => $contact?->id,
                    'channel_account_id' => $account->id,
                    // La cuenta que envía no dice de qué chat es: queda anotado desde el principio (0.96.0).
                    'conversation_id' => $reply?->chat->id,
                    'channel' => $message->channel,
                    'provider' => $account->provider,
                    'direction' => 'out',
                    'kind' => $message->kind,
                    'source_type' => $message->sourceType,
                    'source_id' => $message->sourceId,
                    'flow_id' => $message->flowId,
                    'campaign_id' => $message->campaignId,
                    'template_id' => $message->templateId,
                    'idempotency_key' => $message->idempotencyKey,
                    'status' => 'queued',
                    'cost_estimated' => $cost,
                    'cost_currency' => $cost !== null ? 'USD' : null,
                    'payload' => $payload,
                    'queued_at' => $message->writtenAt ?? $now,
                ] + ($message->writtenAt !== null ? ['created_at' => $message->writtenAt, 'quota_at' => $now] : []))->save();

                return $model;
            });
        } catch (SmsTooLong) {
            $this->policy->release($request, $now);

            return DispatchResult::denied(self::SMS_TOO_LONG);
        } catch (UniqueConstraintViolationException) {
            // Otro proceso envió la misma clave al mismo tiempo: gana el primero.
            $this->policy->release($request, $now);
            $existing = Message::query()->where('idempotency_key', (string) $message->idempotencyKey)->value('id');

            return is_string($existing) ? DispatchResult::duplicate($existing) : DispatchResult::denied('duplicate');
        } catch (Throwable $e) {
            $this->policy->release($request, $now);

            throw $e;
        }

        if ($message->secret !== null) {
            SecretText::seal($workspace->id, $model->id, $message->secret, $message->secretSeconds); // en `messages` queda tapado (0.90.0)
        }
        SendMessageJob::dispatch($workspace->id, $model->id)->onQueue(SendMessageJob::queueFor($message->channel->value, $message->sourceType, $message->kind))->afterCommit();
        $this->events->emit($workspace, $model, 'message.queued');

        return DispatchResult::queued($model->id);
    }

    /**
     * Si el SMS puede salir en 2 partes: lo dice su plantilla (`sms_allow_multipart`, solo el dueño lo cambia); un SMS
     * sin plantilla (avisos del sistema), solo si quien lo manda lo pide en `context.sms_allow_multipart`.
     */
    private function smsAllowsMultipart(Workspace $workspace, OutboundMessage $message): bool
    {
        if ($message->templateId === null) {
            return ($message->context['sms_allow_multipart'] ?? false) === true;
        }
        $id = PrefixedId::decode(Template::ID_PREFIX, $message->templateId) ?? $message->templateId;

        return (bool) Template::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereKey($id)->value('sms_allow_multipart');
    }

    /**
     * Destino: el explícito (avisos y modo prueba), el correo o teléfono del contacto, o su PSID/IGSID en la página. En
     * el chat de la web (0.21.0) es la conversación del contacto con el sitio: el navegador la recoge al consultar.
     */
    private function recipient(OutboundMessage $message, ?Contact $contact, Workspace $workspace, ChannelAccount $account): ?string
    {
        // Aviso del navegador (0.57.0): la suscripción (`sps_…`) del sitio de la cuenta; si está activa lo dice SendPolicy.
        if ($message->channel === Channel::Push) {
            $sub = ShopperPush::find($workspace->id, $message->to);

            return $sub !== null && $sub->site_id === $account->external_id ? $sub->publicId() : null;
        }
        if ($message->channel === Channel::Web) {
            $id = $contact !== null ? Conversation::query()->where('channel_account_id', $account->id)->where('contact_id', $contact->id)->value('id') : null;

            return is_string($id) ? $id : null;
        }
        if ($message->channel->isSocial()) {
            $to = $message->to ?? ($contact !== null ? SocialIdentity::recipientFor($account, $contact->id) : null);

            return is_string($to) && preg_match('/^\d{3,64}$/', $to) === 1 ? $to : null;
        }
        $raw = $message->to ?? ($message->channel === Channel::Email ? $contact?->email : $contact?->phone);
        if ($message->channel === Channel::Email) {
            return is_string($raw) && filter_var(trim($raw), FILTER_VALIDATE_EMAIL) !== false ? trim($raw) : null;
        }
        $e164 = is_string($raw) && trim($raw) !== '' ? Phone::toE164($raw, strtoupper((string) ($contact?->getAttribute('country') ?: $workspace->country ?: 'CO'))) : null;
        // Quien escribió con nombre de usuario de WhatsApp y sin número visible (0.69.9): su BSUID, solo por un número oficial.
        if ($e164 === null && $message->to === null && $contact !== null && $message->channel === Channel::WhatsApp && $account->provider === 'meta_cloud') {
            return WhatsAppUserId::of($contact->id);
        }

        return $e164;
    }

    /** La cuenta de los avisos del navegador del sitio de la suscripción (0.57.0), o null. */
    private function pushAccount(Workspace $workspace, ?string $to): ?ChannelAccount
    {
        $sub = ShopperPush::find($workspace->id, $to);
        $site = $sub !== null ? Site::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereKey($sub->site_id)->first() : null;

        return $site !== null ? ShopperPushAccounts::for($site) : null;
    }

    /**
     * `context.push` de un aviso del navegador ya renderizado: título (60) y texto (140) sin etiquetas, enlace http(s),
     * imagen https, `ttl` y tema; null si falta el título o el texto.
     *
     * @return array{title: string, body: string, url: string|null, image: string|null, ttl: int, topic: string|null}|null
     */
    private static function pushContent(mixed $push): ?array
    {
        if (! is_array($push)) {
            return null;
        }
        $title = PushPayload::clip(is_string($push['title'] ?? null) ? $push['title'] : '', PushPayload::TITLE_MAX);
        $body = PushPayload::clip(is_string($push['body'] ?? null) ? $push['body'] : '', PushPayload::BODY_MAX);
        if ($title === '' || $body === '') {
            return null;
        }
        $url = is_string($push['url'] ?? null) && preg_match('#^https?://#i', $push['url']) === 1 && strlen($push['url']) <= 2000 ? $push['url'] : null;
        $image = is_string($push['image'] ?? null) && str_starts_with(strtolower($push['image']), 'https://') && strlen($push['image']) <= 2000 ? $push['image'] : null;

        return [
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'image' => $image,
            'ttl' => is_int($push['ttl'] ?? null) ? max(60, min(2419200, $push['ttl'])) : ShopperPush::DEFAULT_TTL,
            'topic' => PushPayload::topic($push['topic'] ?? null),
        ];
    }

    /**
     * @return array{0: RenderedMessage, 1: array{options: list<array{n: int, id: string, title: string}>, media: array{type: string, url: string}|null, dropped: list<string>}|null}
     */
    private function render(Workspace $workspace, OutboundMessage $message, ?Contact $contact, ChannelAccount $account, string $publicId, bool $letter = false): array
    {
        $links = $contact !== null ? [
            'baja' => ContactLinkToken::unsubscribeUrl($workspace->id, $contact->id, $message->channel->value, $publicId),
            'preferencias' => ContactLinkToken::preferencesUrl($workspace->id, $contact->id, $message->channel->value, $publicId),
        ] : [];
        if ($message->templateId === null) {
            // Avisos del sistema y respuestas libres: el contenido llega en el contexto.
            $text = isset($message->context['text']) ? (string) $message->context['text'] : null;
            $html = isset($message->context['html']) ? (string) $message->context['html'] : ($text !== null && $message->channel === Channel::Email ? ($letter ? MailLetter::body($text) : nl2br(e($text))) : null);
            // La plantilla de autenticación del número (0.90.0, `CheckTemplate`): Meta pone el texto y aquí solo va el código, así que
            // no tiene una plantilla de la app detrás.
            $wa = $message->kind === MessageKind::Authentication && $message->channel === Channel::WhatsApp && is_array($message->context['wa_template'] ?? null) ? $message->context['wa_template'] : null;

            return [new RenderedMessage(
                subject: isset($message->context['subject']) ? (string) $message->context['subject'] : null, html: $html, text: $text,
                waTemplateName: $wa !== null ? (string) ($wa['name'] ?? '') : null, waLanguage: $wa !== null ? (string) ($wa['language'] ?? 'es') : null,
                waComponents: $wa !== null ? array_values((array) ($wa['components'] ?? [])) : [],
            ), null];
        }
        $vars = $message->context;
        $vars['enlaces'] = array_merge((array) ($vars['enlaces'] ?? []), $links);
        $rendered = app(TemplateRenderer::class)->render($message->templateId, new RenderContext($workspace, $contact, $vars, $account, $message->withoutCoupon));

        // Un proveedor sin plantillas de Meta (Zender, Imagina Whats): la plantilla se compone como texto con sus
        // parámetros, los botones de enlace escritos y las respuestas rápidas numeradas (WaTemplateText).
        if (! $this->drivers->capabilitiesOf($account)->templates && $rendered->text === null && $rendered->waTemplateName !== null) {
            $tpl = WaTemplate::query()->where('name', $rendered->waTemplateName)->where('language', $rendered->waLanguage ?? 'es')->first()
                ?? throw new InvalidArgumentException('La plantilla de WhatsApp no está en este espacio de trabajo.');
            $composed = WaTemplateText::degrade($tpl, $rendered->waComponents);

            return [new RenderedMessage(text: $composed['text']), ['options' => $composed['options'], 'media' => $composed['media'], 'dropped' => $composed['dropped']]];
        }

        return [$rendered, null];
    }

    /**
     * El enlace de cada tarjeta del carrusel, rastreado como los del texto (clics y atribución del pedido).
     *
     * @param  array<string, mixed>  $interactive
     * @return array<string, mixed>
     */
    private static function trackedCards(array $interactive, LinkRewriter $links): array
    {
        foreach ((array) ($interactive['action']['cards'] ?? []) as $i => $card) {
            $url = $card['action']['parameters']['url'] ?? null;
            if (is_string($url) && $url !== '') {
                $interactive['action']['cards'][$i]['action']['parameters']['url'] = trim($links->text($url) ?? $url);
            }
        }

        return $interactive;
    }

    /**
     * Un archivo que el proveedor puede bajar: HTTPS público y, si es documento, un PDF (Imagina Whats solo manda PDF).
     *
     * @param  array{type: string, url: string}  $media
     */
    private static function sendableMedia(array $media): bool
    {
        if (! str_starts_with(strtolower($media['url']), 'https://')) {
            return false;
        }

        return $media['type'] !== 'document' || str_ends_with(strtolower((string) parse_url($media['url'], PHP_URL_PATH)), '.pdf');
    }

    /**
     * Pie obligatorio del correo de marketing (cumplimiento.md §8): quién envía,
     * dirección de contacto, por qué lo recibe y la baja. Si la plantilla ya trae
     * el enlace de baja, no se duplica.
     */
    private function complianceFooter(Workspace $workspace, ?string $html, ?Contact $contact, string $publicId): ?string
    {
        if ($html === null || $contact === null || str_contains($html, ContactLinkToken::base().'/u/')) {
            return $html;
        }
        $unsubscribe = ContactLinkToken::unsubscribeUrl($workspace->id, $contact->id, 'email', $publicId);
        $preferences = ContactLinkToken::preferencesUrl($workspace->id, $contact->id, 'email', $publicId);
        $address = $workspace->setting('business_address');
        $footer = '<div style="margin:24px auto 0;max-width:600px;padding:16px;font:12px/1.5 Arial,sans-serif;color:#6b7280;text-align:center">'
            .e(__('Recibes este correo porque aceptaste recibir novedades de :name.', ['name' => $workspace->name]))
            .(is_string($address) && $address !== '' ? '<br>'.e($address) : '')
            .'<br><a href="'.e($unsubscribe).'" style="color:#6b7280">'.e(__('Darme de baja')).'</a> · '
            .'<a href="'.e($preferences).'" style="color:#6b7280">'.e(__('Elegir qué recibir')).'</a></div>';

        return str_contains($html, '</body>') ? str_replace('</body>', $footer.'</body>', $html) : $html.$footer;
    }
}
