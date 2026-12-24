<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Leads;

use App\Domain\Api\Http\V1\Presenters;
use App\Domain\Capture\Forms\FormAnswers;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Qualification\Qualification;
use App\Domain\Services\Leads\Support\LeadFacts;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Workspaces\Models\User;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Cómo ven Claude y ChatGPT un lead y una tarea (0.90.0): con las palabras del negocio (la etapa por su nombre, la persona a cargo), las
 * fechas en su hora y el enlace al panel. Sin el permiso `contacts:pii`, correos y teléfonos van tapados, también los que estén dentro de
 * una nota. El nombre lo ve quien conectó, como en el panel; un token de la tienda sin ese permiso, tampoco.
 */
final class LeadCards
{
    /** Lo que se cuenta de la historia de un lead; lo demás (puntajes, avisos) no le sirve a quien pregunta. */
    private const HISTORY = ['created', 'stage', 'owner', 'value', 'payment', 'proposal'];

    private const SHOWN = 20;

    /**
     * @param  list<Lead>  $leads
     * @return list<array<string, mixed>>
     */
    public static function rows(LeadViewer $who, array $leads): array
    {
        $contacts = self::contacts(array_map(fn (Lead $l) => $l->contact_id, $leads));
        $owners = self::people(array_map(fn (Lead $l) => $l->owner_id, $leads));
        $funnels = McpLeads::funnels();
        $paid = LeadMoney::paid(McpContext::workspace()->id, array_map(fn (Lead $l) => $l->id, $leads));
        $reasons = LostReasons::for(McpContext::workspace()->id);

        return array_map(fn (Lead $l) => self::row($who, $l, $contacts->get($l->contact_id), $owners, self::funnelOf($funnels, $l), $paid[$l->id] ?? null, $reasons), $leads);
    }

    /**
     * @param  Collection<string, User>  $people
     * @return array<string, mixed>
     */
    private static function row(LeadViewer $who, Lead $l, ?Contact $contact, Collection $people, LeadPipeline $funnel, ?string $paid, LostReasons $reasons): array
    {
        return [
            'id' => $l->publicId(),
            'name' => self::name($who, $contact),
            'city' => self::text(is_string($contact?->getAttribute('city')) ? $contact->getAttribute('city') : null),
            'stage' => $funnel->stage($l->stage)['label'] ?? $l->stage,
            'stage_key' => $l->stage,
            'status' => match (true) {
                $l->won_at !== null => 'won',
                $l->lost_at !== null => 'lost',
                default => 'open',
            },
            'funnel' => $funnel->name,
            'service' => self::text($l->service),
            'value' => Presenters::money($l->value_ws),
            'paid' => Presenters::money($paid),
            'owner' => self::person($people, $l->owner_id),
            'temperature' => $l->temperature,
            'score' => (int) $l->score,
            'from' => LeadFacts::channelLabel(is_string($l->source['channel'] ?? null) ? $l->source['channel'] : null),
            'next_step' => self::text($l->next_step),
            'next_step_at' => McpLeads::iso($l->next_step_at),
            'created_at' => McpLeads::iso($l->created_at),
            'last_activity_at' => McpLeads::iso($l->last_activity_at),
            // El motivo de la lista del negocio y, si alguien escribió algo más, el detalle (0.92.0).
            'lost_reason' => self::text($reasons->text($l->lost_reason_key, $l->lost_reason)),
            'url' => McpLeads::leadUrl($l),
        ];
    }

