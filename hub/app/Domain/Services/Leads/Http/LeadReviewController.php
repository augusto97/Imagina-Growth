<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Contacts\Actions\SetContactRelationship;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Services\Leads\Actions\DismissLead;
use App\Domain\Services\Leads\Listeners\ChatLeadListener;
use App\Domain\Services\Leads\Models\Lead;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Revisar lo que sale de los chats (lote 0.4.2, M18):
 * - **Por confirmar**: chats que parecen de un cliente con «Crear leads de los chats» en «sugerir»
 *   (`conversations.lead_suggested_at`): «Es lead» lo crea (y marca al contacto como cliente), «No es lead» marca la
 *   relación (familia o amigos, equipo, proveedor).
 * - **Leads que podrían no serlo**: leads abiertos de origen chat con señales débiles (la conversación no tiene una
 *   intención de compra clara, el contacto vino de la libreta de WhatsApp Business sin compras, o ya se leyó como charla
 *   personal), de contactos sin marcar; «No es lead» los saca del embudo sin contarlos como perdidos y marca la relación,
 *   y «Sí es lead» marca al contacto como cliente (`PUT contacts/{id}/relationship`) y lo quita de la revisión.
 * - `POST leads/{lead}/not-a-lead`: lo mismo desde la ficha del lead.
 *
 * Quién ve qué (0.42.0): sin `ws.viewAllContacts`, solo los chats que esa persona ve en la bandeja
 * (`InboxQuery::visible`) y sus propios leads (`LeadController::canOpen`); un chat fuera de su vista es 404.
 */
