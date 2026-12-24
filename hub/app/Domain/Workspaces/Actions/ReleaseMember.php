<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Inbox\Models\ConversationMention;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Models\QueueWatch;
use App\Domain\Inbox\Support\InboxRouting;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Workspaces\Jobs\HandOverMemberWork;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Quien sale del equipo sale de todo (0.75.0): deja de ser vendedor, de recibir chats por una regla o un equipo, de atender
 * citas y de tener avisos en su navegador. Lo llama `ChangeMemberRole` en la misma transacción que lo quita, lo saque el
 * dueño, él mismo o la plataforma. Lo largo (sus leads, tareas, chats y su calendario) pasa en `HandOverMemberWork`.
 *
 * La ficha de vendedor y la de la agenda se apagan, no se borran: si vuelve, no hay que llenarlas otra vez.
 */
final class ReleaseMember
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function handle(Workspace $workspace, User $member): void
    {
        $this->current->run($workspace, function () use ($workspace, $member): void {
            LeadSeller::query()->where('user_id', $member->id)->update(['active' => false]);
            PushSubscription::query()->where('user_id', $member->id)->delete();
            InboxStatus::query()->where('user_id', $member->id)->delete();
            ConversationMention::endFor($member->id); // los chats donde la nombraron (0.88.0)
            QueueWatch::query()->where('user_id', $member->id)->delete();
            foreach (InboxTeam::query()->whereJsonContains('member_ids', $member->id)->get() as $team) {
                $team->forceFill(['member_ids' => array_values(array_diff($team->members(), [$member->id]))])->save();
            }
            $this->rules($workspace, $member);
            foreach (BookingStaff::query()->get() as $staff) {
                // Atiende con su usuario o quedó escrito solo con su correo (en ese caso los avisos le llegaban sin mirar el equipo).
                if ($staff->user_id === $member->id || ($staff->user_id === null && mb_strtolower(trim((string) $staff->email)) === mb_strtolower((string) $member->email))) {
                    $staff->forceFill(['user_id' => $member->id, 'active' => false])->save();
                }
            }
        });
        HandOverMemberWork::dispatch($workspace->id, $member->id)->afterCommit();
    }

    private function rules(Workspace $workspace, User $member): void
    {
        $fresh = Workspace::query()->whereKey($workspace->id)->lockForUpdate()->firstOrFail();
        $rules = InboxRouting::rules($fresh);
        $kept = array_values(array_filter($rules, fn (array $rule): bool => ($rule['to']['user'] ?? null) !== $member->publicId()));
        if (count($kept) === count($rules)) {
            return;
        }
        $settings = (array) ($fresh->settings ?? []);
        $settings['inbox'] = array_replace((array) ($settings['inbox'] ?? []), ['rules' => $kept]);
        $fresh->forceFill(['settings' => $settings])->save();
        $workspace->setAttribute('settings', $settings);
        $workspace->syncOriginalAttribute('settings');
    }
}
