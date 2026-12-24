<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\BroughtLeads;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Los leads abiertos de los que nadie quedó de hacer nada (0.92.0, docs/diseno/venta-en-el-chat.md §5): sin próximo paso, sin tarea, sin cita, sin un
 * mensaje por contestar y quietos desde hace un día. Es una sola definición para la señal de la tarjeta y para el filtro. Solo se dice en los
 * negocios que trabajan con tareas o próximos pasos: en los demás, todas las tarjetas la tendrían. Por lo mismo, uno que vino en un archivo de
 * otro programa cuenta desde que alguien lo atiende aquí (`BroughtLeads::attendedHere`).
 */
final class IdleLeads
{
    private const QUIET_HOURS = 24;

    /** Quien usó tareas en este tiempo, las usa. */
    private const USED_DAYS = 60;

    /**
     * @param  Collection<int, Lead>  $leads
     * @return array<string, int> los que no tienen nada pendiente, por su id
     */
    public static function among(string $workspaceId, Collection $leads): array
    {
        $ids = $leads->filter(fn (Lead $l) => $l->isOpen() && trim((string) $l->next_step) === '')->map(fn (Lead $l) => $l->id)->values()->all();

        return $ids === [] || ! self::plans($workspaceId) ? [] : array_flip(self::only(Lead::query()->whereIn('id', $ids))->pluck('id')->map(fn ($id) => (string) $id)->all());
    }

    /**
     * @param  Builder<Lead>  $query
     * @return Builder<Lead>
     */
    public static function only(Builder $query): Builder
    {
        $quiet = now()->subHours(self::QUIET_HOURS);

        return BroughtLeads::attendedHere($query)->whereNull('leads.won_at')->whereNull('leads.lost_at')->where(fn (Builder $q) => $q->whereNull('leads.next_step')->orWhere('leads.next_step', ''))
            ->where('leads.created_at', '<', $quiet)
            ->where(fn (Builder $q) => $q->whereNull('leads.last_activity_at')->orWhere('leads.last_activity_at', '<', $quiet))
            ->where(fn (Builder $q) => $q->whereNull('leads.stage_changed_at')->orWhere('leads.stage_changed_at', '<', $quiet))
            ->whereNotExists(LeadTask::query()->selectRaw('1')->whereColumn('lead_tasks.contact_id', 'leads.contact_id')->where('lead_tasks.status', 'open')
                ->where(fn (Builder $q) => $q->whereNull('lead_tasks.lead_id')->orWhereColumn('lead_tasks.lead_id', 'leads.id')))
            ->whereNotExists(Appointment::query()->selectRaw('1')->whereColumn('appointments.contact_id', 'leads.contact_id')->whereIn('appointments.status', Appointment::ACTIVE)->where('appointments.starts_at', '>=', now()))
            ->whereNotExists(Conversation::query()->selectRaw('1')->whereColumn('conversations.contact_id', 'leads.contact_id')
                ->where(fn (Builder $q) => $q->where('conversations.last_message_at', '>=', $quiet)->orWhere(fn (Builder $w) => $w->whereNotNull('conversations.awaiting_since')->where('conversations.status', '!=', 'closed'))));
    }

    /** ¿Aquí se trabaja con tareas o próximos pasos? */
    public static function plans(string $workspaceId): bool
    {
        return LeadTask::query()->where('workspace_id', $workspaceId)->where('created_at', '>=', now()->subDays(self::USED_DAYS))->exists()
            || Lead::query()->where('workspace_id', $workspaceId)->whereNull('won_at')->whereNull('lost_at')->whereNotNull('next_step')->where('next_step', '!=', '')->exists();
    }
}
