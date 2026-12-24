<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Messaging\Calls\Models\Call;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * «¿Cómo te fue?» (0.92.0, docs/diseno/venta-en-el-chat.md §5): lo que se dice al terminar una llamada o una tarea, y lo que sigue. Lo que sigue queda como una
 * tarea nueva (una sola por cada cosa que se terminó, aunque se toque dos veces), para que no se pierda. No obliga a nada.
 */
final class Outcomes
{
    /** Lo que sigue: volver a llamar crea la tarea; escribirle y agendar pasan en su pantalla. */
    public const NEXT = ['call', 'write', 'book', 'none'];

    public const NOTE_MAX = 200;

    /** Quien quedó de avisar no espera que lo llamen al otro día. */
    private const WAIT_DAYS = ['will_tell' => 3];

    private const LOOK_BACK = 10;

    /**
     * Cuándo volver a llamar: a la misma hora del día que sigue, sin que caiga en domingo ni en festivo.
     *
     * @return array<string, string> por cómo le fue
     */
    public static function again(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $local = ($now ?? CarbonImmutable::now())->setTimezone($workspace->timezone ?: 'America/Bogota');
        $local = $local->setTime($local->hour, intdiv($local->minute, 15) * 15);
        $country = strtoupper((string) ($workspace->country ?? 'CO'));
        $out = [];
        foreach (LeadTask::OUTCOMES as $outcome) {
            $day = $local->addDays(self::WAIT_DAYS[$outcome] ?? 1);
            for ($i = 0; $i < 7 && ($day->isSunday() || Holidays::isHoliday($country, $day)); $i++) {
                $day = $day->addDay();
            }
            $out[$outcome] = $day->utc()->toIso8601String();
        }

        return $out;
    }

    /** Cuántas veces seguidas no contestó, antes de esta. */
    public static function misses(LeadTask $task): int
    {
        $count = 0;
        $before = LeadTask::query()->when($task->exists, fn ($q) => $q->where('id', '!=', $task->id))->where('status', 'done')->whereNotNull('outcome')
            ->where(fn ($q) => $task->lead_id !== null ? $q->where('lead_id', $task->lead_id) : $q->where('contact_id', $task->contact_id))
            ->orderByDesc('done_at')->orderByDesc('id')->limit(self::LOOK_BACK)->pluck('outcome');
        foreach ($before as $outcome) {
            if ($outcome !== 'no_answer') {
                break;
            }
            $count++;
        }

        return $count;
    }

    /** La llamada de WhatsApp que se hizo desde la app, como una llamada ya hecha del lead. Sin guardar hasta que alguien diga cómo le fue. */
    public static function fromCall(Call $call, Lead $lead, string $userId): LeadTask
    {
        return LeadTask::query()->where('source', 'call')->where('source_ref', self::callRef($call))->first() ?? new LeadTask([
            'workspace_id' => $lead->workspace_id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'owner_id' => $userId, 'kind' => 'call', 'title' => (string) __('Llamada de WhatsApp'),
            'due_at' => $call->started_at, 'status' => 'done', 'source' => 'call', 'source_ref' => self::callRef($call), 'created_by' => $userId, 'done_at' => $call->ended_at ?? now(), 'done_by' => $userId,
        ]);
    }

    /** Si contestaron, se sabe por la llamada. */
    public static function known(Call $call): string
    {
        return $call->answered_at !== null ? 'answered' : 'no_answer';
    }

    /**
     * Guarda cómo le fue y lo que sigue. Se puede repetir: cambia lo mismo, no lo duplica.
     *
     * @param  value-of<LeadTask::OUTCOMES>|null  $outcome
     * @param  value-of<self::NEXT>|null  $next
     * @return array{task: LeadTask, next: LeadTask|null}
     */
    public static function tell(Workspace $workspace, LeadTask $task, ?string $outcome, ?string $note, ?string $next, ?CarbonImmutable $at, string $userId): array
    {
        return DB::transaction(function () use ($workspace, $task, $outcome, $note, $next, $at, $userId): array {
            $task->outcome = $outcome ?? $task->outcome;
            if ($task->status !== 'done') {
                $task->forceFill(['status' => 'done', 'done_at' => now(), 'done_by' => $userId]);
            }
            $task->save();
            $follow = self::follow($workspace, $task, $next, $at, $userId);
            $lead = $task->lead_id !== null ? Lead::query()->lockForUpdate()->find($task->lead_id) : null;
            if ($lead !== null) {
                self::history($lead, $task, $note, $next, $follow, $userId);
                if ($lead->isOpen() && in_array($task->outcome, ['answered', 'will_tell'], true)) {
                    $lead->forceFill(['last_activity_at' => now()])->save(); // hablaron: ya no está quieto
                }
            }

            return ['task' => $task, 'next' => $follow];
        });
    }

    /** La llamada que sigue. Con otra respuesta, la que se había dejado y nadie ha hecho se quita. */
    private static function follow(Workspace $workspace, LeadTask $task, ?string $next, ?CarbonImmutable $at, string $userId): ?LeadTask
    {
        if ($next === null) {
            return null;
        }
        $ref = 'after:'.$task->id;
        $follow = LeadTask::query()->where('source_ref', $ref)->first();
        if ($next !== 'call') {
            $follow !== null && $follow->status === 'open' && $follow->delete();

            return null;
        }
        $follow ??= new LeadTask(['workspace_id' => $task->workspace_id, 'lead_id' => $task->lead_id, 'contact_id' => $task->contact_id, 'owner_id' => $task->owner_id ?? $userId, 'kind' => 'call',
            'source' => 'user', 'source_ref' => $ref, 'created_by' => $userId, 'status' => 'open']);
        if ($follow->status !== 'open') {
            return $follow; // esa ya se hizo
        }
        $follow->fill([
            'title' => (string) ($task->outcome === 'will_tell' ? __('Llamar para saber qué decidió') : __('Volver a llamar')),
            'due_at' => ($at ?? CarbonImmutable::parse(self::again($workspace)[$task->outcome ?? 'answered']))->utc(),
        ])->save();

        return $follow;
    }

    /** Una línea en la historia por cada cosa que se terminó: si alguien cambia lo que dijo, cambia la misma. */
    private static function history(Lead $lead, LeadTask $task, ?string $note, ?string $next, ?LeadTask $follow, string $userId): void
    {
        $id = $task->publicId();
        $line = LeadActivity::query()->where('lead_id', $lead->id)->where('kind', 'outcome')->where('created_at', '>=', now()->subDay())->orderByDesc('id')->limit(self::LOOK_BACK)->get()
            ->first(fn (LeadActivity $a) => ($a->data['task'] ?? null) === $id);
        $data = array_filter(['task' => $id, 'kind' => $task->kind, 'title' => $task->source === 'call' ? null : encrypt($task->title), 'outcome' => $task->outcome,
            'note' => $note !== null && $note !== '' ? encrypt($note) : null, 'next' => $next, 'due_at' => $follow?->due_at->toIso8601String()], fn ($v) => $v !== null);
        if ($line === null) {
            LeadActivity::log($lead, 'outcome', $userId, $data);

            return;
        }
        $line->forceFill(['data' => $data + array_intersect_key((array) $line->data, ['note' => true]), 'actor' => $userId])->save();
    }

    private static function callRef(Call $call): string
    {
        return 'call:'.$call->id;
    }
}
