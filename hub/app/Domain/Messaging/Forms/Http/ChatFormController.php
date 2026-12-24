<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Forms\Http;

use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Messaging\Forms\Actions\SendChatForm;
use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Forms\Support\ChatForms;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Formulario» en el chat (0.52.0, modulos.md M11): qué se puede mandar en este chat y mandarlo. Puede quien atiende el
 * chat (`InboxAccess`: `useInbox` y, si no ve todo, solo sus chats).
 */
final class ChatFormController
{
    public function __construct(private readonly InboxAccess $access) {}

    /** GET whatsapp-forms — los formularios del negocio, para una automatización o el botón de una plantilla (0.81.0). */
    public function catalog(ChatForms $forms, CurrentWorkspace $current): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json(['data' => $forms->catalog($current->get())]);
    }

    /** GET inbox/conversations/{id}/forms */
    public function options(Request $request, string $conversation, ChatForms $forms): JsonResponse
    {
        $c = $this->access->open($request, $conversation);

        return response()->json(['data' => $forms->options(Workspace::query()->findOrFail($c->workspace_id), $c)]);
    }

    /** POST inbox/conversations/{id}/forms {kind, source_id, client_id?} */
    public function send(Request $request, string $conversation, SendChatForm $send): JsonResponse
    {
        $c = $this->access->open($request, $conversation);
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(ChatForms::KINDS)],
            'source_id' => ['required', 'string', 'max:40'],
            'client_id' => ['nullable', 'string', 'max:64'],
        ]);
        try {
            $result = $send->handle($c, (string) $data['kind'], (string) $data['source_id'], InboxAccess::userId($request), $data['client_id'] ?? null);
        } catch (ChatFormFailed $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'errors' => ['form' => [$e->getMessage()]]], 422);
        }

        return response()->json(['data' => $result]);
    }
}
