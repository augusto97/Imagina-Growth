<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Http\LeadPresenter;
use App\Domain\Services\Leads\Listeners\ChatLeadListener;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * «Agregar al embudo» desde el chat (0.41.0, modulos.md M11 y M18): quien atiende el chat (`InboxAccess`) y usa leads
 * pone a la persona en el embudo (tienda o servicios) sin salir de la conversación. El origen es el canal del chat
 * (WhatsApp, Messenger o Instagram, como un lead de los chats) o `manual` en el chat de la web; la fuente dice que lo
 * agregó el equipo (`via: team`), así la revisión de «leads que quizá no lo son» no lo pone en duda. Si ya tiene un lead
 * abierto, lo devuelve. Un agente que no ve todos los contactos queda como dueño del lead.
 */
final class ChatLeadController
{
    public function __construct(
        private readonly InboxAccess $access,
        private readonly CurrentWorkspace $current,
        private readonly Entitlements $entitlements,
    ) {}

    /** POST inbox/conversations/{id}/lead */
    public function store(Request $request, string $conversation, LeadIntake $intake): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        Gate::authorize('ws.useLeads');
        $workspace = $this->current->get();
        abort_unless(self::offered($this->entitlements, $workspace), 403, __('El embudo de ventas no está incluido en el plan.'));
        $contact = Contact::query()->find($c->contact_id) ?? abort(404);
        if (! ContactRelationship::contactIsBusiness($contact)) {
            throw ValidationException::withMessages(['contact' => __('Esta persona está marcada como familia, equipo o proveedor: no va al embudo.')]);
        }
        $userId = InboxAccess::userId($request);
        $open = UpdateLeadBrief::openLead($contact->id);
        $created = $open === null;
        if ($open === null) {
            $channel = ChatLeadListener::channelOf($c);
            $id = $intake->capture(new LeadIntakeInput(
                workspaceId: $workspace->id, contactId: $contact->id, origin: $channel ?? 'manual', originRef: null,
                source: ['channel' => $channel ?? 'web_chat', 'via' => 'team'],
            ));
            $open = $id !== null ? Lead::query()->find($id) : null;
            if ($open === null) {
                abort(403, __('El embudo de ventas no está incluido en el plan.'));
            }
            if (! InboxAccess::seesAll() && $open->owner_id === null) {
                $open->forceFill(['owner_id' => $userId])->save();
            }
        }

        return response()->json(['lead' => LeadPresenter::panel($open, LeadController::canOpen($open, $userId))], $created ? 201 : 200);
    }

    /** ¿Se ofrece «Agregar al embudo» en este espacio de trabajo? (el plan con el módulo de servicios) */
    public static function offered(Entitlements $entitlements, Workspace $workspace): bool
    {
        return $entitlements->allows($workspace, 'services');
    }
}
