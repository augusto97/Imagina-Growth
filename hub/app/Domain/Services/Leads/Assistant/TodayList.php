<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Assistant;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\BookingStaff;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Support\WaitingChats;
use App\Domain\Messaging\Queries\LastInbound;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadAssistantMark;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadSettings;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * La lista del día del vendedor, «Hoy» (M18, auditoría §5.1 función 6). Un ítem por
 * lead, el más urgente, más las tareas y llamadas que vencen hoy:
 *
 * 1. `reply`: el cliente escribió y nadie le ha contestado (la conversación espera).
 * 2. `first_contact`: lead caliente (por puntaje o por lo que dijo en el chat) sin contactar.
 * 3. `task`: tarea o llamada de hoy o vencida (la crea una persona o el flujo).
 * 4. `next_step`: el próximo paso del lead tenía fecha de hoy o antes.
 * 5. `stale`: lleva X días quieto en su etapa (Ajustes de leads, 7 por defecto). Uno que vino en un archivo de otro programa
 *    (0.92.0), desde que alguien lo atiende aquí: si no, a la semana de traer el embudo salían todos a la vez.
 *
 * En cada tipo, lo más viejo primero, menos los de `NEWEST` (0.84.0): un caliente que acaba de llegar y un lead que se quietó hace
 * poco son los que más vale la pena escribir, y quedaban detrás de los de hace meses.
 *
 * Y de la agenda (0.27.0, K3): `confirm_booking`, las citas que faltan hoy y no se han confirmado, y `no_show`, quien no
 * asistió ayer. Cada ítem trae a la persona (`contact`, con el teléfono para «Llamar» y su id para «Abrir chat») y lo
 * último que escribió (`last_message`, recortado).
 *
 * Los leads se clasifican en la base, todos los abiertos (0.84.0, K19): antes se traían los 1.000 con actividad más reciente
 * y se perdían justo los olvidados. El conteo de cada tipo es el real; las tarjetas son las primeras de cada uno y el resto
 * se pide por tipo (`kind` y `limit`).
 *
 * Lo que el vendedor marcó hecho no vuelve hasta que la situación cambie (la clave
 * lleva su momento); lo pospuesto vuelve en su fecha. `ownerId` null = todos (la
 * dueña); `none` = sin asignar. Corre con el espacio de trabajo activo.
 */
final class TodayList
{
    /** Cuántas tarjetas de cada tipo trae la lista del día. */
    public const PER_KIND = 10;

    /** Hasta cuántas de un solo tipo se piden de una vez. */
    public const MAX = 200;

    public const ORDER = ['reply' => 1, 'first_contact' => 2, 'confirm_booking' => 3, 'task' => 4, 'next_step' => 5, 'no_show' => 6, 'stale' => 7];

    /** Los tipos que empiezan por lo más reciente. */
    private const NEWEST = ['first_contact', 'stale'];

    /** Los que salen de un lead abierto y cómo empieza su clave. */
    private const LEAD_KEYS = ['reply' => 'reply', 'first_contact' => 'hot', 'next_step' => 'next', 'stale' => 'stale'];

    /** Citas que todavía no confirmó la persona. */
    public const UNCONFIRMED = ['booked', 'rescheduled'];

    /**
     * @param  string|null  $kind  solo ese tipo, hasta `$limit`; sin él, los primeros `PER_KIND` de cada uno
     * @return array{items: list<array<string, mixed>>, counts: array<string, int>, stale_days: int}
     */
    public function handle(Workspace $workspace, ?string $ownerId, ?CarbonImmutable $now = null, ?string $kind = null, int $limit = self::PER_KIND): array
    {
        $now = ($now ?? CarbonImmutable::now())->utc();
        $limits = array_map(fn () => $kind === null ? self::PER_KIND : 0, self::ORDER);
        if ($kind !== null) {
            $limits[$kind] = $limit;
        }
        [$items, $counts, $staleDays] = $this->collect($workspace, $ownerId, $now, $limits);
        $place = fn (array $i): array => [self::ORDER[$i['kind']], in_array($i['kind'], self::NEWEST, true) ? -$i['at']->getTimestamp() : $i['at']->getTimestamp()];
        usort($items, fn (array $a, array $b) => $place($a) <=> $place($b));

        return ['items' => $this->present($workspace, $items, $now), 'counts' => $counts, 'stale_days' => $staleDays];
    }

