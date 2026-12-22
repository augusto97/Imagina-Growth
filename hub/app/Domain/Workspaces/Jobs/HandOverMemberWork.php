<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Jobs;

use App\Domain\Bookings\Calendars\StaffCalendar;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Actions\AssignLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Lo que tenía a su cargo quien salió del equipo (0.75.0, `ReleaseMember`): sus leads abiertos pasan a otra persona por la
 * regla de asignación del negocio (o quedan sin vendedor si está apagada o no hay más), con sus tareas; sus chats abiertos
 * vuelven a «Sin asignar» y su calendario se desconecta. Los leads ganados y perdidos se quedan con su nombre: son historia.
 * Se puede repetir; si la persona volvió antes de correr, no hace nada.
 */
final class HandOverMemberWork implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public string $workspaceIdValue, public string $userId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(AssignLead $assign, AssignConversation $chats, StaffCalendar $calendars): void
    {
        if (TeamMembership::has($this->workspaceIdValue, $this->userId)) {
            return;
        }
        $settings = LeadSettings::for($this->workspaceIdValue);
        /** @var array<string, string|null> $names */
        $names = [];
        Lead::query()->where('owner_id', $this->userId)->whereNull('won_at')->whereNull('lost_at')->chunkById(200, function ($leads) use ($assign, $settings, &$names): void {
            foreach ($leads as $lead) {
                $to = $assign->handle($lead, $settings);
                $names[$to ?? ''] ??= $to !== null ? User::query()->whereKey($to)->value('name') : null;
                $lead->forceFill(['owner_id' => $to])->save();
                LeadActivity::log($lead, 'owner', 'system', ['from' => 'usr_'.$this->userId, 'to' => $to !== null ? 'usr_'.$to : null, 'to_name' => $names[$to ?? '']]);
                LeadTask::query()->where('lead_id', $lead->id)->where('owner_id', $this->userId)->where('status', 'open')->update(['owner_id' => $to]);
            }
        });
        LeadTask::query()->where('owner_id', $this->userId)->where('status', 'open')->update(['owner_id' => null]);

        Conversation::query()->where('assignee_id', $this->userId)->where('status', 'open')->chunkById(200, function ($rows) use ($chats): void {
            foreach ($rows as $conversation) {
                $chats->assign($conversation, null, 'system');
            }
        });

        // Las citas de los clientes ya no se copian a su calendario personal.
        foreach (BookingStaff::query()->where('user_id', $this->userId)->whereNotNull('calendar')->get() as $staff) {
            try {
                if ($staff->calendarConnected()) {
                    $calendars->disconnect($staff);
                }
            } catch (Throwable $e) {
                report($e);
            }
            $staff->forceFill(['calendar' => null])->save();
        }
    }
}
