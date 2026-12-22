<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Access\BookingAccessLinks;
use App\Domain\Bookings\Access\SendAccessLink;
use App\Domain\Bookings\Models\BookingAccessLink;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * El enlace personal de alguien, desde el panel (0.79.0, docs/diseno/acciones-chat-citas-pago.md §5.3): crearlo, mandarlo por
 * su chat o a su correo, y anularlo. La dirección solo viene en la respuesta que lo crea.
 */
final class BookingAccessLinkController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly BookingAccessLinks $links, private readonly SendAccessLink $send) {}

    /**
     * POST bookings/access-links `{contact, via?: chat|email, conversation?}` — `sent_via` null: no salió (o no se pidió), hay
     * que copiarlo.
     */
    public function store(Request $request, InboxAccess $inbox): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'contact' => ['required', 'string', 'max:40'],
            'via' => ['sometimes', 'nullable', Rule::in(['chat', 'email'])],
            'conversation' => ['required_if:via,chat', 'nullable', 'string', 'max:40'],
        ]);
        $contact = ContactAccess::find($data['contact']);
        $via = $data['via'] ?? null;
        $chat = $via === 'chat' ? $inbox->find($request, (string) $data['conversation']) : null;
        // El enlace de una persona nunca sale por el chat de otra.
        abort_if($chat !== null && $chat->contact_id !== $contact->id, 404);

        $workspace = $this->current->get();
        $user = (string) $request->user()?->getAuthIdentifier();
        ['link' => $link, 'url' => $url] = $this->links->create($workspace, $contact, $chat !== null ? 'chat' : 'team', $user);
        $sent = match (true) {
            $chat !== null => $this->send->byChat($workspace, $chat, $contact, $link, $url, $user),
            $via === 'email' => $this->send->byEmail($workspace, $contact, $link, $url),
            default => false,
        };

        return response()->json(['id' => $link->publicId(), 'url' => $url, 'expires_at' => $link->expires_at->toIso8601ZuluString(), 'sent_via' => $sent ? $via : null], 201);
    }

    /** DELETE bookings/access-links/{link} — deja de servir; no pide el módulo del plan. */
    public function destroy(string $link): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $model = BookingAccessLink::findByPublicId($link) ?? abort(404);
        ContactAccess::find((Contact::query()->find($model->contact_id) ?? abort(404))->publicId());
        $this->links->revoke($model);

        return response()->json(null, 204);
    }
}
