<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Listeners\ChatLeadListener;
use App\Domain\Workspaces\Models\Workspace;

/**
 * A quien se le manda una cotización, queda en el embudo (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): con el lead que ya tenía abierto o con uno
 * nuevo, a cargo de quien la mandó. Un borrador no crea nada, y mandarla no le pone valor al lead: eso lo hace aceptarla. Lo llama quien la manda
 * (`Send\QuoteMessenger`), cuando ya salió: que esto falle no deshace nada.
 *
 * Uno nuevo llegó por el canal del chat o, si no salió de un chat, por la cotización (`quote`): así su dinero cuenta como generado. El `origin_ref`
 * es la cotización y no el chat: con el del chat, el que ya se ganó ahí contaría como el de ahora.
 */
final class QuoteFunnel
{
    public static function sent(Workspace $ws, SalesQuote $quote): void
    {
        if ($quote->lead_id !== null || $quote->contact_id === null) {
            return;
        }
        $open = UpdateLeadBrief::openLead($quote->contact_id);
        $lead = $open !== null ? $open->id : self::create($ws, $quote);
        if ($lead !== null) {
            // También las otras que tiene abiertas esa persona.
            SalesQuote::query()->where('contact_id', $quote->contact_id)->whereNull('lead_id')->where('is_template', false)->whereIn('status', ['draft', ...SalesQuote::WAITING])->update(['lead_id' => $lead]);
        }
    }

    private static function create(Workspace $ws, SalesQuote $quote): ?string
    {
        if (! ContactRelationship::contactIsBusiness(Contact::query()->find($quote->contact_id))) {
            return null; // familia, equipo o proveedor: no es un posible cliente
        }
        $chat = $quote->conversation_id !== null ? Conversation::query()->find($quote->conversation_id) : null;
        $origin = $chat !== null ? ChatLeadListener::channelOf($chat) : null;
        $id = app(LeadIntake::class)->capture(new LeadIntakeInput(
            workspaceId: $ws->id, contactId: (string) $quote->contact_id, origin: $origin ?? 'quote', originRef: $quote->publicId(), service: $quote->title,
            source: ['channel' => $origin ?? 'manual'], ownerId: $quote->owner_id,
        ));
        if ($id !== null && $chat !== null) {
            $chat->forceFill(['lead_suggested_at' => null])->saveQuietly(); // ya no hace falta confirmarlo
        }

        return $id;
    }
}
