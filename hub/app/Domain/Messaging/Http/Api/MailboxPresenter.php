<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Support\AccountRoute;
use App\Domain\Messaging\Email\Mailbox\GmailConfirmation;
use App\Domain\Messaging\Email\Mailbox\Mailboxes;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Las direcciones que reciben correos, para Conexiones (0.96.0, docs/diseno/correo-que-entra.md §2). */
final class MailboxPresenter
{
    /**
     * Las que siguen conectadas, de la primera a la última.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(Workspace $workspace, ?InboundMailbox $only = null): array
    {
        $accounts = ChannelAccount::query()->where('provider', ChannelAccount::MAILBOX)->where('status', '!=', 'disconnected')->when($only !== null, fn ($q) => $q->whereKey($only?->channel_account_id))->get()->keyBy('id');
        $boxes = InboundMailbox::query()->whereIn('channel_account_id', $accounts->modelKeys())->orderBy('created_at')->orderBy('id')->get();
        $week = DB::table('inbound_emails')->where('workspace_id', $workspace->id)->whereIn('mailbox_id', $boxes->modelKeys())->where('received_at', '>=', now()->subDays(7))
            ->where(fn ($q) => $q->where('state', '!=', InboundEmail::TAKEN)->orWhere('reason', '!=', GmailConfirmation::REASON))
            ->groupBy('mailbox_id')->selectRaw('mailbox_id, COUNT(*) AS received, SUM(state = ?) AS chats', [InboundEmail::CHAT])->get()->keyBy('mailbox_id');
        $out = [];
        foreach ($boxes as $box) {
            $account = $accounts->get($box->channel_account_id);
            if (! $account instanceof ChannelAccount) {
                continue;
            }
            $out[] = [
                'id' => $box->publicId(),
                'account_id' => $account->publicId(),
                'name' => $account->display_name,
                'address' => Mailboxes::address($box),
                'public_address' => $box->public_address,
                'provider' => $box->provider,
                'status' => $account->status,
                'bank_notices' => $box->bank_notices,
                'to' => AccountRoute::of($workspace, $account->publicId()),
                'verified_at' => $box->verified_at?->toIso8601String(),
                'last_received_at' => $box->last_received_at?->toIso8601String(),
                'week' => ['received' => (int) ($week->get($box->id)->received ?? 0), 'chats' => (int) ($week->get($box->id)->chats ?? 0)],
                // Con esto se mete en la bandeja el correo de cualquiera: solo lo ve quien puede conectar.
                'confirmation' => Gate::allows('ws.manageWorkspace') ? GmailConfirmation::of($box) : null,
                'problem' => $account->problem === null ? null : ['code' => $account->problem, 'since' => $account->problem_since?->toIso8601String(), 'message' => ChannelFault::message($account, $account->problem)],
            ];
        }

        return self::named($out);
    }

    /** @return array<string, mixed> */
    public static function one(Workspace $workspace, InboundMailbox $box): array
    {
        return self::all($workspace, $box)[0] ?? abort(404);
    }

    /**
     * El último que llegó desde que se abrió la pantalla de conectar («Mándate un correo»).
     *
     * @return array<string, mixed>|null
     */
    public static function latest(InboundMailbox $box, CarbonImmutable $since): ?array
    {
        $email = InboundEmail::query()->where('mailbox_id', $box->id)->where('received_at', '>=', $since)
            ->where(fn ($q) => $q->where('state', '!=', InboundEmail::TAKEN)->orWhere('reason', '!=', GmailConfirmation::REASON))->orderByDesc('received_at')->orderByDesc('id')->first();

        return $email === null ? null : [
            'id' => $email->publicId(),
            'at' => $email->received_at->toIso8601String(),
            'state' => $email->state,
            'reason' => $email->reason,
            'from' => $email->writer !== null ? ['name' => $email->writer['name'] ?? null, 'email' => $email->writer['email']] : null,
            'subject' => $email->subject,
            'direct' => Mailboxes::cameDirect($box, [...($email->envelope['to'] ?? []), ...($email->envelope['cc'] ?? [])]),
            'conversation_id' => $email->conversation_id !== null ? PrefixedId::encode(Conversation::ID_PREFIX, $email->conversation_id) : null,
        ];
    }

    /**
     * El nombre de la persona o del equipo a quien le llega cada una. Quien ya no está no se muestra: la regla tampoco aplica.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function named(array $rows): array
    {
        $ids = fn (string $kind, string $prefix): array => array_values(array_filter(array_map(fn (array $r): ?string => PrefixedId::decode($prefix, (string) ($r['to'][$kind] ?? '')), $rows)));
        [$users, $teams] = [$ids('user', User::ID_PREFIX), $ids('team', InboxTeam::ID_PREFIX)];
        $people = $users !== [] ? User::query()->whereIn('id', $users)->pluck('name', 'id')->all() : [];
        $groups = $teams !== [] ? InboxTeam::query()->whereIn('id', $teams)->pluck('name', 'id')->all() : [];

        return array_map(function (array $row) use ($people, $groups): array {
            $to = $row['to'];
            $name = isset($to['team']) ? $groups[(string) PrefixedId::decode(InboxTeam::ID_PREFIX, $to['team'])] ?? null
                : ($to !== null ? $people[(string) PrefixedId::decode(User::ID_PREFIX, (string) ($to['user'] ?? ''))] ?? null : null);
            $row['to'] = $name !== null ? [...$to, 'name' => $name] : null;

            return $row;
        }, $rows);
    }
}
