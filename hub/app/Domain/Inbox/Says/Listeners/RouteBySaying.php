<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Listeners;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Says\Events\SaysRead;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\RoutingPhrases;
use App\Domain\Inbox\Says\SaysRouting;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Se leyó lo que escribió una persona (0.93.0): el chat que esperaba eso para repartirse va a quien le toca, y el que ya se había repartido
 * (empezó con un «hola») pasa a quien diga la regla **si nadie del equipo lo ha atendido** (`AssignConversation::bySaying`).
 */
final class RouteBySaying
{
    public function __construct(private readonly AssignConversation $assign, private readonly CurrentWorkspace $current) {}

    public function handle(SaysRead $event): void
    {
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $event): void {
            $conversation = Conversation::query()->find($event->conversationId);
            if ($conversation === null) {
                return;
            }
            $held = SaysRouting::release($conversation);
            if ($held !== null) {
                $this->assign->auto($conversation, reopened: $held['reopened']);

                return;
            }
            $mine = array_map(Phrase::key(...), $event->said === [] ? [] : RoutingPhrases::of(InboxRouting::rules($workspace)));
            if (array_intersect($mine, array_map(strval(...), array_keys($event->said))) !== []
                && ContactRelationship::contactFlags(Contact::query()->find($conversation->contact_id))['alerts']) {
                $this->assign->bySaying($conversation);
            }
        });
    }
}
