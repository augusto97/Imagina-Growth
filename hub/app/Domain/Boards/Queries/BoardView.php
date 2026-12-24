<?php

declare(strict_types=1);

namespace App\Domain\Boards\Queries;

use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lo que ve una persona de los tableros (0.43.0): solo los compartidos y los suyos, y en ellos solo a las personas que
 * su rol le deja ver (`ContactAccess::scope`: un asesor ve a las de sus chats y a las que agregó a mano). Cada tarjeta
 * trae el nombre y el último chat que puede abrir (canal, si espera respuesta y quién lo tiene).
 */
final class BoardView
{
    public function __construct(private readonly InboxQuery $inbox) {}

    /** @return list<array<string, mixed>> */
    public function list(string $userId): array
    {
        $boards = ContactBoard::visibleTo(ContactBoard::query(), $userId)->orderBy('created_at')->limit(ContactBoard::MAX_PER_WORKSPACE)->get();
        $counts = [];
        if ($boards->isNotEmpty()) {
            $rows = self::visibleCards(ContactBoardCard::query()->whereIn('board_id', $boards->modelKeys()))
                ->groupBy('board_id', 'column_key')->selectRaw('board_id, column_key, COUNT(*) AS n')->get();
            foreach ($rows as $r) {
                $counts[(string) $r->getAttribute('board_id')][(string) $r->getAttribute('column_key')] = (int) $r->getAttribute('n');
            }
        }

        return array_values($boards->map(fn (ContactBoard $b): array => $this->summary($b, $userId, $counts[$b->id] ?? []))->all());
    }

    /**
     * El tablero con las primeras `$top` tarjetas de cada columna (`$more`: las de las que se abrieron con «Ver más») y cuántas
     * hay de verdad en cada una (0.84.0, C29): se vuelve a pedir cada 20 segundos y con 2.000 personas eran 731 KB cada vez.
     *
     * @param  array<string, int>  $more  por la clave de la columna
     * @return array<string, mixed>
     */
    public function show(ContactBoard $board, string $userId, int $top = ContactBoardCard::MAX_PER_BOARD, array $more = []): array
    {
        $placed = self::visibleCards(ContactBoardCard::query()->where('board_id', $board->id))->select('contact_board_cards.*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY column_key ORDER BY position, id) AS place, COUNT(*) OVER (PARTITION BY column_key) AS in_column');
        $cards = ContactBoardCard::query()->fromSub($placed, 'contact_board_cards')
            ->where(function (Builder $q) use ($top, $more): void {
                $q->where('place', '<=', $top);
                foreach ($more as $column => $n) {
                    $q->orWhere(fn (Builder $w) => $w->where('column_key', (string) $column)->where('place', '<=', $n));
                }
            })->orderBy('position')->orderBy('id')->get();
        $counts = [];
        foreach ($cards as $card) {
            $counts[$card->column_key] = (int) $card->getAttribute('in_column');
        }
        $contactIds = array_values(array_unique(array_map(fn (ContactBoardCard $c) => $c->contact_id, $cards->all())));
        $contacts = $contactIds === [] ? collect() : Contact::query()->whereIn('id', $contactIds)->get(['id', 'first_name', 'last_name', 'phone'])->keyBy('id');
        $chats = $this->latestChats($contactIds, $userId);
        $people = array_values(array_unique(array_filter(array_merge(
            array_map(fn (ContactBoardCard $c) => $c->moved_by, $cards->all()),
            array_map(fn (array $c) => $c['assignee_id'], $chats),
        ))));
        $names = $people === [] ? [] : User::query()->whereIn('id', $people)->pluck('name', 'id')->all();
        $byColumn = [];
        foreach ($cards as $card) {
            $contact = $contacts->get($card->contact_id);
            $chat = $chats[$card->contact_id] ?? null;
            $name = $contact instanceof Contact ? $contact->displayName() : '';
            $byColumn[$card->column_key][] = [
                'id' => $card->publicId(),
                'contact' => [
                    'id' => PrefixedId::encode(Contact::ID_PREFIX, $card->contact_id),
                    'name' => $name !== '' ? $name : null,
                    // Sin nombre, el teléfono (enmascarado para quien no exporta) para reconocerla.
                    'phone' => $name === '' && $contact instanceof Contact ? ContactAccess::phone($contact->phone !== null ? (string) $contact->phone : null) : null,
                ],
                'chat' => $chat === null ? null : [
                    'id' => $chat['id'], 'channel' => $chat['channel'], 'status' => $chat['status'], 'last_message_at' => $chat['last_message_at'],
                    'awaiting' => $chat['awaiting'], 'unread' => $chat['unread'],
                    'assignee' => $chat['assignee_id'] !== null ? ($names[$chat['assignee_id']] ?? null) : null,
                ],
                'moved_at' => $card->moved_at?->toIso8601String(),
                'moved_by' => $card->moved_by !== null ? ($names[$card->moved_by] ?? null) : null,
            ];
        }
        $summary = $this->summary($board, $userId, $counts);
        $summary['columns'] = array_map(fn (array $c): array => $c + ['cards' => $byColumn[$c['key']] ?? []], $summary['columns']);

        return $summary;
    }

