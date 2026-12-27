<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Sending;

use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Consent\Policy\PolicyRequest;
use App\Domain\Consent\Policy\SendPolicy;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Actions\DisconnectWhatsAppFromMeta;
use App\Domain\Messaging\Actions\ReconnectWhatsAppFromMeta;
use App\Domain\Messaging\Actions\RecoverMissedInbound;
use App\Domain\Messaging\Actions\RestrictWhatsAppAccount;
use App\Domain\Messaging\Calls\Actions\EndCall;
use App\Domain\Messaging\Calls\Actions\ReceiveCall;
use App\Domain\Messaging\Calls\Actions\RecordCallPermissionReply;
use App\Domain\Messaging\Calls\Actions\TrackOutboundCall;
use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Channels\Data\StatusUpdate;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSetup;
use App\Domain\Messaging\Coexistence\ImportBusinessAppHistory;
use App\Domain\Messaging\Coexistence\RecordBusinessAppEcho;
use App\Domain\Messaging\Email\Mailbox\MailCopies;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Inbound\InboundRetry;
use App\Domain\Messaging\Jobs\ImportBusinessAppHistoryJob;
use App\Domain\Messaging\Jobs\RefreshWaTemplateJob;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Jobs\SyncBusinessAppContactsJob;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\OtherAssistant\OtherAssistantSignals;
use App\Domain\Messaging\OtherAssistant\RecordOtherAssistant;
use App\Domain\Messaging\Support\AdFreeWindow;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Messaging\Support\HeldStatuses;
use App\Domain\Messaging\Support\MessageEvents;
use App\Domain\Messaging\Support\MetaMarketingLimit;
use App\Domain\Messaging\Support\MetaMarketingPreference;
use App\Domain\Messaging\Support\TwilioOptOut;
use App\Domain\Messaging\Support\WhatsAppNumberHealth;
use App\Domain\Messaging\Support\WhatsAppUserId;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Aplica lo que trae un webhook ya verificado (hub/CLAUDE.md §8): estados de
 * los mensajes (cada evento message.* una sola vez), rebotes y quejas a la
 * supresión, mensajes entrantes, estado de las plantillas y calidad del número y, en coexistencia de WhatsApp, lo
 * que el negocio escribe desde el celular, el historial, la libreta y la salida del número (lote 4, hub/CLAUDE.md §8),
 * y las bajas que avisa el proveedor (Imagina Whats; Postmark en el correo), y las llamadas de WhatsApp de un número
 * oficial (0.35.0). Desde la 0.87.0 también lo que hace otro asistente conectado al mismo número (`OtherAssistant`).
 * Los webhooks llegan sin espacio de trabajo: se busca por el ID del proveedor
 * y se trabaja dentro del contexto del mensaje o la cuenta.
 */
