<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Queries;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Actions\SendTextParts;
use App\Domain\Inbox\Actions\SendToChats;
use App\Domain\Inbox\Actions\UseQuickReply;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Support\BulkRecipients;
use App\Domain\Inbox\Support\BulkSendRefused;
use App\Domain\Inbox\Support\DeliveryProblem;
use App\Domain\Inbox\Support\QuickReplySteps;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use InvalidArgumentException;

/**
 * Una respuesta rápida a varios chats, en palabras (0.88.0, docs/diseno/equipo-en-orden.md §2.3): antes de enviarla (`preview`: a quién le
 * llega, a quién no y por qué, y cómo le queda al primero) y mientras sale (`present`: cuántos van, a quién no y qué faltó). Los nombres se
 * leen al pedirlos: el envío no los guarda.
 */
final class BulkSendView
{
    /** Los datos que puede no tener una persona y dejan un hueco en el texto; los números (pedidos, puntos) salen en cero. */
    private const GAPS = ['nombre' => ['first_name'], 'apellido' => ['last_name'], 'nombre_completo' => ['first_name', 'last_name'], 'ciudad' => ['city'], 'nivel' => ['tier_id']];

    public function __construct(
        private readonly BulkRecipients $recipients,
        private readonly UseQuickReply $use,
        private readonly SendTextParts $parts,
        private readonly InboxQuery $query,
    ) {}

    /**
     * @param  list<string>  $conversations  ids públicos
     * @param  array<string, string|null>  $seen
     * @return array<string, mixed>
     *
     * @throws BulkSendRefused si el texto de la respuesta no se puede leer
     */
    public function preview(Workspace $workspace, string $userId, bool $seesAll, QuickReply $reply, array $conversations, array $seen): array
    {
        $sorted = $this->recipients->sort($userId, $seesAll, $reply, $conversations, $seen);
        $contacts = Contact::query()->whereIn('id', array_values(array_unique(array_map(fn (Conversation $c): string => $c->contact_id, $sorted['chats']))))->get()->keyBy('id')->all();
        $chat = fn (string $publicId): ?Conversation => $sorted['chats'][(string) PrefixedId::decode(Conversation::ID_PREFIX, $publicId)] ?? null;
        $to = array_values(array_filter(array_map(fn (string $id): ?Conversation => $sorted['why'][$id] === null ? $chat($id) : null, array_keys($sorted['why']))));
        $groups = [];
        foreach ($sorted['why'] as $publicId => $why) {
            if ($why !== null) {
                $c = $chat($publicId);
                $groups[$why][] = $c !== null && isset($contacts[$c->contact_id]) ? ['id' => $publicId, 'name' => InboxQuery::name($contacts[$c->contact_id], ($sorted['accounts'][$c->channel_account_id] ?? null)?->channel)] : null;
            }
        }
        uksort($groups, fn (string $a, string $b): int => array_search($a, BulkRecipients::REASONS, true) <=> array_search($b, BulkRecipients::REASONS, true));
        $first = $to === [] ? null : $this->first($workspace, $to[0], $contacts[$to[0]->contact_id] ?? null, $sorted['accounts'][$to[0]->channel_account_id] ?? null, $reply);
        $byNumber = array_count_values(array_map(fn (Conversation $c): string => $c->channel_account_id, $to));

        return [
            'to' => count($to), 'total' => count($sorted['why']), 'seconds' => ($first['messages'] ?? 0) * ($byNumber === [] ? 0 : max($byNumber)),
            'skipped' => array_map(fn (string $reason, array $people): array => ['reason' => $reason, 'text' => BulkRecipients::words($reason, count($people)), 'count' => count($people),
                'people' => array_values(array_filter($people))], array_keys($groups), $groups),
            'first' => $first,
            'gaps' => $this->gaps($reply->body, array_values(array_filter(array_map(fn (Conversation $c): ?Contact => $contacts[$c->contact_id] ?? null, $to)))),
            'does' => (new QuickReplySteps($workspace))->describe($reply->steps), 'version' => SendToChats::version($reply),
        ];
    }