    /**
     * Todo lo de un lead.
     *
     * @return array<string, mixed>
     */
    public static function detail(LeadViewer $who, Lead $l): array
    {
        $contact = Contact::query()->find($l->contact_id);
        $funnel = self::funnelOf(McpLeads::funnels(), $l);
        $log = LeadActivity::query()->where('lead_id', $l->id)->orderByDesc('id');
        $notes = (clone $log)->where('kind', 'note')->limit(self::SHOWN)->get();
        $history = $log->whereIn('kind', self::HISTORY)->limit(self::SHOWN)->get();
        $people = self::people([$l->owner_id, ...$notes->pluck('actor')->all(), ...$history->pluck('actor')->all()]);
        $paid = LeadMoney::paid($l->workspace_id, [$l->id]);
        $chat = $contact === null ? null : app(InboxQuery::class)->visible(Conversation::query()->where('contact_id', $contact->id), $who->userId ?? '', $who->seesAll)->orderByDesc('last_message_at')->orderByDesc('id')->first(['id']);
        $show = fn (?string $v): ?string => $v === null || $v === '' ? null : (McpContext::can('contacts:pii') ? $v : Pii::maskString($v));
        $source = (array) ($l->source ?? []);

        return [
            'lead' => self::row($who, $l, $contact, $people, $funnel, $paid[$l->id] ?? null, LostReasons::for($l->workspace_id)) + [
                'email' => $show($contact?->email),
                'phone' => $show($contact?->phone),
                'campaign' => is_string($source['utm_campaign'] ?? null) ? $source['utm_campaign'] : null,
                'page' => is_string($source['page'] ?? null) ? $source['page'] : null,
                'won_at' => McpLeads::iso($l->won_at),
                'lost_at' => McpLeads::iso($l->lost_at),
                'chat_url' => $chat !== null ? McpContext::panelUrl('bandeja/'.$chat->publicId()) : null,
            ],
            'stages' => self::stages($funnel),
            // Lo que se entendió de la conversación y lo que respondió en los formularios.
            'about' => (object) array_map(fn (string $v) => self::text($v), LeadBrief::facts($l->brief)),
            'answers' => array_values(array_map(fn (array $a) => ['question' => (string) $a['question'], 'answer' => self::text((string) $a['value'])],
                array_filter((array) (Qualification::present($l->qualification)['answers'] ?? []), fn (array $a) => is_scalar($a['value'] ?? null) && (string) $a['value'] !== ''))),
            'forms' => array_map(fn (array $f) => [
                'form' => $f['form'], 'at' => McpLeads::iso(filled($f['at']) ? CarbonImmutable::parse($f['at']) : null),
                'answers' => array_map(fn (array $a) => ['question' => $a['question'], 'answer' => self::text((string) $a['answer'])], $f['answers']),
            ], FormAnswers::forLead($l)),
            'notes' => $notes->map(fn (LeadActivity $a) => ['at' => McpLeads::iso($a->created_at), 'by' => self::actor($people, $a->actor), 'text' => self::text(self::note($a))])->values()->all(),
            'tasks' => self::tasks($who, LeadTask::query()->where('lead_id', $l->id)->orderByRaw("status = 'done'")->orderBy('due_at')->limit(self::SHOWN)->get()->all(), withLead: false),
            'history' => $history->map(fn (LeadActivity $a) => self::event($a, $funnel, $people))->values()->all(),
        ];
    }

    /**
     * @param  array<int, LeadTask>  $tasks
     * @return list<array<string, mixed>>
     */
    public static function tasks(LeadViewer $who, array $tasks, bool $withLead = true): array
    {
        $people = self::people(array_map(fn (LeadTask $t) => $t->owner_id, $tasks));
        $leads = $withLead ? Lead::query()->whereIn('id', array_filter(array_map(fn (LeadTask $t) => $t->lead_id, $tasks)))->get()->keyBy('id') : collect();
        $contacts = $withLead ? self::contacts(array_map(fn (LeadTask $t) => $t->contact_id, $tasks)) : collect();
        $funnels = $leads->isNotEmpty() ? McpLeads::funnels() : collect();

        return array_values(array_map(function (LeadTask $t) use ($who, $people, $leads, $contacts, $funnels, $withLead): array {
            $lead = $t->lead_id !== null ? $leads->get($t->lead_id) : null;
            $sees = $lead !== null && $who->sees($lead);

            return [
                'id' => $t->publicId(),
                'title' => self::text($t->title),
                'kind' => $t->kind,
                'note' => self::text($t->note),
                'due_at' => McpLeads::iso($t->due_at),
                'due_text' => McpLeads::say($t->due_at),
                'overdue' => $t->status === 'open' && $t->due_at->isPast(),
                'status' => $t->status,
                'done_at' => McpLeads::iso($t->done_at),
                'owner' => self::person($people, $t->owner_id),
            ] + ($withLead ? ['lead' => [
                // En el lead de otra persona también le pueden dejar una tarea: sabe de quién es, pero no abre el lead.
                'id' => $sees ? $lead->publicId() : null,
                'name' => self::name($who, $contacts->get((string) $t->contact_id)),
                'stage' => $sees ? (self::funnelOf($funnels, $lead)->stage($lead->stage)['label'] ?? $lead->stage) : null,
                'url' => $sees ? McpLeads::leadUrl($lead) : null,
            ]] : []);
        }, $tasks));
    }

