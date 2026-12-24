<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Actions;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Las tareas y llamadas de un lead (M18, salen en «Hoy»), desde el panel o desde Claude y ChatGPT (0.90.0). Sin otra persona, la tarea es de
 * quien lleva el lead y, si no lo lleva nadie, de quien la crea.
 */
final class SaveLeadTask
{
    public const TITLE_MAX = 160;

    public const NOTE_MAX = 2000;

    /** @param 'task'|'call' $kind */
    public function create(LeadViewer $who, Lead $lead, string $title, CarbonInterface $dueAt, string $kind = 'task', ?string $note = null, ?User $owner = null): LeadTask
    {
        $task = LeadTask::query()->create([
            'workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'owner_id' => $owner->id ?? $lead->owner_id ?? $who->userId,
            'kind' => $kind, 'title' => trim($title), 'note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            'due_at' => $dueAt, 'status' => 'open', 'source' => 'user', 'created_by' => $who->userId,
        ]);
        LeadActivity::log($lead, 'task', $who->actor(), ['task' => $task->publicId(), 'kind' => $task->kind]);

        return $task;
    }

    /** Completarla, volver a abrirla o cambiarle la fecha. @param 'open'|'done'|null $status */
    public function change(LeadViewer $who, LeadTask $task, ?string $status, ?CarbonInterface $dueAt = null): LeadTask
    {
        if ($status !== null) {
            $task->status = $status;
            $task->done_at = $status === 'done' ? now() : null;
            $task->done_by = $status === 'done' ? $who->userId : null;
        }
        if ($dueAt !== null) {
            $task->due_at = Carbon::instance($dueAt);
        }
        $task->save();

        return $task;
    }
}
