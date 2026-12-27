<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Support\ApiChatSend;
use App\Domain\Api\Support\ApiContext;
use App\Domain\Api\Support\ApiError;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Outcomes\CloseOutcomes;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Templates\Models\Template;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Los chats de la bandeja (M11): leerlos y responder con las mismas reglas que el equipo (0.80.0). Los chats marcados como
 * personales no existen para la API.
 */
#[Group('Conversaciones', weight: 7)]
final class ConversationsController
{
    use Paginates;

    /**
     * Listar conversaciones
     *
     * Filtros: `contact_id`, `status` (`open`, `pending` o `closed`), `channel` (`whatsapp`, `messenger`, `instagram`, `web` o `email`) y
     * `updated_since` (con mensajes desde esa hora). Los chats marcados como personales no salen. Requiere `conversations:read`.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'contact_id' => ['sometimes', 'string', 'max:40'],
            'status' => ['sometimes', Rule::in(UpdateConversation::STATUSES)],
            'channel' => ['sometimes', Rule::in(['whatsapp', 'messenger', 'instagram', 'web', 'email'])],
            'updated_since' => ['sometimes', 'date'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $accounts = ChannelAccount::query()->get()->keyBy('id');
        $query = $this->business();
        if (is_string($contact = $request->query('contact_id'))) {
            $query->where('contact_id', PrefixedId::decode('ct', $contact) ?? '-');
        }
        if (is_string($status = $request->query('status'))) {
            $query->where('status', $status);
        }
        if (is_string($channel = $request->query('channel'))) {
            $query->whereIn('channel_account_id', $accounts->filter(fn (ChannelAccount $a) => $a->channel->value === $channel)->keys()->all());
        }
        if (($since = $this->since($request, 'updated_since')) !== null) {
            $query->where('last_message_at', '>=', $since);
        }

        $outcomes = self::outcomes();

        return $this->paginate($query, $request, fn (Conversation $c) => Presenters::conversation($c, $accounts->get($c->channel_account_id), $outcomes));
    }

    /**
     * Ver una conversación
     *
     * `can_reply` dice si ahora se le puede escribir un texto libre: el número está conectado y el cliente escribió en las
     * últimas 24 horas. `outcome` y `outcome_name` dicen cómo terminó la última vez que se cerró (`closed_at`), si alguien lo dijo.
     * Requiere `conversations:read`.
     */
    public function show(string $conversation): JsonResponse
    {
        $c = $this->find($conversation);

        return $c === null ? self::missing() : new JsonResponse(['data' => Presenters::conversation($c, ChannelAccount::query()->find($c->channel_account_id), self::outcomes())]);
    }

    /**
     * Leer los mensajes de una conversación
     *
     * Del más nuevo al más viejo, con `limit` y `cursor`. `text` trae lo que se escribió o lo que dijo la nota de voz. Sin
     * `contacts:pii`, los correos y teléfonos que haya dentro del texto van tapados. Requiere `conversations:read`.
     */
    public function messages(Request $request, string $conversation): JsonResponse
    {
        $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $c = $this->find($conversation);
        if ($c === null) {
            return self::missing();
        }
        // El historial copiado del celular llega después: el orden es por la fecha del mensaje, no por cuándo se guardó.
        $page = Message::query()->where('conversation_id', $c->id)->orderByDesc('created_at')->orderByDesc('id')
            ->cursorPaginate(max(1, min(100, (int) $request->query('limit', '25'))));
        /** @var Collection<int, Message> $rows */
        $rows = new Collection($page->items());

        return new JsonResponse(['data' => self::present($c, $rows, ApiContext::can($request, 'contacts:pii')), 'next_cursor' => $page->nextCursor()?->encode()]);
    }