final class LeadReviewController
{
    private const CHAT_ORIGINS = ['whatsapp', 'messenger', 'instagram', 'web_chat', 'email'];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly SetContactRelationship $relationship,
        private readonly DismissLead $dismiss,
        private readonly ChatLeadListener $chatLeads,
        private readonly InboxQuery $inbox,
    ) {}

    /** GET leads/review */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $userId = (string) $request->user()?->getAuthIdentifier();
        $suggested = $this->chats($userId)->whereNotNull('lead_suggested_at')
            ->where(fn ($q) => ContactRelationship::onlyBusiness($q))
            ->whereNotIn('contact_id', Lead::query()->whereNull('won_at')->whereNull('lost_at')->select('contact_id'))
            ->orderByDesc('lead_suggested_at')->limit(50)->get();
        $weak = $this->weakLeads($userId);
        $contacts = Contact::query()->whereIn('id', $suggested->pluck('contact_id')->merge($weak->pluck('contact_id'))->unique()->values())->get()->keyBy('id');
        $channels = DB::table('channel_accounts')->where('workspace_id', $this->current->id())->pluck('channel', 'id');
        $previews = $this->previews(array_values(array_map('strval', $suggested->modelKeys())));

        return response()->json([
            'suggested' => $suggested->map(fn (Conversation $c) => [
                'conversation_id' => $c->publicId(),
                'contact' => self::contact($contacts->get($c->contact_id), $channels[$c->channel_account_id] ?? null),
                'channel' => ChatLeadListener::originFor($channels[$c->channel_account_id] ?? null),
                'confidence' => $c->getAttribute('intent_confidence') !== null ? (float) $c->getAttribute('intent_confidence') : null,
                'preview' => $previews[$c->id] ?? null,
                'suggested_at' => $c->getAttribute('lead_suggested_at')?->toIso8601String(),
            ])->values()->all(),
            'weak' => $weak->map(fn (array $w) => [
                'lead_id' => $w['lead']->publicId(),
                'contact' => self::contact($contacts->get($w['contact_id']), $w['lead']->origin),
                'origin' => $w['lead']->origin,
                'reasons' => $w['reasons'],
                'created_at' => $w['lead']->created_at?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    /** POST leads/review/confirm {conversation_id} — «Es lead»: lo crea y marca al contacto como cliente. */
    public function confirm(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['conversation_id' => ['required', 'string', 'max:40']]);
        $userId = (string) $request->user()?->getAuthIdentifier();
        $conversation = $this->chat($userId, (string) $data['conversation_id']) ?? abort(404);
        $contact = Contact::query()->find($conversation->contact_id) ?? abort(404);
        $this->relationship->handle($contact, ContactRelationship::CUSTOMER, $userId);
        $leadId = $this->chatLeads->create($this->current->get(), $conversation);
        abort_if($leadId === null, 422, __('De este chat no se puede crear un lead.'));

        return response()->json(['lead_id' => PrefixedId::encode(Lead::ID_PREFIX, $leadId)], 201);
    }

    /**
     * POST leads/review/dismiss {relationship: personal|team|supplier, conversation_ids?: [], lead_ids?: []} — «No es
     * lead» en lote: marca la relación de esos contactos (sus leads abiertos salen del embudo, sus chats por confirmar
     * se quitan).
     */
    public function dismiss(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'relationship' => ['required', Rule::in(ContactRelationship::keysWithout('business'))],
            'conversation_ids' => ['nullable', 'array', 'max:200'],
            'conversation_ids.*' => ['string', 'max:40'],
            'lead_ids' => ['nullable', 'array', 'max:200'],
            'lead_ids.*' => ['string', 'max:40'],
        ]);
        $contactIds = collect();
        foreach ((array) ($data['conversation_ids'] ?? []) as $id) {
            $contactIds->push($this->chat((string) $request->user()?->getAuthIdentifier(), (string) $id)?->contact_id);
        }
        foreach ((array) ($data['lead_ids'] ?? []) as $id) {
            $lead = Lead::findByPublicId((string) $id);
            if ($lead !== null && LeadController::canOpen($lead, (string) $request->user()?->getAuthIdentifier())) {
                $contactIds->push($lead->contact_id);
            }
        }
        $dismissed = 0;
        $contacts = Contact::query()->whereIn('id', $contactIds->filter()->unique()->values())->get();
        foreach ($contacts as $contact) {
            $dismissed += $this->relationship->handle($contact, (string) $data['relationship'], (string) $request->user()?->getAuthIdentifier())['dismissed_leads'];
        }

        return response()->json(['contacts' => $contacts->count(), 'dismissed_leads' => $dismissed]);
    }

    /**
     * POST leads/{lead}/not-a-lead {relationship?: personal|team|supplier|null} — desde la ficha del lead: con una
     * relación, la marca (y salen todos sus leads abiertos); sin ella, solo saca este lead del embudo.
     */
    public function notALead(Request $request, string $lead): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['relationship' => ['nullable', Rule::in(ContactRelationship::keysWithout('business'))]]);
        $model = Lead::findByPublicId($lead) ?? abort(404);
        $userId = (string) $request->user()?->getAuthIdentifier();
        abort_unless(LeadController::canOpen($model, $userId), 404);
        $relationship = $data['relationship'] ?? null;
        if ($relationship !== null) {
            $contact = Contact::query()->find($model->contact_id) ?? abort(404);
            $result = $this->relationship->handle($contact, $relationship, $userId);

            return response()->json(['dismissed_leads' => $result['dismissed_leads'], 'relationship' => $relationship]);
        }
        $this->dismiss->handle($model, 'not_a_lead', $userId);

        return response()->json(['dismissed_leads' => 1, 'relationship' => null]);
    }

    /**
     * Los chats que esta persona ve (`InboxQuery::visible`, como la bandeja).
     *
     * @return Builder<Conversation>
     */
    private function chats(string $userId): Builder
    {
        return $this->inbox->visible(Conversation::query(), $userId, Gate::allows('ws.viewAllContacts'));
    }

    /** Un chat por su ID público, solo si esta persona lo ve. */
    private function chat(string $userId, string $publicId): ?Conversation
    {
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);

        return $id !== null ? $this->chats($userId)->find($id) : null;
    }

    /**
     * Leads abiertos que salieron de un chat y podrían no serlo, con sus motivos.
     *
     * @return Collection<int, array{lead: Lead, contact_id: string, reasons: list<string>}>
     */
    private function weakLeads(string $userId): Collection
    {
        // Solo de contactos sin marcar: los marcados como no comerciales ya salieron del embudo, y «Sí es lead» (marcar
        // como cliente) los saca de esta revisión. Sin `ws.viewAllContacts`, solo los propios (como `canOpen`).
        $leads = Lead::query()->whereIn('origin', self::CHAT_ORIGINS)->whereNull('won_at')->whereNull('lost_at')
            ->when(! Gate::allows('ws.viewAllContacts'), fn ($q) => $q->where('owner_id', $userId))
            ->whereNotIn('contact_id', Contact::query()->whereNotNull('relationship')->select('id'))
            ->orderByDesc('created_at')->limit(300)->get();
        if ($leads->isEmpty()) {
            return collect();
        }
        $conversations = Conversation::query()->whereIn('id', $leads->pluck('origin_ref')->filter()->values())->get()->keyBy('id');
        $contacts = Contact::query()->whereIn('id', $leads->pluck('contact_id')->unique()->values())->get()->keyBy('id');

        $out = collect();
        foreach ($leads as $lead) {
            // Lo agregó una persona del equipo desde el chat (0.41.0): no se pone en duda.
            if (($lead->source['via'] ?? null) === 'team') {
                continue;
            }
            $conversation = $conversations->get((string) $lead->origin_ref);
            $contact = $contacts->get($lead->contact_id);
            $reasons = [];
            if ($conversation !== null && $conversation->intent === 'personal') {
                $reasons[] = 'personal_chat';
            } elseif ($conversation !== null && $conversation->intent !== 'purchase') {
                $reasons[] = 'no_purchase_intent';
            } elseif ($conversation !== null && (float) ($conversation->getAttribute('intent_confidence') ?? 0) < ChatLeadListener::MIN_CONFIDENCE) {
                $reasons[] = 'unclear_intent';
            }
            $source = (array) ($contact?->getAttribute('first_source') ?? []);
            if (($source['via'] ?? null) === 'whatsapp_business_app' && (int) ($contact?->getAttribute('orders_count') ?? 0) === 0) {
                $reasons[] = 'from_phonebook';
            }

            if ($reasons !== []) {
                $out->push(['lead' => $lead, 'contact_id' => $lead->contact_id, 'reasons' => $reasons]);
            }
            if ($out->count() >= 50) {
                break;
            }
        }

        return $out;
    }

    /**
     * La última línea que escribió la persona en cada chat (para reconocerlo de un vistazo).
     *
     * @param  list<string>  $conversationIds
     * @return array<string, string>
     */
    private function previews(array $conversationIds): array
    {
        $out = [];
        foreach ($conversationIds as $id) {
            $m = Message::query()->where('conversation_id', $id)->where('direction', 'in')->latest('created_at')->first(['payload']);
            $text = is_array($m?->payload) ? trim((string) ($m->payload['text'] ?? '')) : '';
            if ($text !== '') {
                $out[$id] = mb_substr($text, 0, 120);
            }
        }

        return $out;
    }

    /** @return array{id: string, name: string}|null */
    private static function contact(?Contact $contact, ?string $channel): ?array
    {
        if ($contact === null) {
            return null;
        }

        return ['id' => $contact->publicId(), 'name' => InboxQuery::name($contact, $channel === 'web_chat' ? Channel::Web : Channel::tryFrom((string) $channel))];
    }
}
