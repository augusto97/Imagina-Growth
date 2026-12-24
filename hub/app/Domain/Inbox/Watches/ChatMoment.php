<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Watches;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Watches\WatchedMoment;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Lo que comparten los momentos de un chat (0.93.0): se elige de qué canales y de qué equipos, y traen los mismos datos. Cada uno pone su
 * tiempo, sus palabras y a quién espera.
 */
abstract class ChatMoment implements WatchedMoment
{
    public function subject(): string
    {
        return 'chat';
    }

    public function direction(): string
    {
        return self::AFTER;
    }

    public function available(Workspace $workspace): bool
    {
        return ChannelAccount::query()->whereIn('channel', self::conversational())->exists();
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

    public function choices(Workspace $workspace): array
    {
        $accounts = ChannelAccount::query()->whereIn('channel', self::conversational())->orderByDesc('is_default')->orderBy('created_at')->get();
        // «Instagram», o «WhatsApp: Ventas» si hay más de uno de ese canal.
        $many = $accounts->countBy(fn (ChannelAccount $a): string => $a->channel->value);

        return [
            'channels' => array_values($accounts->map(fn (ChannelAccount $a): array => ['value' => $a->publicId(), 'label' => ($many[$a->channel->value] ?? 0) > 1 && trim((string) $a->display_name) !== ''
                ? mb_ucfirst($a->channel->label()).': '.$a->display_name : mb_ucfirst($a->channel->label())])->all()),
            'teams' => array_values(InboxTeam::query()->orderBy('name')->get(['id', 'name'])->map(fn (InboxTeam $t): array => ['value' => $t->publicId(), 'label' => $t->name])->all()),
        ];
    }

    public function data(): array
    {
        return [];
    }

    public function like(): ?string
    {
        return null;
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

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $chat = DB::table('conversations')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'blocked_at', 'outcome_at', 'last_inbound_at', 'answered_at', 'pending_since']);
        if ($chat === null) {
            return null;
        }

        return match (true) {
            $chat->blocked_at !== null => ['blocked', (string) $chat->blocked_at],
            $chat->status === 'closed' => ['closed', $chat->outcome_at !== null ? (string) $chat->outcome_at : null],
            default => $this->moved($chat, $since->utc()->toDateTimeString()),
        };
    }

    /**
     * Lo que pasó en un chat que sigue sin cerrar. Las fechas vienen como las guarda la base: se comparan como textos.
     *
     * @return array{0: string, 1: string|null}|null
     */
    abstract protected function moved(stdClass $chat, string $since): ?array;

    /** Los chats de este negocio con los clientes; la familia, el equipo y los proveedores no esperan nada. */
    final protected static function chats(Workspace $workspace): Builder
    {
        $query = DB::table('conversations')->where('conversations.workspace_id', $workspace->id);
        ContactRelationship::onlyBusiness($query, 'conversations.contact_id');

        return $query;
    }

    /**
     * Solo los de los canales y los equipos que se eligieron, y solo esas cosas si se piden.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<string>|null  $only
     */
    final protected static function chosen(Builder $query, array $settings, ?array $only): Builder
    {
        foreach (['channels' => 'channel_account_id', 'teams' => 'team_id'] as $setting => $column) {
            $ids = array_values(array_filter((array) ($settings[$setting] ?? []), is_string(...)));
            if ($ids !== []) {
                $query->whereIn('conversations.'.$column, array_values(array_filter(array_map(fn (string $id): ?string => PrefixedId::decode(
                    $setting === 'teams' ? InboxTeam::ID_PREFIX : ChannelAccount::ID_PREFIX, $id), $ids))));
            }
        }

        return $only !== null ? $query->whereIn('conversations.id', $only) : $query;
    }

    /** @return list<string> los canales que tienen chats */
    private static function conversational(): array
    {
        return array_values(array_map(fn (Channel $c): string => $c->value, array_filter(Channel::cases(), fn (Channel $c): bool => $c->isConversational())));
    }
}
