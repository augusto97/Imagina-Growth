<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Quality\QualityRules;
use App\Domain\Inbox\Quality\ScorePeople;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Support\ConversationTopics;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;

/** Chats que atendió alguien del equipo y sus notas, para probar «Calidad» (0.88.0). Con `MessagingFixtures`. */
trait TeamScores
{
    /** Una persona del equipo con nombre. */
    public function teammate(string $name, WorkspaceRole $role = WorkspaceRole::Agent, ?Workspace $ws = null): User
    {
        $user = $this->addMember($ws ?? $this->ws, $role, true);
        $user->forceFill(['name' => $name])->save();

        return $user;
    }

    /**
     * Un chat nuevo de otra persona con lo que se dijo, un mensaje por minuto.
     *
     * @param  list<array{0: User|string, 1: string|array<string, mixed>}>  $lines  quién (`in`, `ai`, `auto`, `other` o alguien del equipo) y qué
     * @return array{0: Conversation, 1: list<Message>}
     */
    public function talk(array $lines, ?User $assignee = null, string $name = 'Clara', ?Workspace $ws = null, ?string $account = null): array
    {
        $ws ??= $this->ws;

        return app(CurrentWorkspace::class)->run($ws, function () use ($lines, $assignee, $name, $ws, $account): array {
            $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => $name, 'last_name' => 'Rojas', 'phone' => '+57301'.random_int(1000000, 9999999), 'country' => 'CO']);
            $chat = Conversation::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $account ?? $this->wa->id,
                'status' => 'open', 'assignee_id' => $assignee?->id, 'last_message_at' => now(), 'last_inbound_at' => now()]);

            return [$chat, $this->say($chat, $lines)];
        });
    }

    /**
     * @param  list<array{0: User|string, 1: string|array<string, mixed>}>  $lines
     * @return list<Message>
     */
    public function say(Conversation $chat, array $lines): array
    {
        $said = [];
        foreach ($lines as [$who, $what]) {
            $this->travel(1)->minutes();
            $m = Message::withoutWorkspaceScope()->create(['workspace_id' => $chat->workspace_id, 'contact_id' => $chat->contact_id, 'conversation_id' => $chat->id,
                'channel_account_id' => $chat->channel_account_id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.uniqid(),
                'direction' => $who === 'in' ? 'in' : 'out', 'kind' => 'service', 'source_type' => $who === 'other' ? OtherAssistant::SOURCE : 'inbox',
                'status' => $who === 'in' ? 'received' : 'sent', 'payload' => is_array($what) ? $what : ['type' => 'text', 'text' => $what]]);
            if ($who instanceof User || $who === 'ai') {
                ConversationEvent::record($chat->workspace_id, $chat->id, 'message', $who instanceof User ? $who->id : 'ai', ['message' => $m->publicId()]);
            }
            $said[] = $m;
        }

        return $said;
    }

    /**
     * La nota de ese tramo, como la deja `ScoreConversation`. Con `old`, como las de antes de la 0.88.0: sin saber de quién es.
     *
     * @param  list<Message>  $said
     * @param  array<string, mixed>  $attrs  `phrase` y `wrong`: el número del mensaje (desde 1); `topic`: el nombre
     */
    public function grade(Conversation $chat, array $said, int $score, array $attrs = [], bool $old = false): ConversationScore
    {
        return app(CurrentWorkspace::class)->run(Workspace::query()->findOrFail($chat->workspace_id), function () use ($chat, $said, $score, $attrs, $old): ConversationScore {
            ConversationScore::query()->where('conversation_id', $chat->id)->update(['latest' => false]);
            $row = ConversationScore::query()->create(array_diff_key($attrs, ['topic' => 1, 'phrase' => 1, 'wrong' => 1]) + ['workspace_id' => $chat->workspace_id,
                'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id, 'latest' => true, 'score' => $score, 'reason' => 'Por qué salió así', 'resolution' => 'team', 'sentiment' => 'neutral',
                'topic_id' => isset($attrs['topic']) ? ConversationTopics::resolve($chat->workspace_id, $attrs['topic'])?->id : null, 'ai_involved' => false, 'messages' => count($said),
                'window_from' => $said[0]->created_at, 'window_until' => $said[count($said) - 1]->created_at, 'source' => 'ai', 'scored_at' => now(),
                'evidence_message_id' => isset($attrs['phrase']) ? $said[$attrs['phrase'] - 1]->id : null, 'flagged_message_id' => isset($attrs['wrong']) ? $said[$attrs['wrong'] - 1]->id : null,
                'review_status' => $score <= ConversationScore::LOW ? 'pending' : null]);
            if (! $old) {
                ScorePeople::complete($chat->workspace_id, [$row->id]);
            }

            return $row->refresh();
        });
    }

    /**
     * Un chat que atendió esa persona, con su nota.
     *
     * @param  array<string, mixed>  $attrs
     */
    public function attended(User $person, int $score, array $attrs = [], ?Workspace $ws = null, ?string $account = null): ConversationScore
    {
        [$chat, $said] = $this->talk([['in', '¿Me ayudas con mi pedido?'], [$person, 'Claro, ya te cuento']], $person, ws: $ws, account: $account);

        return $this->grade($chat, $said, $score, $attrs + ['phrase' => 2]);
    }

    /** «Que cada persona vea su calidad». */
    public function letPeopleSee(bool $on = true, ?Workspace $ws = null): void
    {
        QualityRules::save($ws ?? $this->ws, $on);
    }

    public function day(string $time = '10:00', string $date = '2026-12-10'): CarbonImmutable
    {
        return CarbonImmutable::parse("{$date} {$time}:00", 'America/Bogota');
    }
}
