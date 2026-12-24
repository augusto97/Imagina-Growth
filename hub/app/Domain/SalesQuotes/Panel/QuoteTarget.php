<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Support\ChargeByChat;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Models\Lead;
use Illuminate\Http\Request;

/**
 * Para quién es la cotización y desde dónde se hace (0.92.0): el chat, el lead o el perfil. Con los permisos de cada uno. Desde el lead o el
 * perfil se queda con el chat de esa persona que quien la hace puede abrir: por ahí sale y ahí se avisa cuando la abra.
 */
final readonly class QuoteTarget
{
    /** @param 'inbox'|'lead'|'contact' $via */
    private function __construct(public Contact $contact, public ?Conversation $chat, public ?Lead $lead, public string $via) {}

    /** De `chat`, `lead` o `contact` (su código). */
    public static function from(Request $request): self
    {
        $data = $request->validate([
            'chat' => ['nullable', 'string', 'max:40'],
            'lead' => ['nullable', 'string', 'max:40'],
            'contact' => ['required_without_all:chat,lead', 'nullable', 'string', 'max:40'],
        ], ['contact' => __('Elige para quién es la cotización.')]);
        if (isset($data['chat'])) {
            $chat = app(InboxAccess::class)->find($request, $data['chat']);

            return new self(Contact::query()->find($chat->contact_id) ?? abort(404), $chat, null, 'inbox');
        }
        $lead = isset($data['lead']) ? Lead::findByPublicId($data['lead']) : null;
        if (isset($data['lead'])) {
            abort_if($lead === null || ! LeadController::canOpen($lead, QuoteAccess::userId()), 404);
            $contact = Contact::query()->find($lead->contact_id) ?? abort(404);
        } else {
            $contact = ContactAccess::find((string) $data['contact']);
        }

        return new self($contact, app(ChargeByChat::class)->visibleChat($contact), $lead, $lead !== null ? 'lead' : 'contact');
    }
}
