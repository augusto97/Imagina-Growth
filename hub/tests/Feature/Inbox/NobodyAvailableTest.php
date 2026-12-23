<?php

use App\Domain\Inbox\Actions\InboxPresence;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Nadie está disponible» (0.84.0): con el reparto prendido y nadie en «Disponible», los chats se quedaban sin dueño y sin
 * que nadie lo supiera. La bandeja lo dice a quien puede atenderlos, y solo cuando hay alguno esperando.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open',
        'ai_mode' => 'off', 'ai_hold' => 'handoff', 'awaiting_since' => now()->subMinutes(5), 'last_message_at' => now()]));
    $this->alone = fn (?string $userId = null): int => ($this->in)(fn () => app(InboxQuery::class)->list($this->ws->refresh(), $userId ?? $this->agent->id, true, []))['counts']['nobody'];
    $this->available = fn (string $userId, bool $on = true) => app(InboxPresence::class)->heartbeat($this->ws->id, $userId, $on);
});

it('dice cuántos chats esperan sin dueño si nadie está disponible, y se calla cuando alguien lo está', function () {
    expect(($this->alone)())->toBe(1)->and(($this->alone)($this->owner->id))->toBe(1);

    ($this->available)($this->owner->id);
    expect(($this->alone)())->toBe(0);

    ($this->available)($this->owner->id, false);
    expect(($this->alone)())->toBe(1);
});

it('no avisa si el chat tiene dueño, ya no espera o el reparto está apagado', function () {
    ($this->in)(fn () => $this->chat->update(['assignee_id' => $this->owner->id]));
    expect(($this->alone)())->toBe(0);

    ($this->in)(fn () => $this->chat->update(['assignee_id' => null, 'ai_hold' => null, 'awaiting_since' => null]));
    expect(($this->alone)())->toBe(0);

    ($this->in)(fn () => $this->chat->update(['ai_hold' => 'handoff']));
    expect(($this->alone)())->toBe(1);
    $this->ws->update(['settings' => array_replace_recursive($this->ws->settings ?? [], ['inbox' => ['auto_assign' => false]])]);
    expect(($this->alone)())->toBe(0);
});

it('a quien atiende solo no le dice nada, ni a quien no puede atender', function () {
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    expect(($this->alone)($viewer->id))->toBe(0)->and(($this->alone)())->toBe(1);

    $this->ws->users()->detach($this->agent->id);
    expect(($this->alone)($this->owner->id))->toBe(0);
});