    /**
     * Responder una conversación
     *
     * Con `text` sale un mensaje libre: el cliente debió escribir en las últimas 24 horas (en un WhatsApp no oficial y en el
     * chat de la web no hay ese límite). Con `template_id` sale una plantilla de WhatsApp aprobada, también fuera de las 24
     * horas, con sus `variables`. Aplican las mismas reglas que en la bandeja: el marketing necesita el permiso de la persona,
     * no le sale a quien pidió no recibir más mensajes y espera al horario legal. Como cuando responde el equipo, la IA se
     * pausa en ese chat; con `keep_ai` sigue atendiendo.
     *
     * Si no puede salir, responde 422 con `window_closed`, `opted_out`, `no_consent`, `channel_unavailable`,
     * `template_unavailable` o `not_sent`, o 409 `outside_hours` o `try_later` con `Retry-After`. Requiere `conversations:write`. Acepta
     * `Idempotency-Key`: úsala siempre para no repetir un mensaje.
     */
    public function send(Request $request, string $conversation, ApiChatSend $send): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required_without:template_id', 'prohibits:template_id', 'nullable', 'string', 'max:4096'],
            'template_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'variables' => ['sometimes', 'nullable', 'array', 'max:20'],
            'variables.*' => ['nullable', 'string', 'max:500'],
            'reply_to' => ['sometimes', 'nullable', 'string', 'max:40'],
            'keep_ai' => ['sometimes', 'boolean'],
        ]);
        $c = $this->find($conversation);
        if ($c === null) {
            return self::missing();
        }
        $result = $send->handle($request, $c, ['type' => isset($data['template_id']) ? 'template' : 'text'] + $data);
        if ($result instanceof JsonResponse) {
            return $result;
        }
        $message = Message::query()->whereKey((string) PrefixedId::decode(Message::ID_PREFIX, $result['message_id']))->get();

        return new JsonResponse(['data' => self::present($c, $message, ApiContext::can($request, 'contacts:pii'))[0] ?? ['id' => $result['message_id']]], $result['created'] ? 201 : 200);
    }

    /**
     * Listar las plantillas para una conversación
     *
     * Las plantillas de WhatsApp aprobadas que pueden salir por el número de ese chat y las variables que hay que mandar.
     * Requiere `conversations:read`.
     */
    public function templates(string $conversation): JsonResponse
    {
        $c = $this->find($conversation);
        if ($c === null) {
            return self::missing();
        }
        $account = ChannelAccount::query()->find($c->channel_account_id);
        if ($account === null || $account->channel !== Channel::WhatsApp) {
            return new JsonResponse(['data' => []]);
        }
        // Las mismas que ofrece la bandeja (`InboxController::templates`).
        $sender = new WhatsAppSender($c->workspace_id);
        $rows = Template::query()->inLibrary()->where('channel', 'whatsapp')->where('status', '!=', 'archived')
            ->where(fn (Builder $q) => TemplateRef::usableWhatsapp($q->getQuery()))->orderBy('name')->get()
            ->filter(fn (Template $t) => InboxController::fillableHere((array) ($t->variables ?? [])) && $sender->sends($account, $t->id));

        return new JsonResponse(['data' => $rows->map(fn (Template $t) => ['id' => $t->publicId(), 'name' => $t->name, 'category' => $t->category,
            'variables' => InboxController::freeVariables((array) ($t->variables ?? []))])->values()->all()]);
    }

    private function find(string $publicId): ?Conversation
    {
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);

        return $id !== null ? $this->business()->find($id) : null;
    }

    /** @return Builder<Conversation> los chats del negocio, sin los de familia, amigos o el equipo */
    private function business(): Builder
    {
        return ContactRelationship::onlyBusiness(Conversation::query());
    }

    /** @return array<string, array{key: string, name: string, color: string}> cómo se llaman los resultados de este negocio */
    private static function outcomes(): array
    {
        return CloseOutcomes::map(app(CurrentWorkspace::class)->get());
    }

    private static function missing(): JsonResponse
    {
        return ApiError::make(404, 'not_found', __('No existe esa conversación.'));
    }

    /**
     * @param  Collection<int, Message>  $messages
     * @return list<array<string, mixed>>
     */
    private static function present(Conversation $c, Collection $messages, bool $pii): array
    {
        $ids = $messages->map(fn (Message $m) => $m->publicId())->all();
        $authors = [];
        foreach (ConversationEvent::query()->where('conversation_id', $c->id)->where('kind', 'message')->whereIn('message_id', $ids)->get(['actor', 'message_id']) as $e) {
            $authors[(string) $e->getAttribute('message_id')] = $e->actor;
        }
        $files = MessageAttachment::query()->whereIn('message_id', $messages->modelKeys())->where('inline', false)->get()->groupBy('message_id');

        return array_values($messages->map(fn (Message $m) => Presenters::message($m, $authors[$m->publicId()] ?? null, $files->get($m->id), $pii))->all());
    }
}
