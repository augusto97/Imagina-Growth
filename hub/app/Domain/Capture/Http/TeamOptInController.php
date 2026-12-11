<?php

declare(strict_types=1);

namespace App\Domain\Capture\Http;

use App\Domain\Capture\Actions\AskWhatsAppOptIn;
use App\Domain\Capture\Support\TeamOptIn;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Pedir permiso» de promociones por WhatsApp (0.33.0, K12) desde el perfil (`contacts/{id}/whatsapp-optin`: el chat
 * de WhatsApp más reciente que la persona del equipo puede ver) y desde la bandeja
 * (`inbox/conversations/{id}/whatsapp-optin`). `GET` dice si se ofrece (`TeamOptIn::state`); `POST` la envía. Piden
 * usar la bandeja y ver el chat.
 */
final class TeamOptInController extends Controller
{
    public function __construct(
        private readonly InboxQuery $inbox,
        private readonly InboxAccess $access,
    ) {}

    public function contactState(Request $request, string $contact): JsonResponse
    {
        [$person, $conversation] = $this->fromContact($request, $contact);

        return response()->json($this->present($person, $conversation));
    }

    public function contactAsk(Request $request, string $contact, AskWhatsAppOptIn $ask): JsonResponse
    {
        [$person, $conversation] = $this->fromContact($request, $contact);

        return $this->ask($request, $person, $conversation, $ask);
    }

    public function conversationState(Request $request, string $conversation): JsonResponse
    {
        [$person, $chat] = $this->fromConversation($request, $conversation);

        return response()->json($this->present($person, $chat));
    }

    public function conversationAsk(Request $request, string $conversation, AskWhatsAppOptIn $ask): JsonResponse
    {
        [$person, $chat] = $this->fromConversation($request, $conversation);

        return $this->ask($request, $person, $chat, $ask);
    }

    private function ask(Request $request, Contact $contact, ?Conversation $conversation, AskWhatsAppOptIn $ask): JsonResponse
    {
        if ($conversation === null) {
            return response()->json(['state' => 'no_whatsapp', 'message' => __('Esta persona no tiene un chat de WhatsApp que puedas ver.')], 409);
        }
        $result = $ask->handle(app(CurrentWorkspace::class)->get(), $contact, $conversation, InboxAccess::userId($request));
        if ($result['status'] === 'unavailable') {
            return response()->json(['state' => $result['state'], 'message' => __('Ya no se puede pedir el permiso en este chat.')], 409);
        }
        if (! in_array($result['status'], ['queued', 'duplicate'], true)) {
            return response()->json(['state' => $result['state'], 'status' => $result['status'], 'reason' => $result['reason'], 'message' => __('No se pudo enviar la pregunta.')], 422);
        }

        return response()->json(['status' => $result['status'], 'message_id' => $result['message_id']] + $this->present($contact, $conversation));
    }

    /** @return array{state: string, asked_at: string|null, conversation: string|null} */
    private function present(Contact $contact, ?Conversation $conversation): array
    {
        return TeamOptIn::state($contact, $conversation) + ['conversation' => $conversation?->publicId()];
    }

    /** @return array{0: Contact, 1: Conversation|null} */
    private function fromContact(Request $request, string $publicId): array
    {
        Gate::authorize('ws.useInbox');
        $contact = ContactAccess::find($publicId);
        $whatsapp = ChannelAccount::query()->where('channel', Channel::WhatsApp->value)->select('id');
        $conversation = $this->inbox->visible(Conversation::query(), InboxAccess::userId($request), InboxAccess::seesAll())
            ->where('contact_id', $contact->id)->whereIn('channel_account_id', $whatsapp)
            ->orderByDesc('last_inbound_at')->first();

        return [$contact, $conversation];
    }

    /** @return array{0: Contact, 1: Conversation|null} */
    private function fromConversation(Request $request, string $publicId): array
    {
        $conversation = $this->access->find($request, $publicId);
        $contact = Contact::query()->find($conversation->contact_id) ?? abort(404);
        $account = ChannelAccount::query()->find($conversation->channel_account_id);

        return [$contact, $account?->channel === Channel::WhatsApp ? $conversation : null];
    }
}