final class WebhookProcessor
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly MessageEvents $events,
        private readonly InboundHandler $inbound,
        private readonly UnsubscribeService $unsubscribe,
        private readonly SendPolicy $policy,
        private readonly RecordBusinessAppEcho $echoes,
        private readonly ImportBusinessAppHistory $history,
        private readonly DisconnectWhatsAppFromMeta $offboarding,
        private readonly ReconnectWhatsAppFromMeta $reconnection,
        private readonly ReceiveCall $receiveCall,
        private readonly EndCall $endCall,
        private readonly TrackOutboundCall $outboundCall,
        private readonly RecordCallPermissionReply $permissionReply,
        private readonly MetaMarketingPreference $preferences,
        private readonly TwilioOptOut $twilioOptOut,
        private readonly DriverRegistry $drivers,
        private readonly ChannelHealth $health,
        private readonly HoldMessage $hold,
        private readonly RestrictWhatsAppAccount $restrictions,
        private readonly RecordOtherAssistant $others,
        private readonly OtherAssistantSignals $otherAssistant,
    ) {}

    /** @param list<string> $providers proveedores de este webhook (para buscar la cuenta) */
    public function apply(WebhookBatch $batch, array $providers, ?ChannelAccount $account = null): void
    {
        foreach ($batch->statuses as $item) {
            // Un ID del proveedor no es único entre cuentas (0.42.0): con la cuenta que informa el estado (la de la ruta o
            // las que tienen el número del aviso), solo se tocan sus mensajes; un aviso de una cuenta que no está aquí
            // no toca nada.
            $accountIds = $account !== null ? [$account->id] : ($item['account'] !== null ? $this->accountIds($providers, $item['account']) : null);
            if ($accountIds === []) {
                continue;
            }
            $this->status($item['update'], $providers, $accountIds, standby: $item['standby'] ?? false);
        }
        // Lo que llega se guarda también con el número en pausa, con error o reconectando (0.75.0): ahí solo se frenan los
        // envíos y la IA. Un canal desconectado no recibe (`ChannelAccount::receives`).
        $again = false;
        foreach ($batch->inbound as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                $again = ! $this->receive($target, $item['message']) || $again;
            }
        }
        // Coexistencia (lote 4): lo que el negocio escribe desde el celular va en el momento; el historial y la
        // libreta de contactos, que pueden traer cientos de filas, van a la cola (cifrados).
        foreach ($batch->echoes as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                // Imagina Whats (0.8.1): solo a conversaciones que ya existen (sus flujos y goteos no abren chats). Igual con lo
                // que envía otra app conectada a la página o a la cuenta de Instagram (0.77.0).
                $this->echoes->handle($target, $item['message'], onlyExisting: $target->provider === ChannelAccount::IMAGINA_WHATS || $item['message']->otherApp);
            }
        }
        // Otro asistente conectado al número (0.87.0): lo que contestó y los chats que cambian de manos en Meta.
        foreach ($batch->otherReplies as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                $this->others->reply($target, $item['reply']);
            }
        }
        foreach ($batch->handovers as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                $this->others->handover($target, $item['handover']);
            }
        }
        foreach ($batch->history as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                ImportBusinessAppHistoryJob::dispatch($target->workspace_id, $target->id, [
                    'phase' => $item['phase'], 'chunk' => $item['chunk'], 'progress' => $item['progress'], 'declined' => $item['declined'], 'messages' => $item['messages'],
                ]);
            }
        }
        foreach ($batch->historyMedia as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                $this->history->media($target, $item['message']);
            }
        }
        foreach ($batch->contacts as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->receives()) {
                SyncBusinessAppContactsJob::dispatch($target->workspace_id, $target->id, $item['contacts']);
            }
        }
        // Llamadas de WhatsApp (0.35.0): solo números oficiales con las llamadas activadas y el interruptor de la
        // plataforma encendido (`CallingAccount::receives`); si no, el webhook no hace nada.
        foreach ($batch->calls as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->provider === 'meta_cloud' && CallingAccount::platformOn()) {
                $call = $item['call'];
                match (true) {
                    $call->event === 'terminate' => $this->endCall->handle($target, $call),
                    // Las que hace el negocio (0.36.0): la respuesta SDP y los avances.
                    $call->direction === 'out' => $this->outboundCall->handle($target, $call),
                    default => $this->receiveCall->handle($target, $call),
                };
            }
        }
        // El permiso para llamar (0.36.0): la persona lo dio, lo negó o Meta lo quitó.
        foreach ($batch->callPermissions as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null && $target->provider === 'meta_cloud' && CallingAccount::platformOn()) {
                $this->permissionReply->handle($target, $item['reply']);
            }
        }
        foreach ($batch->accountUpdates as $item) {
            match ($item['event']) {
                MetaCloudDriver::OFFBOARDED => $this->reconnection->offboarded($item['waba'], $item['at']),
                MetaCloudDriver::RECONNECTED => $this->reconnection->reconnected($item['waba'], $item['at']),
                RestrictWhatsAppAccount::RESTRICTION, RestrictWhatsAppAccount::VIOLATION, RestrictWhatsAppAccount::DISABLED => $this->restrictions->handle($item['waba'], $item['event'], $item['blocks'] ?? [], $item['ban'] ?? null, $item['at']),
                default => $this->offboarding->handle($item['waba'], $item['event'], $item['reason']),
            };
        }
        // La persona detuvo o reanudó el marketing de la empresa desde WhatsApp (Meta `user_preferences`, 0.45.0).
        foreach ($batch->preferences as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null) {
                $this->preferences->apply($target, $item['phone'], $item['user_id'], $item['value'], $item['at']);
            }
        }
        // La persona cambió su número o su BSUID de WhatsApp (0.69.9).
        foreach ($batch->userChanges as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            $workspace = $target !== null && $target->provider === 'meta_cloud' ? Workspace::query()->find($target->workspace_id) : null;
            if ($workspace !== null) {
                $this->current->run($workspace, fn () => WhatsAppUserId::changed($workspace, $item['old_phone'], $item['new_phone'], $item['old_user_id'], $item['user_id']));
            }
        }
        foreach ($batch->optOuts as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target !== null) {
                $this->optOut($target, $item['phone']);
            }
        }
        // Bajas de correo que avisa el proveedor (Postmark `SubscriptionChange`): solo con la cuenta de la ruta del aviso.
        foreach ($batch->emailOptOuts as $item) {
            if ($account !== null && $account->channel === Channel::Email) {
                $this->emailOptOut($account, $item['email'], $item['provider_message_id'], $providers);
            }
        }
        foreach ($batch->templates as $item) {
            $query = WaTemplate::withoutWorkspaceScope()->when($account !== null, fn ($q) => $q->where('channel_account_id', $account?->id));
            if ($item['meta_template_id'] !== null) {
                // La misma plantilla está en cada número de esa cuenta de Meta: se enteran todos (0.80.0).
                $templates = $query->where('meta_template_id', $item['meta_template_id'])->get();
            } else {
                // Sin el ID de Meta, el nombre y el idioma se repiten entre negocios (las plantillas de la biblioteca):
                // solo se aplica si es una sola (0.42.0).
                $matches = $item['name'] !== null ? $query->where('name', $item['name'])->where('language', (string) $item['language'])->limit(2)->get() : collect();
                $templates = $matches->count() === 1 ? $matches : collect();
            }
            foreach ($templates as $template) {
                // Estado, motivo, categoría y calidad solo si el aviso los trae (0.69.9): un `LOCKED` o un cambio de categoría
                // no tocan el estado; al desarchivarla se pregunta a Meta el estado al que volvió.
                $template->forceFill(array_filter([
                    'status' => $item['status'] ?? null,
                    'category' => $item['category'] ?? null,
                    'quality' => $item['quality'] ?? null,
                ], fn ($v) => $v !== null) + ($item['reason'] !== false ? ['rejected_reason' => $item['reason']] : []) + ['synced_at' => now()])->save();
                if ($item['refresh'] ?? false) {
                    RefreshWaTemplateJob::dispatch($template->workspace_id, $template->id);
                }
            }
        }
        foreach ($batch->quality as $item) {
            $target = $account ?? $this->account($providers, $item['account']);
            if ($target === null && isset($item['display_phone_number'])) {
                $digits = preg_replace('/\D/', '', (string) $item['display_phone_number']);
                $target = ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->get()
                    ->first(fn (ChannelAccount $a) => preg_replace('/\D/', '', (string) $a->identity) === $digits);
            }
            if ($target !== null) {
                WhatsAppNumberHealth::apply($target, $item['quality'], $item['tier']);
            }
        }
        // Lo demás del aviso ya quedó; el proveedor lo vuelve a mandar por el que faltó (0.84.0) y lo que entró no se repite.
        if ($again) {
            throw new InboundRetry('Un mensaje del aviso no entró.');
        }
    }

    /**
     * Un mensaje del aviso (0.84.0, auditoría C6): si falla se anota y no deja afuera a los que vienen con él. Devuelve false si el
     * proveedor tiene que volver a mandarlo.
     */
    private function receive(ChannelAccount $target, InboundMessage $message): bool
    {
        try {
            // Imagina Whats entrega lo atrasado cuando el celular vuelve a conectarse (0.77.0): lo viejo entra callado.
            $this->inbound->handle($target, $message, old: $target->provider === ChannelAccount::IMAGINA_WHATS && RecoverMissedInbound::isOld($message->at));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Baja en el proveedor (Imagina Whats `contact.unsubscribed`): se revoca el marketing de ese canal al contacto con
     * ese número, como una baja por palabra clave. Si el número no es de nadie, no hay nada que revocar.
     *
     * Imagina Whats avisa la baja a **todas** las conexiones de su espacio de trabajo, que pueden ser de negocios distintos
     * (0.75.0): si tiene más de un número, solo cuenta donde ya hablaron con esa persona por esta conexión. La baja escrita en
     * el chat llega además como mensaje, y esa se aplica siempre al negocio al que le escribió.
     */
    private function optOut(ChannelAccount $account, string $phone): void
    {
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $account, $phone): void {
            $bidx = BlindIndex::phone($workspace->id, $phone);
            $contact = Contact::query()->where('phone_bidx', $bidx)->whereNull('merged_into_id')->first();
            if ($contact === null) {
                $owner = ContactIdentity::query()->where('type', 'phone_hash')->where('value', $bidx)->value('contact_id');
                $contact = is_string($owner) ? Contact::query()->find($owner) : null;
            }
            if ($contact !== null && $account->provider === ChannelAccount::IMAGINA_WHATS
                && ! Message::query()->where('contact_id', $contact->id)->where('channel_account_id', $account->id)->exists()
                && ImaginaWhatsSetup::hasOtherNumbers($account)) {
                Log::notice('igr.imagina_whats.optout_other_business', ['account' => $account->id]);

                return;
            }
            if ($contact !== null) {
                $this->unsubscribe->unsubscribe($workspace, $contact->id, $account->channel->value, 'channel', 'provider', null, ['provider' => $account->provider]);
            }
        });
    }

    /**
     * Baja del correo en el proveedor (Postmark `SubscriptionChange` de la persona): se revoca el marketing por correo,
     * como la baja de un clic del hub (evidencia `via: provider`). Si el aviso trae el mensaje de esta cuenta, la baja es
     * de su contacto (y sale `message.unsubscribed` de ese mensaje, `via: link`); si no (o el contacto del mensaje ya tiene
     * otro correo), del contacto con esa dirección en el espacio de trabajo de la cuenta. Nada se suprime ni se concede: es
     * solo revocar, y una baja repetida no cambia nada ni repite el evento.
     *
     * @param  list<string>  $providers
     */
    private function emailOptOut(ChannelAccount $account, string $email, ?string $providerMessageId, array $providers): void
    {
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $workspace = Workspace::query()->find($account->workspace_id);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $account, $email, $providerMessageId, $providers): void {
            $bidx = BlindIndex::email($workspace->id, $email);
            $message = $providerMessageId !== null ? Message::query()->whereIn('provider', $providers)->where('channel_account_id', $account->id)
                ->where('provider_message_id', $providerMessageId)->where('direction', 'out')->first() : null;
            $contact = $message !== null && $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null;
            if ($contact === null || $contact->email_bidx === null || ! hash_equals((string) $contact->email_bidx, $bidx)) {
                $contact = null;
                $message = null;
            }
            $contact ??= Contact::query()->where('email_bidx', $bidx)->whereNull('merged_into_id')->first();
            if ($contact === null) {
                $owner = ContactIdentity::query()->where('type', 'email_hash')->where('value', $bidx)->value('contact_id');
                $contact = is_string($owner) ? Contact::query()->find($owner) : null;
            }
            if ($contact === null) {
                Log::info('igr.messaging.provider_unsubscribe_unknown', ['provider' => $account->provider, 'recipient' => Pii::mask($email)]);

                return;
            }
            $revoked = $this->unsubscribe->unsubscribe($workspace, $contact->id, 'email', 'channel', 'provider', null,
                ['provider' => $account->provider, 'message_id' => $message?->publicId()]);
            if ($revoked !== [] && $message !== null) {
                // Postmark no dice si fue su enlace del pie o el botón del buzón: las dos son el enlace de baja del mensaje.
                $this->events->emit($workspace, $message, 'message.unsubscribed', ['scope' => 'channel', 'via' => 'link']);
            }
        });
    }

    /** @param list<string> $providers */
    private function account(array $providers, ?string $externalId): ?ChannelAccount
    {
        return $externalId === null ? null : ChannelAccount::forWebhook($providers, $externalId);
    }

    /**
     * Las cuentas con ese ID del proveedor (el número de WhatsApp, la página…).
     *
     * @param  list<string>  $providers
     * @return list<string>
     */
    private function accountIds(array $providers, string $externalId): array
    {
        return array_values(array_map('strval', ChannelAccount::withoutWorkspaceScope()->whereIn('provider', $providers)->where('external_id', $externalId)->pluck('id')->all()));
    }

    /**
     * @param  list<string>  $providers
     * @param  list<string>|null  $accountIds  null = el proveedor no dice la cuenta (SES): el ID del mensaje es único
     * @param  bool  $standby  llegó en espera (0.87.0): si no es un mensaje nuestro, es de la otra herramienta y no se guarda
     */
    private function status(StatusUpdate $update, array $providers, ?array $accountIds, bool $standby = false): void
    {
        if ($update->providerMessageId === '') {
            return;
        }
        $message = $this->outbound($providers, $update->providerMessageId, $accountIds);
        if ($message === null && $standby) {
            return;
        }
        if ($message === null) {
            // El estado llegó antes que el ID del envío (0.69.9): se guarda unos minutos y se aplica cuando el envío lo
            // guarde. Si el envío lo guardó justo ahora, se aplica enseguida.
            HeldStatuses::hold($providers, $update, $accountIds);
            if ($this->outbound($providers, $update->providerMessageId, $accountIds) !== null) {
                $this->replayHeld($update->providerMessageId);
            }

            return;
        }
        // Lo escrito desde la app del celular (coexistencia) o por otro asistente no salió por la plataforma: sus estados no emiten eventos.
        if (in_array($message->source_type, OtherAssistant::ELSEWHERE, true)) {
            return;
        }
        $workspace = Workspace::query()->find($message->workspace_id);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $message, $update): void {
            $this->applyStatus($workspace, $message, $update);
            // Enviado, entregado, leído o fallido se ve en el chat en el momento (0.10.3).
            if ($message->wasChanged(['status', 'sent_at', 'delivered_at', 'read_at'])) {
                ChatPulse::delivery($message);
            }
        });
    }

    /**
     * Aplica los estados que llegaron antes que el ID del envío (0.69.9, `HeldStatuses`). Lo llama `SendMessageJob`
     * después de guardar `provider_message_id`.
     */
    public function replayHeld(string $providerMessageId): void
    {
        foreach (HeldStatuses::pull($providerMessageId) as $held) {
            $this->status($held['update'], $held['providers'], $held['accounts']);
        }
    }

    /**
     * @param  list<string>  $providers
     * @param  list<string>|null  $accountIds
     */
    private function outbound(array $providers, string $providerMessageId, ?array $accountIds): ?Message
    {
        return Message::withoutWorkspaceScope()->whereIn('provider', $providers)->where('provider_message_id', $providerMessageId)->where('direction', 'out')
            ->when($accountIds !== null, fn ($q) => $q->whereIn('channel_account_id', $accountIds ?? []))->first();
    }

    /**
     * El precio que dice Meta en el estado (0.69.9): un mensaje gratis (`free_customer_service`, o `free_entry_point` en
     * la ventana de un anuncio) cuesta 0 aunque el estimado al encolarlo dijera otra cosa. Y al revés (0.73.0): si cobró
     * uno que salió como gratis por un anuncio, se cuenta lo que vale y la ventana se cierra (`AdFreeWindow::charged`).
     */
    private function pricing(Workspace $workspace, Message $message, ?string $pricing): void
    {
        if ($pricing === 'regular' && ! empty(((array) $message->payload)['free_entry'])) {
            $account = ChannelAccount::query()->find($message->channel_account_id);
            $contact = Contact::query()->find($message->contact_id);
            $country = strtoupper((string) ($contact?->getAttribute('country') ?: $workspace->country ?: 'CO'));
            $payload = array_diff_key((array) $message->payload, ['free_entry' => true]);
            $message->forceFill(['cost_estimated' => $account !== null ? $this->drivers->for($account->provider)->estimateCost($account, $country, $message->billedAs()) : null,
                'payload' => ['pricing' => $pricing] + $payload])->save();
            AdFreeWindow::charged($message);

            return;
        }
        if ($pricing === null || ! str_starts_with($pricing, 'free_')) {
            return;
        }
        $payload = (array) ($message->payload ?? []);
        if (($payload['pricing'] ?? null) === $pricing && (float) $message->cost_estimated === 0.0) {
            return;
        }
        $payload['pricing'] = $pricing;
        $message->forceFill(['cost_estimated' => $message->cost_estimated !== null ? 0 : null, 'payload' => $payload])->save();
    }

    private function applyStatus(Workspace $workspace, Message $message, StatusUpdate $update): void
    {
        $at = $update->at;
        $this->pricing($workspace, $message, $update->pricing);
        if ($message->channel === Channel::Email && MailCopies::returned($workspace, $message, $update)) {
            return;
        }
        switch ($update->status) {
            case 'sent':
                if (in_array($message->status, ['queued', 'sending'], true)) {
                    $message->forceFill(['status' => 'sent', 'sent_at' => $message->sent_at ?? $at])->save();
                }
                break;
            case 'delivered':
                $first = $message->delivered_at === null;
                // El reporte llegó antes que la respuesta del envío (Infobip usa el ID del hub, `UsesOwnMessageId`; 0.69.9):
                // entregado también es enviado, y un reintento pendiente ya no sale porque el mensaje dejó `queued`.
                $unsent = in_array($message->status, ['queued', 'sending'], true);
                $message->forceFill(['delivered_at' => $message->delivered_at ?? $at, 'sent_at' => $message->sent_at ?? ($unsent ? $at : null),
                    'status' => $this->advance($message, 'delivered')])->save();
                if ($unsent) {
                    $this->events->emit($workspace, $message, 'message.sent', [], $at);
                }
                if ($first) {
                    $this->events->emit($workspace, $message, 'message.delivered', [], $at);
                    $this->health->delivered($message);
                    $this->otherAssistant->delivered($message);
                }
                break;
            case 'read':
                $first = $message->read_at === null;
                $undelivered = $message->delivered_at === null; // Meta a veces solo manda «leído»
                $message->forceFill(['read_at' => $message->read_at ?? $at, 'delivered_at' => $message->delivered_at ?? $at, 'status' => $this->advance($message, 'read')])->save();
                if ($first) {
                    $this->events->emit($workspace, $message, 'message.read', [], $at);
                }
                if ($undelivered) {
                    $this->otherAssistant->delivered($message);
                }
                break;
            case 'opened':
                // opened_at solo cuenta aperturas reales: las de Apple MPP no sirven para atribuir.
                $payload = $message->payload ?? [];
                $seen = $update->isMpp ? ! empty($payload['mpp_open']) : $message->opened_at !== null;
                if ($update->isMpp) {
                    $payload['mpp_open'] = true;
                    $message->forceFill(['payload' => $payload])->save();
                } elseif ($message->opened_at === null) {
                    $message->forceFill(['opened_at' => $at])->save();
                }
                if (! $seen) {
                    $this->events->emit($workspace, $message, 'message.opened', ['is_mpp' => $update->isMpp], $at);
                }
                break;
            case 'failed':
                if (! in_array($message->status, Message::FINAL, true)) {
                    if ($this->returned($workspace, $message, $update)) {
                        break;
                    }
                    if ($update->errorCode === OpenChatMessage::CLOSED && $message->delivered_at === null
                        && app(OpenChatMessage::class)->backToTemplate($message, ChannelAccount::query()->find($message->channel_account_id), accepted: true)) {
                        // Salió como mensaje del chat y el chat se cerró antes de que Meta lo entregara (0.94.0): sale como plantilla.
                        SendMessageJob::dispatch($workspace->id, $message->id)->onQueue(SendMessageJob::queueFor($message->channel->value, $message->source_type, $message->kind));
                        break;
                    }
                    $message->forceFill(['status' => 'failed', 'failed_reason' => $update->error, 'error_code' => $update->errorCode])->save();
                    $this->releaseFrequency($workspace, $message);
                    $this->events->emit($workspace, $message, 'message.failed', ['reason' => $update->error !== null ? mb_substr($update->error, 0, 500) : null, 'error_code' => $update->errorCode], $at);
                    if ($update->blocked !== null) {
                        // Su proveedor ya no le entrega nada a esa dirección (0.80.0): no se intenta en la próxima campaña.
                        $this->suppress($workspace, $message, $update, $update->blocked);
                    }
                    $this->otherAssistant->rejected($message, $update->errorCode);
                    if (MetaMarketingLimit::matches($update->errorCode)) {
                        // Tope de Meta por persona: no se reintenta; el próximo marketing a esa persona espera y, si pasa
                        // con varias en el día, se avisa al dueño (0.45.0).
                        MetaMarketingLimit::record($workspace, $message);
                    }
                    if (TwilioOptOut::applies($message, $update->errorCode)) {
                        // La persona respondió STOP al número de Twilio (21610): se revoca su marketing por SMS (0.69.9).
                        $this->twilioOptOut->apply($workspace, $message);
                    }
                    if ($update->errorCode === MetaMarketingPreference::ERROR_CODE && $message->contact_id !== null) {
                        // La persona detuvo el marketing de esta empresa desde WhatsApp: se revoca solo el marketing
                        // de WhatsApp (los avisos transaccionales siguen), como el `stop` de `user_preferences`, así
                        // un `resume` lo devuelve. Sin evento extra: ya salió message.failed.
                        $contact = Contact::query()->find($message->contact_id);
                        if ($contact !== null) {
                            $account = $message->channel_account_id !== null ? ChannelAccount::withoutWorkspaceScope()->find($message->channel_account_id) : null;
                            $this->preferences->stop($workspace, $contact, $account, CarbonImmutable::now(), 'error_131050', true);
                        }
                    }
                }
                break;
            case 'bounced':
                // Una vez por mensaje (0.67.0, auditoría C8): los proveedores entregan «al menos una vez» y un aviso
                // repetido ya no duplica el evento ni las métricas de rebote.
                if ($message->status === 'bounced') {
                    break;
                }
                $message->forceFill(['status' => 'bounced', 'failed_reason' => $update->error, 'error_code' => $update->errorCode,
                    'payload' => ['bounce' => $update->bounceType] + (array) $message->payload])->save();
                $this->events->emit($workspace, $message, 'message.bounced', ['bounce_type' => $update->bounceType, 'reason' => $update->error !== null ? mb_substr($update->error, 0, 500) : null], $at);
                if ($update->bounceType === 'hard') {
                    $this->suppress($workspace, $message, $update, 'bounce');
                }
                break;
            case 'complained':
                // También una vez por mensaje: la queja queda marcada en el mensaje (`payload.complained_at`).
                $payload = (array) ($message->payload ?? []);
                if (isset($payload['complained_at'])) {
                    break;
                }
                $payload['complained_at'] = $at->toIso8601String();
                $message->forceFill(['payload' => $payload])->save();
                $this->events->emit($workspace, $message, 'message.complained', [], $at);
                $this->suppress($workspace, $message, $update, 'complaint');
                if ($message->contact_id !== null) {
                    $this->unsubscribe->unsubscribe($workspace, $message->contact_id, 'email', 'channel', 'complaint', $message);
                }
                break;
        }
    }

    /**
     * El proveedor recibió el mensaje y avisó después que no salió por la cuenta (0.77.0): Meta sin método de pago (131042),
     * restringida (131031, 368)… Se anota en la salud del canal y, en WhatsApp oficial, el mensaje vuelve a esperar en vez de
     * perderse: ese envío ya no va a salir. Los demás proveedores contestarían el reintento con el mismo mensaje. Devuelve si
     * quedó esperando.
     */
    private function returned(Workspace $workspace, Message $message, StatusUpdate $update): bool
    {
        $fault = $message->channel_account_id !== null ? ChannelFault::fromCode((string) $message->provider, $update->errorCode) : null;
        $account = $fault !== null ? ChannelAccount::query()->find($message->channel_account_id) : null;
        if ($account !== null && $fault !== null) {
            $this->health->failed($account, $fault);
        }
        if ($message->provider !== 'meta_cloud' || $message->delivered_at !== null) {
            return false;
        }
        $held = $account !== null
            ? $this->hold->handle($workspace, $message, $account, PolicyDecision::CHANNEL_PROBLEM, error: $update->error, code: $update->errorCode, rejected: true)
            : app(HoldCampaign::class)->byTemplate($workspace, $message, $update->errorCode);
        if ($held) {
            $message->forceFill(['provider_message_id' => null, 'sent_at' => null, 'payload' => ['sent_before' => true] + ($message->payload ?? [])]
                + ($account === null ? ['status' => 'deferred', 'deferred_until' => null, 'policy_reason' => PolicyDecision::CAMPAIGN_PAUSED, 'failed_reason' => $update->error, 'error_code' => $update->errorCode] : []))->save();
        }

        return $held;
    }

    /** Estado más avanzado entre el actual y el nuevo (un webhook tardío no retrocede). */
    private function advance(Message $message, string $status): string
    {
        if (in_array($message->status, Message::FINAL, true)) {
            return $message->status;
        }

        return (Message::PROGRESS[$status] ?? 0) > (Message::PROGRESS[$message->status] ?? 0) ? $status : $message->status;
    }

    /**
     * Suprime al contacto del mensaje (0.67.0, auditoría C9): antes se suprimía la dirección que decía el aviso, y con la
     * credencial de un proveedor se podía suprimir cualquier correo del negocio. Ahora el índice ciego es el del contacto;
     * la dirección del aviso solo cuenta para confirmar que es la suya (si es otra, el contacto cambió de correo después
     * del envío y no se suprime nada). Un mensaje sin contacto no suprime a nadie.
     */
    private function suppress(Workspace $workspace, Message $message, StatusUpdate $update, string $reason): void
    {
        $contact = $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null;
        if ($contact === null) {
            return;
        }
        $email = $message->channel->value === 'email';
        $bidx = match (true) {
            $email => $contact->email_bidx,
            $message->channel->value === 'whatsapp' => WhatsAppUserId::addressBidx($workspace->id, $contact),
            default => $contact->phone_bidx,
        };
        if ($email && $update->recipient !== null && filter_var($update->recipient, FILTER_VALIDATE_EMAIL) !== false
            && $bidx !== null && ! hash_equals((string) $bidx, BlindIndex::email($workspace->id, $update->recipient))) {
            Log::info('igr.messaging.suppression_skipped', ['reason' => $reason, 'recipient' => Pii::mask($update->recipient)]);

            return;
        }
        if ($bidx !== null) {
            Suppression::add($workspace->id, $message->channel->value, (string) $bidx, $reason);
            Log::info('igr.messaging.suppressed', ['reason' => $reason, 'recipient' => Pii::mask((string) $update->recipient)]);
        }
    }

    private function releaseFrequency(Workspace $workspace, Message $message): void
    {
        $contact = $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null;
        $this->policy->release(
            new PolicyRequest($workspace, $contact, $message->channel, $message->kind, $message->source_type),
            $message->quotaAt(),
        );
    }
}
