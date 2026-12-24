<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Listeners;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Events\InboundMessageReceived;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;

/**
 * Leads desde los chats de la bandeja (M18): una conversación de WhatsApp, Messenger, Instagram o el chat de la web
 * (0.76.0, origen `web_chat`) con intención de compra o de contratar un servicio (`purchase`) de un contacto sin lead abierto, si el plan incluye servicios.
 *
 * Desde el lote 0.4.2 (un familiar o un amigo no es un lead):
 * - solo con `purchase` y confianza de `MIN_CONFIDENCE` o más (`conversations.intent_confidence`, que deja
 *   `ClassifyInboundMessage` con el contexto de la conversación; la intención por palabras del webhook no trae confianza);
 * - nunca de un contacto marcado como no comercial (`ContactRelationship`: familia o amigos, equipo, proveedor);
 * - Leads → Ajustes, «Crear leads de los chats» (`lead_settings.chat_leads`): `auto` lo crea, `suggest` deja el chat en
 *   «Por confirmar» (`conversations.lead_suggested_at`; «Es lead» lo crea y «No es lead» marca la relación) y `off` no
 *   hace nada.
 *
 * Se escuchan dos momentos: el entrante, cuando la conversación ya traía la intención, y el guardado de la
 * conversación cuando la intención o su confianza cambian (la clasificación con IA llega después, en la cola `ai`).
 */
final class ChatLeadListener
{
    public const MIN_CONFIDENCE = 0.7;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly LeadIntake $intake,
        private readonly Entitlements $entitlements,
    ) {}

    public function inbound(InboundMessageReceived $event): void
    {
        if ($event->optedOutByKeyword || $event->conversationId === null) {
            return;
        }
        // Primero la intención del chat (0.42.0): sin una intención de compra no hace falta cargar el espacio de trabajo.
        $conversation = Conversation::query()->withoutGlobalScopes()->where('workspace_id', $event->workspaceId)->find($event->conversationId);
        if ($conversation === null || ! self::buying($conversation)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, fn () => $this->consider($workspace, $conversation));
    }

    public function conversationSaved(Conversation $conversation): void
    {
        if ($conversation->intent !== 'purchase' || ! ($conversation->wasChanged('intent') || $conversation->wasChanged('intent_confidence'))) {
            return;
        }
        $workspace = Workspace::query()->find($conversation->workspace_id);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, fn () => $this->consider($workspace, $conversation));
    }

    /**
     * El origen del lead que nace en esta conversación, o null si su canal no crea leads.
     *
     * @return 'whatsapp'|'messenger'|'instagram'|'web_chat'|'email'|null
     */
    public static function channelOf(Conversation $conversation): ?string
    {
        $channel = DB::table('channel_accounts')->where('workspace_id', $conversation->workspace_id)->where('id', $conversation->channel_account_id)->value('channel');

        return self::originFor(is_string($channel) ? $channel : null);
    }

    /** @return 'whatsapp'|'messenger'|'instagram'|'web_chat'|'email'|null */
    public static function originFor(?string $channel): ?string
    {
        return match ($channel) {
            'whatsapp' => 'whatsapp',
            'messenger' => 'messenger',
            'instagram' => 'instagram',
            'web' => 'web_chat',
            'email' => 'email',
            default => null,
        };
    }

    /** Crea el lead del chat (también lo usa «Es lead» de un chat por confirmar). Corre con el espacio de trabajo activo. */
    public function create(Workspace $workspace, Conversation $conversation): ?string
    {
        $channel = self::channelOf($conversation);
        if ($channel === null) {
            return null;
        }
        $conversation->forceFill(['lead_suggested_at' => null])->saveQuietly();

        return $this->intake->capture(new LeadIntakeInput(
            workspaceId: $workspace->id,
            contactId: $conversation->contact_id,
            origin: $channel,
            originRef: $conversation->id,
            source: ['channel' => $channel],
        ));
    }

    /**
     * Si este chat puede dar un lead y cómo (`auto` o `suggest`), o null: sin el módulo de servicios, con la opción
     * apagada, un canal que no conversa, un contacto que no es cliente o un lead abierto. Lo usa también la ficha que
     * se llena desde el chat (UpdateLeadBrief). Corre con el espacio de trabajo activo.
     *
     * @return 'auto'|'suggest'|null
     */
    public function chatLeadMode(Workspace $workspace, Conversation $conversation): ?string
    {
        if (! $this->entitlements->allows($workspace, 'services') || self::channelOf($conversation) === null) {
            return null;
        }
        $mode = LeadSettings::for($workspace->id)->chatLeads();
        if ($mode === 'off' || ! ContactRelationship::contactIsBusiness(Contact::query()->find($conversation->contact_id))) {
            return null;
        }
        if (Lead::query()->where('contact_id', $conversation->contact_id)->whereNull('won_at')->whereNull('lost_at')->exists()) {
            return null;
        }

        return $mode;
    }

    /** Deja el chat en «Por confirmar» en Leads (modo `suggest`). */
    public static function suggest(Conversation $conversation): void
    {
        if ($conversation->getAttribute('lead_suggested_at') === null) {
            $conversation->forceFill(['lead_suggested_at' => now()])->saveQuietly();
        }
    }

    private static function buying(Conversation $conversation): bool
    {
        return $conversation->intent === 'purchase' && (float) ($conversation->getAttribute('intent_confidence') ?? 0) >= self::MIN_CONFIDENCE;
    }

    private function consider(Workspace $workspace, Conversation $conversation): void
    {
        if (! self::buying($conversation)) {
            return;
        }
        match ($this->chatLeadMode($workspace, $conversation)) {
            'suggest' => self::suggest($conversation),
            'auto' => $this->create($workspace, $conversation),
            default => null,
        };
    }
}