    /**
     * Solo cuántas hay de cada tipo, sin armar las tarjetas (sin descifrar contactos): lo que piden el Inicio y el resumen
     * de la mañana.
     *
     * @return array<string, int>
     */
    public function counts(Workspace $workspace, ?string $ownerId, ?CarbonImmutable $now = null): array
    {
        return $this->collect($workspace, $ownerId, ($now ?? CarbonImmutable::now())->utc(), array_map(fn () => 0, self::ORDER))[1];
    }

    /**
     * Lo que toca hoy, sin lo que el vendedor marcó hecho o pospuso: los primeros de cada tipo y cuántos hay.
     *
     * @param  array<string, int>  $limits  por tipo
     * @return array{0: list<array<string, mixed>>, 1: array<string, int>, 2: int}
     */
    private function collect(Workspace $workspace, ?string $ownerId, CarbonImmutable $now, array $limits): array
    {
        $staleDays = (int) LeadSettings::for($workspace->id)->assistantRules()['stale_days'];
        $endOfDay = $now->setTimezone($workspace->timezone ?: 'America/Bogota')->endOfDay()->utc();
        $counts = array_map(fn () => 0, self::ORDER);
        $items = [];

        foreach ($this->leads($workspace->id, $ownerId, $endOfDay, $now->subDays($staleDays), $now, $limits) as $row) {
            $counts[$row->kind] = (int) $row->total;
            if ((int) $row->position <= $limits[$row->kind]) {
                $items[] = self::leadItem($row, $now);
            }
        }
        $tasks = self::owned(LeadTask::query()->where('status', 'open')->where('due_at', '<=', $endOfDay), 'owner_id', $ownerId);
        $counts['task'] = (clone $tasks)->count();
        if ($limits['task'] > 0 && $counts['task'] > 0) {
            foreach ($tasks->orderBy('due_at')->orderBy('id')->limit($limits['task'])->get() as $task) {
                $items[] = ['key' => 'task:'.$task->publicId(), 'kind' => 'task', 'lead_id' => $task->lead_id, 'contact_id' => $task->contact_id, 'task' => $task, 'at' => $task->due_at->toImmutable(), 'due_at' => $task->due_at->toIso8601String()];
            }
        }
        foreach ($this->unmarked($this->appointmentItems($workspace, $ownerId, $now), $now) as $item) {
            if (++$counts[$item['kind']] <= $limits[$item['kind']]) {
                $items[] = $item;
            }
        }

        return [$items, $counts, $staleDays];
    }

    /**
     * @template T of EloquentBuilder|QueryBuilder
     *
     * @param  T  $query
     * @return T
     */
    private static function owned(EloquentBuilder|QueryBuilder $query, string $column, ?string $ownerId): EloquentBuilder|QueryBuilder
    {
        match ($ownerId) {
            null => null,
            'none' => $query->whereNull($column),
            default => $query->where($column, $ownerId),
        };

        return $query;
    }

