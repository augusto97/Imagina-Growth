<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Watches;

use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Nadie de tu equipo contesta un chat (0.93.0). Es exactamente «Necesitan a una persona» de la bandeja, con su mismo reloj
 * (`WaitingChats`): lo que la automatización toca es lo que se ve en esa lista. Los que la IA atiende sola no cuentan; los que pasó a una
 * persona, sí, desde que los pasó.
 */
final class ChatUnanswered implements WatchedMoment
{
    public const KEY = 'chat_unanswered';

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'chat';
    }

    public function direction(): string
    {
        return self::AFTER;
    }

    public function span(): array
    {
        return ['units' => ['minutes', 'hours', 'days'], 'min' => 5 * 60, 'max' => 30 * 86400, 'value' => 30, 'unit' => 'minutes'];
    }

    public function businessHours(): bool
    {
        return true;
    }

    public function available(Workspace $workspace): bool
    {
        return ChannelAccount::query()->whereIn('channel', self::channels())->exists();
    }

    /** `channels` y `teams`: solo los chats de esos canales o de esos equipos; vacío, todos. */
    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        $channels = $teams = [];
        foreach ((array) ($raw['channels'] ?? []) as $id) {
            $account = is_string($id) ? ChannelAccount::findByPublicId($id) : null;
            if ($account === null || ! $account->channel->isConversational()) {
                $errors['channels'] = __('Uno de los canales que elegiste ya no existe.');

                continue;
            }
            $channels[] = $account->publicId();
        }
        foreach ((array) ($raw['teams'] ?? []) as $id) {
            $team = is_string($id) ? InboxTeam::findByPublicId($id) : null;
            if ($team === null) {
                $errors['teams'] = __('Uno de los equipos que elegiste ya no existe.');

                continue;
            }
            $teams[] = $team->publicId();
        }
        sort($channels);
        sort($teams);

        return ['channels' => array_values(array_unique($channels)), 'teams' => array_values(array_unique($teams))];
    }

    public function data(): array
    {
        return [];
    }

    public function like(): ?string
    {
        return null;
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        // Si la IA le preguntó algo al equipo (0.87.0), espera desde esa pregunta aunque ella ya le haya dicho «te confirmo».
        $asked = DB::table('ai_team_questions')->where('workspace_id', $workspace->id)->where('status', 'pending')
            ->groupBy('conversation_id')->select('conversation_id')->selectRaw('MIN(created_at) AS asked_at');
        $query = DB::table('conversations')->leftJoinSub($asked, 'asked', 'asked.conversation_id', '=', 'conversations.id')
            ->where('conversations.workspace_id', $workspace->id);
        WaitingChats::waiting($query, WaitingChats::cutoff($workspace->id), WaitingChats::askingNow([$workspace->id]));
        foreach (['channels' => 'channel_account_id', 'teams' => 'team_id'] as $setting => $column) {
            $ids = array_values(array_filter((array) ($settings[$setting] ?? []), is_string(...)));
            if ($ids !== []) {
                $query->whereIn('conversations.'.$column, array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(
                    $setting === 'teams' ? InboxTeam::ID_PREFIX : ChannelAccount::ID_PREFIX, $id), $ids))));
            }
        }
        if ($only !== null) {
            $query->whereIn('conversations.id', $only);
        }

        return $query->select(['conversations.id as thing_id', 'conversations.contact_id'])
            ->selectRaw('IF(asked.asked_at IS NULL, '.WaitingChats::sinceSql().', LEAST(COALESCE('.WaitingChats::clockSql().', asked.asked_at), asked.asked_at)) AS since')
            ->selectRaw('NULL AS born, NULL AS site_id');
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $out = [];
        $rows = DB::table('conversations')->join('channel_accounts', 'channel_accounts.id', '=', 'conversations.channel_account_id')
            ->where('conversations.workspace_id', $workspace->id)->whereIn('conversations.id', $ids)
            ->get(['conversations.id', 'conversations.channel_account_id', 'conversations.team_id', 'conversations.assignee_id', 'channel_accounts.channel']);
        foreach ($rows as $row) {
            $out[(string) $row->id] = [
                'conversation_id' => PrefixedId::encode(Conversation::ID_PREFIX, (string) $row->id),
                'channel_account_id' => PrefixedId::encode(ChannelAccount::ID_PREFIX, (string) $row->channel_account_id),
                'channel' => (string) $row->channel,
                'team_id' => $row->team_id !== null ? PrefixedId::encode(InboxTeam::ID_PREFIX, (string) $row->team_id) : null,
                'assignee_id' => $row->assignee_id !== null ? PrefixedId::encode(User::ID_PREFIX, (string) $row->assignee_id) : null,
            ];
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('nadie de tu equipo conteste un chat en :time', ['time' => $time]);
    }

    /** @return list<string> los canales que tienen chats */
    private static function channels(): array
    {
        return array_values(array_map(fn (Channel $c): string => $c->value, array_filter(Channel::cases(), fn (Channel $c): bool => $c->isConversational())));
    }
}
