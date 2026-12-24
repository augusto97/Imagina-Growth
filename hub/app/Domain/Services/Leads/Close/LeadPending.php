<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadTask;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Lo que tiene pendiente cada lead (0.92.0): su próxima tarea o llamada, su próxima cita, la última cotización que se le mandó y quién escribió
 * de último. Cuatro consultas para todos los que se piden, nunca una por tarjeta. Lo usan los datos por etapa (`AskedData`) y «en qué va» (`StatusLine`).
 */
final class LeadPending
{
    /**
     * @param  array<string, LeadTask>  $tasks
     * @param  array<string, Appointment>  $appointments
     * @param  array<string, SalesQuote>  $quotes
     * @param  array<string, array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: CarbonImmutable|null}>  $chats  por contacto
     */
    private function __construct(private readonly array $tasks, private readonly array $appointments, private readonly array $quotes, private readonly array $chats) {}

    /** @param  iterable<int, Lead>  $leads */
    public static function for(iterable $leads): self
    {
        $open = collect($leads)->filter(fn (Lead $l) => $l->isOpen())->keyBy('id');
        if ($open->isEmpty()) {
            return new self([], [], [], []);
        }
        $ids = $open->keys()->all();
        $contacts = $open->pluck('contact_id')->unique()->values()->all();

        $tasks = LeadTask::query()->where('status', 'open')
            ->where(fn ($q) => $q->whereIn('lead_id', $ids)->orWhere(fn ($c) => $c->whereNull('lead_id')->whereIn('contact_id', $contacts)))
            ->orderBy('due_at')->orderBy('id')->get(['id', 'workspace_id', 'lead_id', 'contact_id', 'kind', 'title', 'due_at', 'status']);
        $appointments = Appointment::query()->whereIn('contact_id', $contacts)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>=', now())
            ->orderBy('starts_at')->orderBy('id')->get(['id', 'workspace_id', 'lead_id', 'contact_id', 'starts_at', 'status']);
        $quotes = SalesQuote::query()->whereIn('lead_id', $ids)->whereNotNull('sent_at')->where('is_template', false)->orderByDesc('sent_at')->orderByDesc('id')
            ->get(['id', 'workspace_id', 'lead_id', 'number', 'status', 'currency', 'total', 'sent_at', 'first_viewed_at', 'last_viewed_at', 'views', 'expires_at', 'accepted_at', 'declined_at', 'decline_reason', 'decline_note']);

        return new self(self::first($open, $tasks), self::first($open, $appointments), self::first($open, $quotes), self::chats($contacts));
    }

    /**
     * Cuándo escribió de último la persona, cuándo se le escribió y desde cuándo espera que le contesten, en cualquiera de sus chats.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: CarbonImmutable|null}
     */
    public function chat(Lead $lead): array
    {
        return $this->chats[(string) $lead->contact_id] ?? [null, null, null];
    }

    /**
     * @param  array<int, string>  $contacts
     * @return array<string, array{0: CarbonImmutable|null, 1: CarbonImmutable|null, 2: CarbonImmutable|null}>
     */
    private static function chats(array $contacts): array
    {
        $out = [];
        foreach (Conversation::query()->whereIn('contact_id', $contacts)->get(['id', 'contact_id', 'status', 'last_inbound_at', 'last_outbound_at', 'awaiting_since']) as $c) {
            $last = $out[(string) $c->contact_id] ?? [null, null, null];
            foreach ([$c->last_inbound_at, $c->last_outbound_at] as $i => $at) {
                $at = $at !== null ? CarbonImmutable::instance($at) : null;
                $last[$i] = $at !== null && ($last[$i] === null || $at->gt($last[$i])) ? $at : $last[$i];
            }
            $since = $c->status !== 'closed' && $c->awaiting_since !== null ? CarbonImmutable::instance($c->awaiting_since) : null;
            $last[2] = $since !== null && ($last[2] === null || $since->lt($last[2])) ? $since : $last[2];
            $out[(string) $c->contact_id] = $last;
        }

        return $out;
    }

    /** Su próxima tarea o llamada: la que vence primero, aunque ya haya pasado su hora. */
    public function task(Lead $lead): ?LeadTask
    {
        return $this->tasks[$lead->id] ?? null;
    }

    public function appointment(Lead $lead): ?Appointment
    {
        return $this->appointments[$lead->id] ?? null;
    }

    /** La última cotización que se le mandó, en el estado que esté. */
    public function quote(Lead $lead): ?SalesQuote
    {
        return $this->quotes[$lead->id] ?? null;
    }

    /**
     * El primero de cada lead: el que lo nombra o, si no nombra ninguno, el de su persona.
     *
     * @template T of LeadTask|Appointment|SalesQuote
     *
     * @param  Collection<string, Lead>  $leads
     * @param  Collection<int, T>  $rows
     * @return array<string, T>
     */
    private static function first(Collection $leads, Collection $rows): array
    {
        $byContact = $leads->pluck('id', 'contact_id');
        $out = [];
        foreach ($rows as $row) {
            $lead = is_string($row->lead_id) && $leads->has($row->lead_id) ? $row->lead_id : ($row->lead_id === null ? $byContact->get((string) $row->contact_id) : null);
            if (is_string($lead) && ! isset($out[$lead])) {
                $out[$lead] = $row;
            }
        }

        return $out;
    }
}