    /**
     * Los leads abiertos por lo más urgente de cada uno, en una sola consulta: la situación, desde cuándo, su lugar en ese
     * tipo y cuántos hay en total. Las marcas de «hecho» y «pospuesto» se descuentan por su clave.
     *
     * @param  array<string, int>  $limits
     * @return Collection<int, stdClass> id, kind, at (segundos), position y total
     */
    private function leads(string $workspaceId, ?string $ownerId, CarbonImmutable $endOfDay, CarbonImmutable $staleBefore, CarbonImmutable $now, array $limits): Collection
    {
        $waiting = DB::table('conversations')->where('workspace_id', $workspaceId)->where('status', '!=', 'closed')
            ->where(fn (QueryBuilder $q) => $q->whereNotNull('awaiting_since')->orWhere('ai_hold', 'handoff'))
            ->groupBy('contact_id')->select('contact_id')->selectRaw('UNIX_TIMESTAMP(MIN('.WaitingChats::clockSql().')) AS since');
        $quiet = 'COALESCE(l.stage_changed_at, l.created_at)';
        $open = self::owned(DB::table('leads as l'), 'l.owner_id', $ownerId)->where('l.workspace_id', $workspaceId)->whereNull('l.won_at')->whereNull('l.lost_at')
            ->leftJoinSub($waiting, 'w', 'w.contact_id', '=', 'l.contact_id')
            ->select('l.id')
            ->selectRaw("CASE WHEN w.since IS NOT NULL THEN 'reply'
                WHEN l.first_response_at IS NULL AND (l.temperature = 'hot' OR l.brief_temperature = 'hot') THEN 'first_contact'
                WHEN l.next_step_at <= ? THEN 'next_step'
                WHEN {$quiet} <= ? AND (l.last_activity_at IS NULL OR l.last_activity_at <= ?)
                    AND (l.imported_at IS NULL OR l.last_activity_at >= l.imported_at OR l.stage_changed_at > l.imported_at) THEN 'stale' END AS kind", [$endOfDay, $staleBefore, $staleBefore])
            ->selectRaw("w.since, UNIX_TIMESTAMP(l.created_at) AS created, UNIX_TIMESTAMP(l.next_step_at) AS due, UNIX_TIMESTAMP({$quiet}) AS quiet_since");
        $situations = DB::query()->fromSub($open, 'o')->whereNotNull('o.kind')
            ->select('o.id', 'o.kind')
            ->selectRaw("CASE o.kind WHEN 'reply' THEN o.since WHEN 'first_contact' THEN COALESCE(o.created, ?) WHEN 'next_step' THEN o.due ELSE o.quiet_since END AS at", [$now->getTimestamp()]);
        $prefix = 'CASE s.kind '.implode(' ', array_map(fn (string $kind, string $key) => "WHEN '{$kind}' THEN '{$key}:".Lead::ID_PREFIX."_'", array_keys(self::LEAD_KEYS), self::LEAD_KEYS)).' END';
        $ranked = DB::query()->fromSub($situations, 's')
            ->leftJoin('lead_assistant_marks as m', fn (JoinClause $join) => $join->where('m.workspace_id', $workspaceId)
                ->whereRaw("m.item_key = CONCAT({$prefix}, s.id, IF(s.kind = 'first_contact', '', CONCAT(':', s.at)))")
                ->where(fn (JoinClause $q) => $q->where('m.status', '!=', 'snoozed')->orWhereNull('m.until')->orWhere('m.until', '>', $now)))
            ->whereNull('m.id')
            ->select('s.id', 's.kind', 's.at')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY s.kind ORDER BY IF(s.kind IN ('".implode("', '", self::NEWEST)."'), -s.at, s.at), s.id) AS position, COUNT(*) OVER (PARTITION BY s.kind) AS total");

        // La primera de cada tipo siempre viene: trae el total.
        return DB::query()->fromSub($ranked, 'r')->where('r.position', '<=', 1)
            ->orWhere(function (QueryBuilder $q) use ($limits): void {
                foreach (array_keys(self::LEAD_KEYS) as $kind) {
                    $q->orWhere(fn (QueryBuilder $w) => $w->where('r.kind', $kind)->where('r.position', '<=', $limits[$kind]));
                }
            })->get();
    }

    /** @return array<string, mixed> */
    private static function leadItem(stdClass $row, CarbonImmutable $now): array
    {
        $at = CarbonImmutable::createFromTimestampUTC((int) $row->at);
        $key = self::LEAD_KEYS[$row->kind].':'.PrefixedId::encode(Lead::ID_PREFIX, $row->id).($row->kind === 'first_contact' ? '' : ':'.$at->getTimestamp());

        return ['key' => $key, 'kind' => $row->kind, 'lead_id' => $row->id, 'at' => $at] + match ($row->kind) {
            'next_step' => ['due_at' => $at->toIso8601String()],
            'stale' => ['since' => $at->toIso8601String(), 'days' => (int) floor($at->diffInDays($now, true))],
            default => ['since' => $at->toIso8601String()],
        };
    }