    /**
     * Los tableros que ve la persona, para el chat: dónde está esta persona en cada uno.
     *
     * @return list<array<string, mixed>>
     */
    public function forContact(string $contactId, string $userId): array
    {
        $boards = ContactBoard::visibleTo(ContactBoard::query(), $userId)->orderBy('created_at')->limit(ContactBoard::MAX_PER_WORKSPACE)->get();
        $cards = $boards->isEmpty() ? collect() : ContactBoardCard::query()->where('contact_id', $contactId)->whereIn('board_id', $boards->modelKeys())->get()->keyBy('board_id');

        return array_values($boards->map(function (ContactBoard $b) use ($cards): array {
            $card = $cards->get($b->id);

            return [
                'id' => $b->publicId(),
                'name' => $b->name,
                'columns' => array_values(array_map(fn (array $c) => ['key' => $c['key'], 'label' => $c['label'], 'color' => $c['color']], (array) $b->columns)),
                'card' => $card instanceof ContactBoardCard ? ['id' => $card->publicId(), 'column' => $card->column_key] : null,
            ];
        })->all());
    }

    /**
     * @param  array<string, int>  $counts  por columna
     * @return array<string, mixed>
     */
    private function summary(ContactBoard $b, string $userId, array $counts): array
    {
        return [
            'id' => $b->publicId(),
            'name' => $b->name,
            'shared' => $b->shared,
            'mine' => $b->created_by === $userId,
            'can_edit' => $b->editableBy($userId),
            'columns' => array_values(array_map(fn (array $c): array => [
                'key' => $c['key'], 'label' => $c['label'], 'color' => $c['color'], 'count' => (int) ($counts[$c['key']] ?? 0),
            ], (array) $b->columns)),
            'total' => array_sum(array_map(fn (array $c) => (int) ($counts[$c['key']] ?? 0), (array) $b->columns)),
        ];
    }

    /**
     * Solo las tarjetas de personas que el rol deja ver.
     *
     * @param  Builder<ContactBoardCard>  $query
     * @return Builder<ContactBoardCard>
     */
    public static function visibleCards(Builder $query): Builder
    {
        $contacts = Contact::query()->select('contacts.id')->whereNull('contacts.merged_into_id');
        ContactAccess::scope($contacts);

        return $query->whereIn('contact_id', $contacts->toBase());
    }

    /**
     * El último chat de cada persona que esta persona puede abrir.
     *
     * @param  list<string>  $contactIds
     * @return array<string, array{id: string, channel: string|null, status: string, last_message_at: string|null, awaiting: bool, unread: int, assignee_id: string|null}>
     */
    private function latestChats(array $contactIds, string $userId): array
    {
        if ($contactIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($contactIds, 500) as $chunk) {
            $rows = $this->inbox->visible(Conversation::query(), $userId, InboxAccess::seesAll())
                ->whereIn('contact_id', $chunk)->orderByDesc('last_message_at')
                ->get(['id', 'contact_id', 'channel_account_id', 'status', 'last_message_at', 'awaiting_since', 'person_since', 'ai_hold', 'unread_count', 'assignee_id']);
            $accounts = DB::table('channel_accounts')->where('workspace_id', app(CurrentWorkspace::class)->id())->whereIn('id', $rows->pluck('channel_account_id')->unique()->values()->all())->pluck('channel', 'id')->all();
            foreach ($rows as $c) {
                if (isset($out[$c->contact_id])) {
                    continue;
                }
                $out[$c->contact_id] = [
                    'id' => $c->publicId(),
                    'channel' => isset($accounts[$c->channel_account_id]) ? (string) $accounts[$c->channel_account_id] : null,
                    'status' => (string) $c->status,
                    'last_message_at' => $c->last_message_at?->toIso8601String(),
                    'awaiting' => WaitingChats::clock($c) !== null,
                    'unread' => (int) $c->unread_count,
                    'assignee_id' => $c->assignee_id,
                ];
            }
        }

        return $out;
    }
}
