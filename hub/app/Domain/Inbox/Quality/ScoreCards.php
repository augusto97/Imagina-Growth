<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Quality;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationTopic;
use App\Domain\Intelligence\Ai\Agent\Queries\ConversationQuality;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\DB;

/**
 * Cómo se ve la nota de un chat (0.88.0, docs/diseno/equipo-en-orden.md §7): en «Métricas → Calidad», en el chat y para quien le dejaron un
 * comentario. Todo en lote: las mismas consultas para una nota que para veinte.
 *
 * - **La frase** que explica la nota se lee del mensaje cada vez (nunca se guarda una copia), sin datos personales. No sale si el mensaje o
 *   su archivo se borraron, ni para quien no puede abrir ese chat.
 * - Quien no puede ver la nota (`ScoreSight`) ve el comentario que le dejaron, sin la nota.
 */
final class ScoreCards
{
    private const QUOTE_MAX = 280;

    public function __construct(private readonly InboxQuery $inbox) {}

    /**
     * @param  list<ConversationScore>  $scores
     * @return list<array<string, mixed>>
     */
    public function rows(Workspace $workspace, array $scores, string $userId): array
    {
        if ($scores === []) {
            return [];
        }
        $sight = ScoreSight::for($workspace, $userId);
        $list = collect($scores);
        $chats = $this->inbox->visible(Conversation::query()->whereIn('id', $list->pluck('conversation_id')->unique()->values()->all()), $userId, InboxAccess::seesAll())
            ->get(['id', 'contact_id', 'channel_account_id'])->keyBy('id');
        $contacts = Contact::query()->whereIn('id', $chats->pluck('contact_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $channels = ChannelAccount::query()->whereIn('id', $chats->pluck('channel_account_id')->filter()->unique()->values()->all())->get(['id', 'channel'])->keyBy('id');
        $topics = ConversationTopic::query()->whereIn('id', $list->pluck('topic_id')->filter()->unique()->values()->all())->pluck('name', 'id')->all();
        $said = Message::query()->whereIn('id', $list->filter(fn (ConversationScore $s): bool => $chats->has($s->conversation_id))->pluck('evidence_message_id')->filter()->values()->all())
            ->get(['id', 'workspace_id', 'conversation_id', 'direction', 'payload', 'created_at'])->keyBy('id');
        $authors = ScorePeople::authors($workspace->id, array_values(array_map('strval', $said->where('direction', 'out')->modelKeys())));
        $people = $list->pluck('user_id')->filter()->unique()->values()->all();
        $names = User::query()->whereIn('id', $list->flatMap(fn (ConversationScore $s): array => [$s->user_id, $s->commented_by, $s->excluded_by, $s->rechecked_by])
            ->merge(array_values(array_filter($authors, PrefixedId::isUlid(...))))->filter()->unique()->values()->all())->pluck('name', 'id')->all();
        $members = DB::table('workspace_user')->where('workspace_id', $workspace->id)->whereIn('user_id', $people)->pluck('user_id')->flip()->all();

        return array_map(function (ConversationScore $s) use ($sight, $chats, $contacts, $channels, $topics, $said, $authors, $names, $members): array {
            $sees = $sight->sees($s);
            $chat = $chats->get($s->conversation_id);
            $contact = $chat !== null ? $contacts->get($chat->contact_id) : null;
            $member = $s->user_id !== null && isset($members[$s->user_id]);
            $mine = $s->user_id === $sight->me;
            $counted = $s->excluded_at === null;
            $by = fn (?string $id): ?string => $id !== null && isset($names[$id]) ? (string) $names[$id] : null;

            return [
                'id' => $s->publicId(), 'at' => $s->scored_at->toIso8601String(),
                'person' => $s->user_id !== null ? ['id' => PrefixedId::encode(User::ID_PREFIX, $s->user_id), 'name' => $by($s->user_id), 'me' => $mine, 'member' => $member] : null,
                'score' => $sees ? $s->score : null, 'low' => $sees && $s->isLow(), 'reason' => $sees ? $s->reason : null, 'resolution' => $sees ? $s->resolution : null,
                'topic' => isset($topics[$s->topic_id ?? '']) ? (string) $topics[$s->topic_id ?? ''] : null,
                'quote' => self::quote($said->get($s->evidence_message_id ?? ''), $contact, $authors, $by),
                'counted' => $counted, 'excluded' => $sees && ! $counted ? ['by' => $by($s->excluded_by), 'me' => $s->excluded_by === $sight->me, 'at' => $s->excluded_at?->toIso8601String()] : null,
                'comment' => $s->comment !== null && ($sight->manages || $mine || $s->commented_by === $sight->me)
                    ? ['text' => $s->comment, 'by' => $by($s->commented_by), 'me' => $s->commented_by === $sight->me, 'at' => $s->commented_at?->toIso8601String(),
                        'reply' => $s->reply !== null ? ['text' => $s->reply, 'at' => $s->replied_at?->toIso8601String()] : null] : null,
                'recheck' => $sees && $s->recheck !== null ? ['status' => $s->recheck, 'note' => $s->recheck_note, 'at' => $s->recheck_at?->toIso8601String(), 'by' => $by($s->rechecked_by)] : null,
                'conversation' => ['id' => PrefixedId::encode(Conversation::ID_PREFIX, $s->conversation_id), 'open' => $chat !== null,
                    'contact' => $contact !== null ? InboxQuery::name($contact, $channels->get($chat->channel_account_id ?? '')?->channel) : null],
                'can' => [
                    'comment' => $sight->manages && $member && ! $mine && $s->comment === null,
                    'edit' => $sight->manages && $s->comment !== null && $s->commented_by === $sight->me && $s->reply === null,
                    'remove' => $sight->manages && $s->comment !== null,
                    'reply' => $mine && $s->comment !== null && $s->reply === null,
                    'count' => $sight->manages,
                    'recheck' => ! $sight->manages && $mine && $sees && $counted && $s->recheck === null,
                ],
            ];
        }, $scores);
    }

    /**
     * La última nota del chat, para su encabezado. Quien no la puede ver (es de otra persona, o el dueño no lo ha prendido) ve de qué fue el
     * chat, sin la nota ni el porqué.
     *
     * @return array<string, mixed>|null
     */
    public static function ofChat(Conversation $chat, ScoreSight $sight): ?array
    {
        // Con dos chats unidos en uno puede haber dos: vale la más reciente.
        $score = ConversationScore::query()->where('conversation_id', $chat->id)->where('latest', true)->orderByDesc('scored_at')->first();
        if ($score === null) {
            return null;
        }
        $topic = $score->topic_id !== null ? ConversationTopic::query()->whereKey($score->topic_id)->value('name') : null;
        $row = ConversationQuality::row($score, is_string($topic) ? $topic : null);
        if (! $sight->sees($score)) {
            $hidden = ['score' => null, 'reason' => null, 'resolution' => null, 'sentiment' => null, 'low' => false, 'flagged_message_id' => null, 'review_status' => null];

            return $row['topic'] !== null ? [...$row, ...$hidden, 'person' => null, 'counted' => true, 'excluded_by' => null, 'opens' => false] : null;
        }
        $names = User::query()->whereIn('id', array_filter([$score->user_id, $score->excluded_by]))->pluck('name', 'id')->all();

        return [...$row,
            'person' => $score->user_id !== null ? ['name' => $names[$score->user_id] ?? null, 'me' => $score->user_id === $sight->me] : null,
            'counted' => $score->excluded_at === null, 'excluded_by' => $score->excluded_by !== null ? ($names[$score->excluded_by] ?? null) : null,
            // Con esto se abre la ficha de la nota: quien administra, o la persona si ve la suya.
            'opens' => $sight->manages || $score->user_id === $sight->me,
        ];
    }

    /**
     * El comentario que le dejaron en este chat a quien lo abre y todavía no contesta: siempre lo ve, también con «Que cada persona vea su
     * calidad» apagado.
     *
     * @return array{id: string, text: string, by: string|null, at: string|null}|null
     */
    public static function commentFor(Conversation $chat, string $userId): ?array
    {
        $score = ConversationScore::query()->where('conversation_id', $chat->id)->where('user_id', $userId)->whereNotNull('comment')->whereNull('replied_at')
            ->orderByDesc('commented_at')->orderByDesc('id')->first();
        if ($score === null || $score->comment === null) {
            return null;
        }
        $name = $score->commented_by !== null ? User::query()->whereKey($score->commented_by)->value('name') : null;

        return ['id' => $score->publicId(), 'text' => $score->comment, 'by' => is_string($name) ? $name : null, 'at' => $score->commented_at?->toIso8601String()];
    }

    /**
     * El mensaje que explica la nota, tal como se dijo.
     *
     * @param  array<string, string>  $authors
     * @param  callable(?string): ?string  $name
     * @return array{id: string, who: string, name: string|null, text: string, at: string|null}|null
     */
    private static function quote(?Message $m, ?Contact $contact, array $authors, callable $name): ?array
    {
        $payload = $m !== null ? (array) $m->payload : [];
        // Lo que la IA no pudo leer tampoco explica nada: la misma cuenta de `ScoreConversation`.
        if ($m === null || ErasedFile::gone($payload) || trim(SharedContent::describe($payload)) === '') {
            return null;
        }
        $author = $authors[(string) $m->id] ?? null;
        $who = match (true) {
            $m->direction === 'in' => 'customer',
            $author === 'ai' => 'ai',
            default => $author !== null && PrefixedId::isUlid($author) ? 'person' : 'auto',
        };

        return ['id' => $m->publicId(), 'who' => $who, 'name' => $who === 'person' ? $name($author) : null,
            'text' => PiiScrubber::chat(ChatPreview::line($payload, self::QUOTE_MAX), $contact), 'at' => $m->created_at?->toIso8601String()];
    }
}