    /**
     * Cómo va o cómo terminó, para quien lo mandó. Un mensaje que el canal rechazó después cuenta entre los que no. `total` son los chats
     * elegidos y `to`, a los que se les podía escribir al empezar: si `sent` no llega ahí, algo salió mal.
     *
     * @return array<string, mixed>
     */
    public function present(BulkSend $send, bool $seesAll): array
    {
        $ids = array_values(array_filter(array_column($send->items, 'message')));
        $failed = $ids === [] ? [] : Message::query()->whereIn('id', $ids)->whereIn('status', Undelivered::STATUSES)->get()->keyBy('id')->all();
        $accounts = ChannelAccount::query()->whereIn('id', array_values(array_unique(array_filter(array_column($send->items, 'account')))))->get()->keyBy('id')->all();
        [$groups, $missing, $sent] = [[], [], 0];
        foreach ($send->items as $id => $item) {
            foreach ($item['missing'] ?? [] as $text) {
                $missing[$text] = ($missing[$text] ?? 0) + 1;
            }
            $account = $accounts[$item['account'] ?? ''] ?? null;
            $message = $failed[$item['message'] ?? ''] ?? null;
            if ($message !== null) {
                $item = ['reason' => 'undelivered', 'detail' => DeliveryProblem::of($message, $account)['text']] + $item;
            } elseif (! isset($item['reason'])) {
                $sent += $item['state'] === BulkSend::SENT ? 1 : 0;

                continue;
            }
            $reason = $item['reason'];
            $key = $reason.'|'.($item['detail'] ?? '').'|'.($reason === 'denied' ? $account?->channel->value : '');
            $groups[$key] ??= ['reason' => $reason, 'detail' => $item['detail'] ?? null, 'channel' => $account?->channel, 'chats' => []];
            $groups[$key]['chats'][] = (string) $id;
        }
        $names = $this->names(array_merge([], ...array_values(array_map(fn (array $g): array => $g['reason'] === 'gone' ? [] : $g['chats'], $groups))), $send->user_id, $seesAll);
        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b): int => count($b['chats']) <=> count($a['chats']));

        return [
            'id' => $send->publicId(), 'status' => $send->status,
            'title' => $send->reply['title'], 'total' => $send->total, 'to' => count(array_filter($send->items, fn (array $i): bool => isset($i['account']))), 'sent' => $sent, 'waiting' => count($send->in(BulkSend::WAITING)) + count($send->in(BulkSend::SENDING)),
            'not' => array_map(fn (array $g): array => ['reason' => $g['reason'], 'text' => BulkRecipients::words($g['reason'], count($g['chats']), $g['detail'], $g['channel']), 'count' => count($g['chats']),
                'people' => array_values(array_filter(array_map(fn (string $id): ?array => $names[$id] ?? null, $g['chats'])))], $groups),
            'missing' => array_map(fn (string $text, int $count): array => ['text' => $text, 'count' => $count], array_map('strval', array_keys($missing)), $missing),
            'created_at' => $send->created_at?->toIso8601String(), 'finished_at' => $send->finished_at?->toIso8601String(),
        ];
    }

    /**
     * El nombre de cada chat y, si quien pregunta todavía lo ve, su enlace.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string|null, name: string}>
     */
    private function names(array $ids, string $userId, bool $seesAll): array
    {
        if ($ids === []) {
            return [];
        }
        $chats = Conversation::query()->whereIn('id', $ids)->get(['id', 'contact_id', 'channel_account_id']);
        $contacts = Contact::query()->whereIn('id', $chats->pluck('contact_id')->all())->get()->keyBy('id')->all();
        $channels = ChannelAccount::query()->whereIn('id', $chats->pluck('channel_account_id')->unique()->all())->get()->keyBy('id')->all();
        $visible = $seesAll ? $ids : $this->query->visible(Conversation::query(), $userId, false)->whereIn('id', $ids)->pluck('id')->all();
        $out = [];
        foreach ($chats as $c) {
            if (isset($contacts[$c->contact_id])) {
                $out[$c->id] = ['id' => in_array($c->id, $visible, true) ? $c->publicId() : null, 'name' => InboxQuery::name($contacts[$c->contact_id], ($channels[$c->channel_account_id] ?? null)?->channel)];
            }
        }

        return $out;
    }

    /**
     * Cómo le queda al primero, con sus datos: es lo que va a recibir.
     *
     * @return array{conversation_id: string, name: string, text: string, file: array{name: string, kind: string}|null, location: array<string, mixed>|null, messages: int}
     */
    private function first(Workspace $workspace, Conversation $c, ?Contact $contact, ?ChannelAccount $account, QuickReply $reply): array
    {
        try {
            $made = $this->use->compose($workspace, $contact, $account, $reply);
        } catch (InvalidArgumentException $e) {
            throw new BulkSendRefused('text', $e->getMessage());
        }
        $main = $made['text'] !== '' || $made['file'] !== null ? SendToChats::count($this->parts, $account, $made) : 0;

        return ['conversation_id' => $c->publicId(), 'name' => $contact !== null ? InboxQuery::name($contact, $account?->channel) : (string) __('Sin nombre'), 'text' => $made['text'],
            'file' => $made['file'] !== null ? ['name' => (string) $made['file']['name'], 'kind' => (string) $made['file']['kind']] : null, 'location' => $made['location'],
            'messages' => $main + ($made['location'] !== null ? 1 : 0)];
    }

    /**
     * A cuántos les falta un dato que el texto usa: a ellos les llega con ese hueco. Si la respuesta dice qué poner cuando falta
     * (`| default: 'hola'`), no hay hueco.
     *
     * @param  list<Contact>  $contacts
     * @return list<array{field: string, count: int}>
     */
    private function gaps(string $body, array $contacts): array
    {
        preg_match_all('/\{\{-?\s*contacto\.([a-z_]+)\s*(\|[^}]*)?-?\}\}/u', $body, $found, PREG_SET_ORDER);
        $out = [];
        foreach ($found as $m) {
            $columns = self::GAPS[$m[1]] ?? null;
            if ($columns === null || isset($out[$m[1]]) || str_contains($m[2] ?? '', 'default')) {
                continue;
            }
            $empty = count(array_filter($contacts, fn (Contact $c): bool => trim(implode('', array_map(fn (string $column): string => (string) $c->getAttribute($column), $columns))) === ''));
            if ($empty > 0) {
                $out[$m[1]] = ['field' => 'contacto.'.$m[1], 'count' => $empty];
            }
        }

        return array_values($out);
    }
}
