<?php

declare(strict_types=1);

namespace App\Domain\Boards\Http;

use App\Domain\Boards\Actions\PlaceCard;
use App\Domain\Boards\Actions\SaveBoard;
use App\Domain\Boards\Models\ContactBoard;
use App\Domain\Boards\Models\ContactBoardCard;
use App\Domain\Boards\Queries\BoardView;
use App\Domain\Boards\Support\BoardColumns;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Tableros con columnas propias (0.43.0, modulos.md M11): verlos, armarlos y mover personas (`ws.useInbox`). Cambiar el
 * nombre, las columnas o borrar un tablero: quien lo creó o quien administra la bandeja. Un tablero que no es compartido
 * solo existe para quien lo creó (para los demás, 404). Solo se ven y se mueven las personas que el rol deja ver.
 */
final class BoardController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly BoardView $view,
        private readonly SaveBoard $save,
        private readonly PlaceCard $place,
    ) {}

    /** GET boards */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');

        return response()->json([
            'data' => $this->view->list(self::user($request)),
            'limits' => ['boards' => ContactBoard::MAX_PER_WORKSPACE, 'columns' => BoardColumns::MAX, 'label' => BoardColumns::LABEL_MAX,
                'name' => ContactBoard::NAME_MAX, 'cards' => ContactBoardCard::MAX_PER_BOARD],
            'colors' => BoardColumns::COLORS,
            'can_manage_all' => Gate::allows('ws.manageInbox'),
        ]);
    }

    /** POST boards {name, columns[{label, color?}], shared?} */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $this->validated($request);
        $board = $this->save->create($this->current->id(), self::user($request), (string) $data['name'], $data['columns'], (bool) ($data['shared'] ?? true));

        return response()->json($this->view->show($board, self::user($request)), 201);
    }

    /**
     * GET boards/{id}?top=50&more[clave]=100: las primeras `top` tarjetas de cada columna y más de las que se abrieron con
     * «Ver más». Sin `top` van todas. Con el mismo `ETag`, 304 sin cuerpo: el navegador usa lo que ya tiene (0.84.0).
     */
    public function show(Request $request, string $board): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $cards = ['integer', 'min:1', 'max:'.ContactBoardCard::MAX_PER_BOARD];
        $data = $request->validate(['top' => ['sometimes', ...$cards], 'more' => ['sometimes', 'array', 'max:'.BoardColumns::MAX], 'more.*' => $cards]);
        $response = response()->json($this->view->show($this->find($request, $board), self::user($request),
            (int) ($data['top'] ?? ContactBoardCard::MAX_PER_BOARD), array_map('intval', (array) ($data['more'] ?? []))));
        $response->setEtag(hash('xxh128', (string) $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }

    /** PUT boards/{id} {name, columns[{key?, label, color?}], shared?, move_to?{clave: clave}} */
    public function update(Request $request, string $board): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = $this->editable($request, $board);
        $data = $this->validated($request, true);
        $moveTo = array_filter(array_map(fn ($v) => is_string($v) ? $v : null, (array) ($data['move_to'] ?? [])), fn ($v) => $v !== null);
        $saved = $this->save->update($model, self::user($request), (string) $data['name'], $data['columns'], (bool) ($data['shared'] ?? $model->shared), $moveTo);

        return response()->json($this->view->show($saved, self::user($request)));
    }

    /** DELETE boards/{id}: con sus tarjetas (las personas no se tocan). */
    public function destroy(Request $request, string $board): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $this->save->delete($this->editable($request, $board), self::user($request));

        return response()->json(['ok' => true]);
    }

    /** POST boards/{id}/cards {contact_id, column, index?}: la agrega o, si ya estaba, la mueve. */
    public function place(Request $request, string $board): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = $this->find($request, $board);
        $data = $request->validate([
            'contact_id' => ['required', 'string', 'max:40'],
            'column' => ['required', 'string', 'max:16'],
            'index' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $contact = ContactAccess::find((string) $data['contact_id']);
        abort_if($contact->getAttribute('merged_into_id') !== null, 404);
        $card = $this->place->handle($model, $contact->id, (string) $data['column'], isset($data['index']) ? (int) $data['index'] : null, self::user($request));

        return response()->json(['id' => $card->publicId(), 'column' => $card->column_key], 201);
    }

    /** PUT boards/{id}/cards/{card} {column, index?} */
    public function move(Request $request, string $board, string $card): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = $this->find($request, $board);
        $row = $this->card($model, $card);
        $data = $request->validate([
            'column' => ['required', 'string', 'max:16'],
            'index' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $moved = $this->place->handle($model, $row->contact_id, (string) $data['column'], isset($data['index']) ? (int) $data['index'] : null, self::user($request));

        return response()->json(['id' => $moved->publicId(), 'column' => $moved->column_key]);
    }

    /** DELETE boards/{id}/cards/{card}: la saca del tablero. */
    public function remove(Request $request, string $board, string $card): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $model = $this->find($request, $board);
        $this->place->remove($model, $this->card($model, $card), self::user($request));

        return response()->json(['ok' => true]);
    }

    /** Un tablero que la persona ve (compartido o suyo), o 404. */
    public static function visible(Request $request, string $publicId): ContactBoard
    {
        $id = PrefixedId::decode(ContactBoard::ID_PREFIX, $publicId);

        return ContactBoard::visibleTo(ContactBoard::query(), self::user($request))->whereKey($id ?? '-')->first() ?? abort(404);
    }

    private function find(Request $request, string $publicId): ContactBoard
    {
        return self::visible($request, $publicId);
    }

    private function editable(Request $request, string $publicId): ContactBoard
    {
        $board = $this->find($request, $publicId);
        abort_unless($board->editableBy(self::user($request)), 403, __('Solo quien creó el tablero o quien administra la bandeja puede cambiarlo.'));

        return $board;
    }

    /** Una tarjeta del tablero de una persona que el rol deja ver, o 404. */
    private function card(ContactBoard $board, string $publicId): ContactBoardCard
    {
        $id = PrefixedId::decode(ContactBoardCard::ID_PREFIX, $publicId);
        $card = ContactBoardCard::query()->where('board_id', $board->id)->whereKey($id ?? '-')->first() ?? abort(404);
        $visible = Contact::query()->whereKey($card->contact_id)->whereNull('merged_into_id');
        ContactAccess::scope($visible);
        abort_unless($visible->exists(), 404);

        return $card;
    }

    /** @return array{name: string, columns: list<array<string, mixed>>, shared?: bool, move_to?: array<string, mixed>} */
    private function validated(Request $request, bool $update = false): array
    {
        /** @var array{name: string, columns: list<array<string, mixed>>, shared?: bool, move_to?: array<string, mixed>} */
        return $request->validate([
            'name' => ['required', 'string', 'max:'.ContactBoard::NAME_MAX],
            'columns' => ['required', 'array', 'min:1', 'max:'.BoardColumns::MAX],
            'columns.*' => ['array'],
            'columns.*.key' => ['sometimes', 'nullable', 'string', 'max:16'],
            'columns.*.label' => ['required', 'string', 'max:'.BoardColumns::LABEL_MAX],
            'columns.*.color' => ['sometimes', 'nullable', 'string', 'max:12'],
            'shared' => ['sometimes', 'boolean'],
        ] + ($update ? ['move_to' => ['sometimes', 'array', 'max:'.BoardColumns::MAX], 'move_to.*' => ['nullable', 'string', 'max:16']] : []));
    }

    private static function user(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
