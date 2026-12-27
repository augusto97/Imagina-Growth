<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Inbox\Support\SentAnswer;
use App\Domain\Messaging\Email\Mailbox\SuggestedReply;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * «Deshacer un envío» (0.88.0, `HeldSends`): guardar lo que se mandó desde el editor, soltarlo a su hora y deshacerlo. Cada quien maneja
 * lo suyo: los demás no ven lo que todavía no ha salido. Soltar y deshacer valen aunque el chat ya no esté a la vista de esa persona (se lo
 * pasaron a otra en esos segundos): lo mandó cuando sí.
 */
final class HeldSendController
{
    public function __construct(private readonly InboxAccess $access, private readonly HeldSends $held, private readonly CurrentWorkspace $current) {}

    /** POST inbox/conversations/{id}/held {client_id, seconds, items, keep_ai?} */
    public function store(Request $request, string $conversation): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $userId = InboxAccess::userId($request);
        // Se repite porque la respuesta de antes se perdió: dice cómo va, aunque en esos segundos el chat haya pasado a otra persona.
        $known = is_string($request->input('client_id')) ? HeldSends::find($request->input('client_id'), $userId) : null;
        if ($known !== null) {
            return $this->answer($request, $known, 201);
        }
        $c = $this->access->open($request, $conversation); // también quien solo entró porque lo nombraron (§3)
        $data = $request->validate([
            // El de su primera parte: si se manda por el camino directo con el mismo, el hub no lo repite.
            'client_id' => ['required', 'uuid', 'same:items.0.client_id'],
            'seconds' => ['required', 'integer', Rule::in(HeldSends::SECONDS)],
            'keep_ai' => ['sometimes', 'boolean'],
            // La respuesta rápida que se usó (§2.3): lo que hace con el chat, cuando salga.
            'quick_reply_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.HeldSends::MAX_ITEMS],
            'items.*.type' => ['required', Rule::in(['text', 'media', 'location'])],
            'items.*.client_id' => ['required', 'uuid', 'distinct'],
            // Sin tope aquí, como en `InboxController::send`: cuánto cabe depende del canal.
            'items.*.text' => ['required_if:items.*.type,text', 'nullable', 'string'],
            'items.*.upload_id' => ['required_if:items.*.type,media', 'nullable', 'string', 'max:40'],
            // Un correo (0.96.0): más archivos y a quién va en copia. Lo revisa `MailDraft`, que dice cuál corregir.
            'items.*.files' => ['sometimes', 'nullable', 'array', 'max:10'],
            'items.*.files.*' => ['string', 'max:40'],
            'items.*.cc' => ['sometimes', 'nullable', 'array', 'max:10'],
            'items.*.cc.*' => ['array:email,name'],
            'items.*.cc.*.email' => ['required', 'string', 'max:254'],
            'items.*.cc.*.name' => ['nullable', 'string', 'max:200'],
            'items.*.reply_to' => ['nullable', 'string', 'max:40'],
            'items.*.draft_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'items.*.location' => ['required_if:items.*.type,location', 'nullable', 'array:lat,lng,name,address'],
            'items.*.location.lat' => ['required_with:items.*.location', 'numeric', 'between:-90,90'],
            'items.*.location.lng' => ['required_with:items.*.location', 'numeric', 'between:-180,180'],
            'items.*.location.name' => ['nullable', 'string', 'max:200'],
            'items.*.location.address' => ['nullable', 'string', 'max:200'],
        ]);
        // Quien solo entró porque lo nombraron responde, y nada más: el chat lo mueve quien lo lleva (como en `InboxController::send`).
        $replyId = ChatAccess::carries($c, $userId, InboxAccess::seesAll()) ? $data['quick_reply_id'] ?? null : null;
        $draft = $data['items'][0]['draft_id'] ?? null;
        try {
            SuggestedReply::claim($c, $draft, $data['client_id']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        try {
            $row = $this->held->hold($c, $userId, $data['client_id'], (int) $data['seconds'], array_values($data['items']), (bool) ($data['keep_ai'] ?? false), $replyId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            SuggestedReply::settled($c, $draft);
        }
        if (is_array($row)) {
            [$body, $code] = SentAnswer::of($this->current->get(), $c, $row);

            return response()->json($body, $code);
        }

        return $this->answer($request, $row, 201);
    }

    /** POST inbox/conversations/{id}/held/{client_id}/release {again?}: `again` manda uno que no había podido salir. */
    public function release(Request $request, string $conversation, string $client): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $request->validate(['again' => ['sometimes', 'boolean']]);
        $userId = InboxAccess::userId($request);
        $row = HeldSends::find($client, $userId);
        abort_if($row === null, 404);

        return $this->answer($request, $this->held->release($row, $userId, (bool) ($data['again'] ?? false)));
    }

    /** POST inbox/conversations/{id}/held/{client_id}/undo: devuelve lo que había escrito, o `sent` o `releasing` si ya iba en camino. */
    public function undo(Request $request, string $conversation, string $client): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $userId = InboxAccess::userId($request);
        // Si no ha llegado, queda la marca para que no entre: eso sí pide ver el chat.
        $row = $this->held->undo($client, $userId, null) ?? $this->held->undo($client, $userId, $this->access->open($request, $conversation));
        abort_if($row === null, 409);

        return $this->answer($request, $row);
    }

    private function answer(Request $request, HeldSend $row, int $code = 200): JsonResponse
    {
        if ($row->status === 'sent' && $row->quick_reply_id !== null && $row->did === null) {
            $row = $this->held->release($row, InboxAccess::userId($request)); // ya había salido: qué hizo la respuesta rápida, sin repetirlo
        }
        if ($row->did === null) {
            return response()->json(['data' => HeldSends::present($row)], $code);
        }
        // Lo que además hizo la respuesta rápida, para decirlo con «Deshacer», y si el chat ya no le aparece (se lo pasó a otra persona).
        $c = Conversation::query()->find($row->conversation_id);

        return response()->json(['data' => HeldSends::present($row) + ['steps' => $row->did + ['gone' => $c === null || ! $this->access->sees($request, $c)]]], $code);
    }
}
