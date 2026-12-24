<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\Actions\BulkChats;
use App\Domain\Inbox\Actions\SendToChats;
use App\Domain\Inbox\Incidents\IncidentChats;
use App\Domain\Inbox\Incidents\Models\ChatIncident;
use App\Domain\Inbox\Models\BulkSend;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Queries\BulkSendView;
use App\Domain\Inbox\Support\BulkSendRefused;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Una respuesta rápida con mensaje a varios chats (0.88.0, docs/diseno/equipo-en-orden.md §2.3, `Actions\SendToChats`): verla antes, enviarla,
 * seguirla y pararla. Un envío es de quien lo mandó: nadie más lo ve ni lo para.
 */
final class InboxBulkSendController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly BulkSendView $view) {}

    /**
     * POST inbox/bulk-sends/preview {quick_reply_id, conversations[≤50], seen?}: a quién le llega, a quién no y cómo le queda al primero. O
     * {incident, text}, «Responderles a todos» los que escriben por lo mismo (0.93.0): los chats los pone el hub.
     */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $this->validated($request, []);
        try {
            return response()->json($this->view->preview($this->current->get(), InboxAccess::userId($request), InboxAccess::seesAll(), $data['reply'], $data['conversations'], $data['seen']));
        } catch (BulkSendRefused $e) {
            return self::refused($e);
        }
    }

    /**
     * POST inbox/bulk-sends {quick_reply_id, conversations, seen?, key, version?} o {incident, text, key, version?}: empieza y responde de una vez; con la misma `key`, el mismo
     * envío. `version` es la de `preview`: si cambiaron la respuesta, 409.
     */
    public function store(Request $request, SendToChats $sends): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $data = $this->validated($request, ['key' => ['required', 'uuid'], 'version' => ['sometimes', 'nullable', 'string', 'max:40']]);
        try {
            $send = $sends->start(InboxAccess::userId($request), InboxAccess::seesAll(), $data['reply'], $data['conversations'], $data['seen'], $data['key'], $data['version'] ?? null);
        } catch (BulkSendRefused $e) {
            return self::refused($e);
        } catch (LockTimeoutException) {
            return response()->json(['message' => __('Todavía estamos en eso. Espera unos segundos y mira la lista.')], 409);
        }

        return response()->json(['send' => $this->view->present($send, InboxAccess::seesAll())], $send->wasRecentlyCreated ? 201 : 200);
    }

    /** GET inbox/bulk-sends: el último de quien pregunta, si es de hoy, o null. */
    public function latest(Request $request): JsonResponse
    {
        Gate::authorize('ws.useInbox');
        $send = BulkSend::query()->where('user_id', InboxAccess::userId($request))->where('created_at', '>=', now()->subDay())->orderByDesc('created_at')->orderByDesc('id')->first();

        return response()->json(['send' => $send !== null ? $this->view->present($send, InboxAccess::seesAll()) : null]);
    }

    /** GET inbox/bulk-sends/{ibs}: uno suyo (el enlace de un aviso). */
    public function show(Request $request, string $send): JsonResponse
    {
        return response()->json(['send' => $this->view->present($this->find($request, $send), InboxAccess::seesAll())]);
    }

    /** POST inbox/bulk-sends/{ibs}/stop: lo que ya salió queda; lo demás no sale. */
    public function stop(Request $request, string $send, SendToChats $sends): JsonResponse
    {
        return response()->json(['send' => $this->view->present($sends->stop($this->find($request, $send)), InboxAccess::seesAll())]);
    }

    private function find(Request $request, string $publicId): BulkSend
    {
        Gate::authorize('ws.useInbox');
        $send = BulkSend::findByPublicId($publicId);
        abort_if($send === null || $send->user_id !== InboxAccess::userId($request), 404);

        return $send;
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array{reply: QuickReply, conversations: list<string>, seen: array<string, string|null>, key: string, version?: string|null}
     */
    private function validated(Request $request, array $more): array
    {
        if ($request->has('incident')) {
            return $this->toIncident($request, $more);
        }
        $data = $request->validate($more + [
            'quick_reply_id' => ['required', 'string', 'max:40'],
            'conversations' => ['required', 'array', 'min:1', 'max:'.BulkChats::MAX],
            'conversations.*' => ['string', 'max:40'],
            'seen' => ['sometimes', 'array', 'max:'.BulkChats::MAX],
            'seen.*' => ['nullable', 'string', 'max:40'],
        ]);
        $reply = QuickReply::findByPublicId((string) $data['quick_reply_id'])
            ?? throw ValidationException::withMessages(['quick_reply_id' => __('Esa respuesta rápida ya no existe. Actualiza la página y elige otra.')]);
        if (! $reply->hasMessage()) {
            throw ValidationException::withMessages(['quick_reply_id' => __('Esa respuesta no lleva mensaje: no hay nada que enviar.')]);
        }

        return ['reply' => $reply, 'conversations' => array_values($data['conversations']), 'seen' => array_map(fn ($id): ?string => PrefixedId::decode(User::ID_PREFIX, $id), (array) ($data['seen'] ?? [])),
            'key' => (string) ($data['key'] ?? '')] + (isset($data['version']) ? ['version' => (string) $data['version']] : []);
    }

    /**
     * «Responderles a todos» (0.93.0): los que escriben por ese problema y puede ver quien lo manda, los últimos primero, con el mensaje que
     * escribió. Las reglas son las de siempre.
     *
     * @param  array<string, mixed>  $more
     * @return array{reply: QuickReply, conversations: list<string>, seen: array<string, string|null>, key: string, version?: string|null}
     */
    private function toIncident(Request $request, array $more): array
    {
        $data = $request->validate($more + ['incident' => ['required', 'string', 'max:40'], 'text' => ['required', 'string', 'max:'.IncidentChats::TEXT_MAX]],
            ['text.required' => __('Escribe qué les quieres decir.'), 'text.max' => __('Escríbelo más corto: caben :max letras.', ['max' => IncidentChats::TEXT_MAX])]);
        $incident = ChatIncident::findByPublicId((string) $data['incident']) ?? abort(404);
        $chats = IncidentChats::latest($incident->id, InboxAccess::userId($request), InboxAccess::seesAll());
        if ($chats === []) {
            throw ValidationException::withMessages(['incident' => __('No tienes ninguno de esos chats en tu bandeja.')]);
        }
        $reply = (new QuickReply)->forceFill(['workspace_id' => $incident->workspace_id, 'title' => mb_substr($incident->name(), 0, 120), 'body' => trim((string) $data['text'])]);
        $reply->incident = $incident->id;

        return ['reply' => $reply, 'conversations' => array_keys($chats), 'seen' => $chats, 'key' => (string) ($data['key'] ?? '')] + (isset($data['version']) ? ['version' => (string) $data['version']] : []);
    }

    private static function refused(BulkSendRefused $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], $e->status);
    }
}