    /** @return list<array{key: string, name: string, kind: string}> */
    public static function stages(LeadPipeline $funnel): array
    {
        return array_values(array_map(fn (array $s) => ['key' => (string) $s['key'], 'name' => (string) $s['label'], 'kind' => (string) $s['kind']], $funnel->stages));
    }

    /** @param Collection<int, LeadPipeline> $funnels el principal primero: un lead sin embudo es de ese */
    public static function funnelOf(Collection $funnels, Lead $lead): LeadPipeline
    {
        return $funnels->firstWhere('id', $lead->pipeline_id) ?? $funnels->firstOrFail();
    }

    /**
     * @param  Collection<string, User>  $people
     * @return array<string, mixed>
     */
    private static function event(LeadActivity $a, LeadPipeline $funnel, Collection $people): array
    {
        $data = (array) ($a->data ?? []);
        $stage = fn (string $key): ?string => is_string($data[$key] ?? null) ? ($funnel->stage($data[$key])['label'] ?? $data[$key]) : null;
        $said = fn (string $key): ?string => is_scalar($data[$key] ?? null) ? self::text((string) $data[$key]) : null;

        return array_filter([
            'at' => McpLeads::iso($a->created_at),
            'what' => $a->kind,
            'by' => self::actor($people, $a->actor),
            'from' => $a->kind === 'stage' ? $stage('from') : null,
            'to' => $a->kind === 'stage' ? $stage('to') : ($a->kind === 'owner' ? $said('to_name') : null),
            'value' => $said('value') ?? $said('amount') ?? $said('total'),
            'why' => $said('reason') ?? $said('why'),
        ], fn (?string $v) => $v !== null);
    }

    /** Un texto libre sin los correos ni los teléfonos que traiga, si no se dio el permiso de verlos. Una fecha no es un teléfono. */
    private static function text(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        if (McpContext::can('contacts:pii')) {
            return $text;
        }
        $parts = preg_split('/(\b\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?)?\b)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        return implode('', array_map(fn (int $i, string $part): string => $i % 2 === 0 ? Pii::scrub($part) : $part, array_keys($parts ?: [$text]), $parts ?: [$text]));
    }

    private static function name(LeadViewer $who, ?Contact $contact): ?string
    {
        if ($contact === null || $contact->displayName() === '') {
            return null;
        }
        if ($who->userId !== null || McpContext::can('contacts:pii')) {
            return self::text($contact->displayName());
        }

        return implode(' ', array_map(fn (string $part) => Pii::maskString($part), array_filter([(string) $contact->first_name, (string) $contact->last_name], fn (string $part) => $part !== '')));
    }

    private static function note(LeadActivity $a): ?string
    {
        $body = $a->data['body'] ?? null;
        try {
            return is_string($body) ? (string) decrypt($body) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  Collection<string, User>  $people
     * @return array{id: string, name: string}|null
     */
    private static function person(Collection $people, ?string $id): ?array
    {
        $user = $id !== null ? $people->get($id) : null;

        return $user !== null ? ['id' => $user->publicId(), 'name' => $user->name] : null;
    }

    /**
     * Quién hizo algo: su nombre, o `ai`, `api` y `system` si no fue una persona.
     *
     * @param  Collection<string, User>  $people
     */
    private static function actor(Collection $people, string $actor): string
    {
        return $people->get($actor)->name ?? (in_array($actor, ['ai', 'api', 'system'], true) ? $actor : 'team');
    }

    /**
     * @param  array<int, string|null>  $ids
     * @return Collection<string, User>
     */
    private static function people(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? collect() : User::query()->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id');
    }

    /**
     * @param  array<int, string|null>  $ids
     * @return Collection<string, Contact>
     */
    private static function contacts(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? collect() : Contact::query()->whereIn('id', $ids)->get()->keyBy('id');
    }
}