    /**
     * Sin lo que se marcó hecho o sigue pospuesto.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function unmarked(array $items, CarbonImmutable $now): array
    {
        if ($items === []) {
            return [];
        }
        $hidden = LeadAssistantMark::query()->whereIn('item_key', array_column($items, 'key'))
            ->where(fn ($q) => $q->where('status', '!=', 'snoozed')->orWhereNull('until')->orWhere('until', '>', $now))->pluck('item_key')->flip();

        return array_values(array_filter($items, fn (array $i) => ! $hidden->has($i['key'])));
    }

    /**
     * Las citas de hoy sin confirmar (las que aún no empiezan) y las de ayer en que la persona no llegó. Son de quien
     * atiende la cita (su persona de la agenda) o del dueño de su lead; sin ninguno de los dos, «sin asignar».
     *
     * @return list<array<string, mixed>>
     */
    private function appointmentItems(Workspace $workspace, ?string $ownerId, CarbonImmutable $now): array
    {
        $local = $now->setTimezone($workspace->timezone ?: 'America/Bogota');
        $endOfDay = $local->endOfDay()->utc();
        $todayStart = $local->startOfDay()->utc();
        $yesterdayStart = $local->subDay()->startOfDay()->utc();
        $rows = Appointment::query()
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereIn('status', self::UNCONFIRMED)->where('starts_at', '>', $now)->where('starts_at', '<=', $endOfDay))
                ->orWhere(fn ($w) => $w->where('status', 'no_show')->where('starts_at', '>=', $yesterdayStart)->where('starts_at', '<', $todayStart)))
            ->orderBy('starts_at')->limit(1000)->get();
        if ($ownerId !== null && $rows->isNotEmpty()) {
            $staff = BookingStaff::query()->whereIn('id', $rows->pluck('staff_id')->filter()->unique()->values()->all())->pluck('user_id', 'id');
            $owners = Lead::query()->whereIn('id', $rows->pluck('lead_id')->filter()->unique()->values()->all())->pluck('owner_id', 'id');
            $rows = $rows->filter(function (Appointment $a) use ($staff, $owners, $ownerId): bool {
                $people = array_values(array_filter([
                    $a->staff_id !== null ? $staff->get($a->staff_id) : null,
                    $a->lead_id !== null ? $owners->get($a->lead_id) : null,
                ], fn ($id) => is_string($id) && $id !== ''));

                return $ownerId === 'none' ? $people === [] : in_array($ownerId, $people, true);
            });
        }

        return array_values($rows->map(function (Appointment $a): array {
            $at = CarbonImmutable::instance($a->starts_at);
            $noShow = $a->status === 'no_show';

            return ['key' => ($noShow ? 'noshow:' : 'book:').$a->publicId().':'.$at->getTimestamp(), 'kind' => $noShow ? 'no_show' : 'confirm_booking',
                'lead_id' => null, 'contact_id' => $a->contact_id, 'appointment' => $a, 'at' => $at, 'due_at' => $at->toIso8601String()];
        })->all());
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function present(Workspace $workspace, array $items, CarbonImmutable $now): array
    {
        // «Vencido» es de un día anterior en la zona del negocio (0.78.0): en UTC, lo de hoy vencía a las 7 p. m.
        $today = $now->setTimezone($workspace->timezone ?: 'America/Bogota')->startOfDay();
        $byId = Lead::query()->whereIn('id', array_values(array_unique(array_filter(array_column($items, 'lead_id')))))->get()->keyBy('id');
        $leads = $byId->values()->all();
        // La persona de cada ítem: la del lead, si no la de la tarea o la de la cita.
        $contactOf = fn (array $i): ?string => ($i['lead_id'] !== null ? $byId->get($i['lead_id'])?->contact_id : null) ?? ($i['contact_id'] ?? null);
        $contactIds = array_values(array_unique(array_filter(array_map($contactOf, $items))));
        $contacts = Contact::query()->whereIn('id', $contactIds)->get()->keyBy('id');
        $lastIn = LastInbound::forContacts($contactIds);
        /** @var list<Appointment> $appointments */
        $appointments = array_values(array_filter(array_map(fn (array $i) => $i['appointment'] ?? null, $items)));
        $services = BookingService::query()->whereIn('id', array_values(array_unique(array_filter(array_map(fn (Appointment $a) => $a->service_id, $appointments)))))->pluck('name', 'id');
        $staffNames = BookingStaff::query()->whereIn('id', array_values(array_unique(array_filter(array_map(fn (Appointment $a) => $a->staff_id, $appointments)))))->pluck('name', 'id');
        $userIds = array_filter([...array_map(fn (Lead $l) => $l->owner_id, $leads), ...array_map(fn (array $i) => ($i['task'] ?? null)?->owner_id, $items)]);
        $users = User::query()->whereIn('id', array_values(array_unique($userIds)))->get(['id', 'name'])->keyBy('id');
        $pipelines = LeadPipeline::query()->get()->keyBy('id');
        $default = Pipelines::default($workspace->id);

        return array_map(function (array $i) use ($byId, $contacts, $contactOf, $lastIn, $services, $staffNames, $users, $pipelines, $default, $today): array {
            $lead = $i['lead_id'] !== null ? $byId->get($i['lead_id']) : null;
            $contactId = $contactOf($i);
            $contact = $contactId !== null ? $contacts->get($contactId) : null;
            /** @var Appointment|null $appointment */
            $appointment = $i['appointment'] ?? null;
            $pipeline = $lead !== null && $lead->pipeline_id !== null ? ($pipelines->get($lead->pipeline_id) ?? $default) : $default;
            /** @var LeadTask|null $task */
            $task = $i['task'] ?? null;
            $owner = $lead?->owner_id !== null ? $users->get($lead->owner_id) : ($task?->owner_id !== null ? $users->get($task->owner_id) : null);
            $name = $contact?->displayName() ?? '';

            return [
                'key' => $i['key'],
                'kind' => $i['kind'],
                'since' => $i['since'] ?? null,
                'due_at' => $i['due_at'] ?? null,
                'days' => $i['days'] ?? null,
                'overdue' => isset($i['due_at']) && CarbonImmutable::parse($i['due_at'])->lessThan($today),
                'lead' => $lead === null ? null : [
                    'id' => $lead->publicId(),
                    'name' => $name !== '' ? $name : null,
                    'city' => is_string($contact?->getAttribute('city')) ? $contact->getAttribute('city') : null,
                    'service' => $lead->service ?? LeadBrief::value($lead->brief, 'need'),
                    'stage' => $lead->stage,
                    'stage_label' => $pipeline->stage($lead->stage)['label'] ?? $lead->stage,
                    'temperature' => $lead->temperature,
                    'brief_temperature' => LeadBrief::value($lead->brief, 'temperature'),
                    'score' => $lead->score,
                    'next_step' => $lead->next_step,
                ],
                'task' => $task === null ? null : ['id' => $task->publicId(), 'kind' => $task->kind, 'title' => $task->title, 'source' => $task->source],
                'owner' => $owner !== null ? ['id' => $owner->publicId(), 'name' => $owner->name] : null,
                // «Abrir chat» y «Llamar» (0.27.0, K3): el teléfono va como en el detalle del lead, solo a quien ve este ítem.
                'contact' => $contact === null ? null : [
                    'id' => $contact->publicId(),
                    'name' => $name !== '' ? $name : null,
                    'phone' => is_string($contact->phone) && $contact->phone !== '' ? $contact->phone : null,
                ],
                'last_message' => $contactId !== null ? ($lastIn[$contactId] ?? null) : null,
                'appointment' => $appointment === null ? null : [
                    'id' => $appointment->publicId(),
                    'starts_at' => $appointment->starts_at->toIso8601String(),
                    'status' => $appointment->status,
                    'service' => $appointment->service_id !== null ? $services->get($appointment->service_id) : null,
                    'staff' => $appointment->staff_id !== null ? $staffNames->get($appointment->staff_id) : null,
                ],
            ];
        }, $items);
    }
}
