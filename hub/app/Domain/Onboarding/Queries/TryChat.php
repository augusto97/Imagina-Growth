<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * El chat de prueba en vivo del último paso de la bienvenida (0.20.0, docs/diseno/enfoque-v3.md §5): la persona escribe
 * a su WhatsApp desde otro celular y el paso muestra lo que llega y lo que responde el agente. Es el último chat de
 * WhatsApp del espacio de trabajo con un mensaje del cliente desde `since` (la hora del servidor cuando se abrió el
 * paso), con sus mensajes desde entonces; solo chats que la persona puede ver en la bandeja (`InboxQuery::visible`).
 */
final class TryChat
{
    /** Lo más atrás que se mira: el paso no sirve para leer chats viejos. */
    public const MAX_LOOKBACK_MINUTES = 120;

    /** Mensajes que se muestran (los más recientes). */
    public const MESSAGES = 12;

    public function __construct(private readonly InboxQuery $inbox) {}

    /**
     * @return array{id: string, name: string, messages: list<array{id: string, direction: string, author: string, type: string, text: string|null, at: string|null}>, waiting_reply: bool, other_assistant: bool}|null
     */
    public function handle(Workspace $workspace, string $userId, bool $seesAll, CarbonImmutable $since): ?array
    {
        $since = $since->max(CarbonImmutable::now()->subMinutes(self::MAX_LOOKBACK_MINUTES));
        $visible = $this->inbox->visible(Conversation::query()->where('workspace_id', $workspace->id), $userId, $seesAll)->select('id');
        $inbound = Message::query()->where('workspace_id', $workspace->id)->where('channel', Channel::WhatsApp->value)->where('direction', 'in')
            ->whereNotNull('conversation_id')->where('created_at', '>=', $since)
            ->whereIn('conversation_id', $visible)
            ->orderByDesc('id')->first();
        if ($inbound === null) {
            return null;
        }
        /** @var Conversation|null $conversation */
        $conversation = Conversation::query()->where('workspace_id', $workspace->id)->find($inbound->conversation_id);
        if ($conversation === null) {
            return null;
        }

        $messages = Message::query()->where('workspace_id', $workspace->id)->where('conversation_id', $conversation->id)
            ->where('created_at', '>=', $since)
            ->orderByDesc('id')->limit(self::MESSAGES)->get()->reverse()->values();
        $authors = [];
        ConversationEvent::query()->where('conversation_id', $conversation->id)->where('kind', 'message')->where('created_at', '>=', $since)
            ->get()->each(function (ConversationEvent $e) use (&$authors): void {
                $authors[(string) ($e->data['message'] ?? '')] = $e->actor;
            });
        $contact = Contact::query()->find($conversation->contact_id);

        $rows = array_values($messages->map(function (Message $m) use ($authors): array {
            $payload = (array) $m->payload;
            $actor = $authors[$m->publicId()] ?? null;

            return [
                'id' => $m->publicId(),
                'direction' => $m->direction,
                'author' => match (true) {
                    $m->direction === 'in' => 'customer',
                    $actor === 'ai' => 'ai',
                    $m->source_type === OtherAssistant::SOURCE => 'other', // otra herramienta conectada al número (0.87.0)
                    $actor === BusinessAppMessages::ACTOR || in_array($m->source_type, BusinessAppMessages::SOURCES, true) => 'phone',
                    default => 'team',
                },
                'type' => (string) ($payload['type'] ?? 'text'),
                'text' => is_string($payload['text'] ?? null) ? mb_substr((string) $payload['text'], 0, 1000) : null,
                'at' => ($m->getAttribute('sent_at') ?? $m->created_at)?->toIso8601String(),
            ];
        })->all());
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return [
            'id' => $conversation->publicId(),
            'name' => $contact instanceof Contact ? InboxQuery::name($contact, Channel::WhatsApp) : __('Sin nombre'),
            'messages' => $rows,
            'waiting_reply' => $last !== null && $last['direction'] === 'in',
            'other_assistant' => OtherAssistant::holds($conversation), // lo contesta otra herramienta conectada al número (0.87.0)
        ];
    }
}
